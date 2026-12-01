<?php

declare(strict_types=1);

namespace PeopleSuite;

final class StoreExchanges
{
    private readonly StoreStaff $staff;

    public function __construct(private readonly Database $db,private readonly Operations $ops)
    {
        $this->staff=new StoreStaff($db,$ops);
    }

    private function locked(Access $actor,int $company,int $id):array
    {
        $scope=[$actor->groupId,$company];
        $slot=$this->db->row("SELECT s.*,r.store_id,r.timezone,r.rest_minutes,r.state,r.version,UNIX_TIMESTAMP() AS now_at
            FROM store_slots s JOIN store_rosters r ON r.group_id=s.group_id AND r.company_id=s.company_id AND r.id=s.roster_id
            WHERE s.group_id=? AND s.company_id=? AND s.id=? AND r.state='published' FOR UPDATE",[...$scope,$id]);
        if (!$slot) {throw new BusinessError(404,'published_slot_not_found');}
        if ($slot['starts_at']<=$slot['now_at']) {throw new BusinessError(409,'shift_already_started');}
        return $slot;
    }

    public function release(Access $actor,int $company,int $id,string $key,array $input):array
    {
        $employee=Input::integer($input['employment_id']??null,'employment_id');
        $this->staff->own($actor,$company,$employee);
        $expected=Input::integer($input['shift_id']??null,'shift_id');
        $reason=Input::text($input['reason']??null,'reason',600);
        $leave=isset($input['leave_id'])?Input::integer($input['leave_id'],'leave_id'):null;
        $target=isset($input['target_employment_id'])?Input::integer($input['target_employment_id'],'target_employment_id'):null;
        return $this->ops->once($actor,$company,'roster.release',$key,compact('id','employee','expected','reason','leave','target'),function () use ($actor,$company,$id,$employee,$expected,$reason,$leave,$target) {
            $slot=$this->locked($actor,$company,$id);
            if ($slot['employment_id']!==$employee || $slot['shift_id']!==$expected) {throw new BusinessError(409,'refresh_employee_shift');}
            if ($target!==null) {
                if ($target===$employee) {throw new BusinessError(422,'replacement_must_differ');}
                $this->staff->eligible($actor,$company,$slot,$slot,$target);
            }
            $scope=[$actor->groupId,$company];
            if ($leave!==null && !$this->db->row("SELECT l.id FROM leave_requests l JOIN shifts h ON h.group_id=l.group_id AND h.company_id=l.company_id AND h.employment_id=l.employment_id AND h.workday=l.workday
                WHERE l.group_id=? AND l.company_id=? AND l.id=? AND h.id=? AND l.state IN ('pending','approved')",[...$scope,$leave,$expected])) {throw new BusinessError(409,'leave_does_not_match_shift');}
            $attendance=new Attendance($this->db,$this->ops,new WorkforceAccess($this->db,$this->ops));
            $attendance->releaseRosterShift($actor,$company,$expected,$reason);
            $exchange=$this->db->insert('INSERT INTO store_exchanges(group_id,company_id,slot_id,old_shift_id,old_employment_id,target_employment_id,leave_id,reason,released_by)
                VALUES(?,?,?,?,?,?,?,?,?)',[...$scope,$id,$expected,$employee,$target,$leave,$reason,$actor->accountId]);
            $this->db->run('UPDATE store_slots SET employment_id=NULL,shift_id=NULL,loan_id=NULL WHERE id=?',[$id]);
            $this->db->run('UPDATE store_rosters SET version=version+1 WHERE id=?',[$slot['roster_id']]);
            return ['exchange_id'=>$exchange,'slot_id'=>$id,'old_shift_id'=>$expected,'state'=>'vacant'];
        });
    }

    public function claim(Access $actor,int $company,int $id,string $key,int $employee):array
    {
        $this->staff->own($actor,$company,$employee);
        return $this->ops->once($actor,$company,'roster.claim',$key,compact('id','employee'),function () use ($actor,$company,$id,$employee) {
            $slot=$this->locked($actor,$company,$id);
            if ($slot['employment_id']!==null) {throw new BusinessError(409,'vacancy_already_claimed');}
            $scope=[$actor->groupId,$company];
            $offer=$this->db->row('SELECT id,target_employment_id,old_employment_id FROM store_exchanges WHERE group_id=? AND company_id=? AND slot_id=? AND new_shift_id IS NULL ORDER BY id DESC LIMIT 1 FOR UPDATE',[...$scope,$id]);
            if ($offer && (($offer['target_employment_id']!==null && $offer['target_employment_id']!==$employee) || $offer['old_employment_id']===$employee)) {throw new BusinessError(409,'not_eligible_for_exchange');}
            $slot['employment_id']=$employee;
            $shift=(new StoreScheduling($this->db,$this->ops))->issue($actor,$company,$slot,$slot);
            $exchange=$offer['id']??$this->db->insert('INSERT INTO store_exchanges(group_id,company_id,slot_id,reason) VALUES(?,?,?,?)',[...$scope,$id,'公开空班']);
            $this->db->run('UPDATE store_exchanges SET claimed_by=?,new_employment_id=?,new_shift_id=?,claimed_at=UTC_TIMESTAMP(6) WHERE id=?',[$actor->accountId,$employee,$shift['shift_id'],$exchange]);
            $this->db->run('UPDATE store_rosters SET version=version+1 WHERE id=?',[$slot['roster_id']]);
            return ['exchange_id'=>$exchange,'slot_id'=>$id,'shift_id'=>$shift['shift_id'],'employment_id'=>$employee,'state'=>'claimed'];
        });
    }

    public function vacancies(Access $actor,int $company,int $employee,string $week):array
    {
        $this->staff->own($actor,$company,$employee);
        $date=Input::date($week,'week_start');
        return $this->db->transaction(function () use ($actor,$company,$employee,$date) {
            $rows=$this->db->rows("SELECT s.id,s.roster_id,s.position_id,s.starts_at,s.ends_at,s.break_minutes,r.timezone,r.rest_minutes,r.store_id,
                d.name AS store_name,x.target_employment_id,x.old_employment_id
                FROM store_slots s JOIN store_rosters r ON r.group_id=s.group_id AND r.company_id=s.company_id AND r.id=s.roster_id
                JOIN departments d ON d.group_id=r.group_id AND d.company_id=r.company_id AND d.id=r.store_id
                LEFT JOIN store_exchanges x ON x.group_id=s.group_id AND x.company_id=s.company_id AND x.slot_id=s.id AND x.new_shift_id IS NULL
                WHERE s.group_id=? AND s.company_id=? AND r.week_start=? AND r.state='published' AND s.employment_id IS NULL AND s.starts_at>UNIX_TIMESTAMP()
                AND (x.target_employment_id IS NULL OR x.target_employment_id=?) AND (x.old_employment_id IS NULL OR x.old_employment_id<>?)
                ORDER BY s.starts_at,s.id",[$actor->groupId,$company,$date,$employee,$employee]);
            $eligible=[];
            foreach ($rows as $row) {
                try {$this->staff->eligible($actor,$company,$row,$row,$employee);} catch (BusinessError) {continue;}
                unset($row['target_employment_id'],$row['old_employment_id']);
                $eligible[]=$row;
            }
            return $eligible;
        });
    }
}
