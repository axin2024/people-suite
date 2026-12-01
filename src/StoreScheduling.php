<?php

declare(strict_types=1);

namespace PeopleSuite;

final class StoreScheduling
{
    private readonly StoreRosters $rosters;
    private readonly StoreStaff $staff;
    private readonly Attendance $attendance;

    public function __construct(private readonly Database $db,private readonly Operations $ops)
    {
        $this->rosters=new StoreRosters($db,$ops);
        $this->staff=new StoreStaff($db,$ops);
        $this->attendance=new Attendance($db,$ops,new WorkforceAccess($db,$ops));
    }

    public function save(Access $actor,int $company,int $id,string $key,array $input):array
    {
        $this->rosters->subject($actor,$company,$id);
        $version=Input::integer($input['version']??null,'version');
        $slotId=isset($input['slot_id'])?Input::integer($input['slot_id'],'slot_id'):null;
        $employee=isset($input['employment_id'])?Input::integer($input['employment_id'],'employment_id'):null;
        $position=Input::integer($input['position_id']??null,'position_id');
        $start=Input::instant($input['starts_at']??null,'starts_at');
        $end=Input::instant($input['ends_at']??null,'ends_at');
        $pause=Input::integer($input['break_minutes']??0,'break_minutes',0,1440);
        return $this->ops->once($actor,$company,'roster.slot',$key,compact('id','slotId','version','employee','position','start','end','pause'),function () use ($actor,$company,$id,$slotId,$version,$employee,$position,$start,$end,$pause) {
            $week=$this->rosters->draft($actor,$company,$id,$version);
            $this->rosters->range($week,$start,$end);
            if ($end-$start>86400 || $pause*60>=$end-$start) {throw new BusinessError(422,'invalid_shift_duration');}
            $scope=[$actor->groupId,$company,$id];
            if ($slotId!==null && !$this->db->row('SELECT id FROM store_slots WHERE group_id=? AND company_id=? AND roster_id=? AND id=? FOR UPDATE',[...$scope,$slotId])) {
                throw new BusinessError(404,'roster_slot_not_found');
            }
            $day=(new \DateTimeImmutable('@'.$start))->setTimezone(new \DateTimeZone($week['timezone']))->format('Y-m-d');
            if ((new Organization($this->db,$this->ops))->activeRevision($actor,$company,$position,$day)['department_id']!==$week['store_id']) {throw new BusinessError(422,'position_outside_store');}
            $slot=['id'=>$slotId,'position_id'=>$position,'starts_at'=>$start,'ends_at'=>$end];
            $loan=$employee!==null?$this->staff->eligible($actor,$company,$week,$slot,$employee):null;
            if ($slotId===null) {
                $slotId=$this->db->insert('INSERT INTO store_slots(group_id,company_id,roster_id,position_id,starts_at,ends_at,break_minutes,employment_id,loan_id) VALUES(?,?,?,?,?,?,?,?,?)',
                    [...$scope,$position,$start,$end,$pause,$employee,$loan]);
            } else {
                $this->db->run('UPDATE store_slots SET position_id=?,starts_at=?,ends_at=?,break_minutes=?,employment_id=?,loan_id=? WHERE id=?',[$position,$start,$end,$pause,$employee,$loan,$slotId]);
            }
            $this->db->run('UPDATE store_rosters SET version=version+1 WHERE id=?',[$id]);
            return ['slot_id'=>$slotId,'roster_id'=>$id,'version'=>$version+1];
        });
    }

    /** Group contiguous half-hours for each required worker, up to an eight-hour suggested shift. */
    private function blocks(array $intervals):array
    {
        $blocks=[];$active=[];$previous=null;
        foreach ($intervals as $interval) {
            $position=$interval['position_id'];$at=$interval['starts_at'];
            if ($previous!==$position) {$active=[];$previous=$position;}
            for ($level=0;$level<$interval['required_count'];$level++) {
                $index=$active[$level]??null;
                if ($index===null || $blocks[$index]['ends_at']!==$at || $at-$blocks[$index]['starts_at']>=28800) {
                    $index=count($blocks);
                    $blocks[]=['position_id'=>$position,'starts_at'=>$at,'ends_at'=>$at];
                    $active[$level]=$index;
                }
                $blocks[$index]['ends_at']=$at+1800;
            }
            $active=array_slice($active,0,$interval['required_count']);
        }
        return $blocks;
    }

    public function generate(Access $actor,int $company,int $id,string $key,int $version):array
    {
        $this->rosters->subject($actor,$company,$id);
        return $this->ops->once($actor,$company,'roster.generate',$key,compact('id','version'),function () use ($actor,$company,$id,$version) {
            $week=$this->rosters->draft($actor,$company,$id,$version);
            $scope=[$actor->groupId,$company,$id];
            if ($this->db->row('SELECT id FROM store_slots WHERE group_id=? AND company_id=? AND roster_id=? LIMIT 1',$scope)) {throw new BusinessError(409,'draft_already_has_slots');}
            $demand=$this->db->rows('SELECT position_id,starts_at,required_count FROM store_demand WHERE group_id=? AND company_id=? AND roster_id=? ORDER BY position_id,starts_at',$scope);
            $blocks=$this->blocks($demand);
            if (!$blocks) {throw new BusinessError(409,'no_staff_demand');}
            $vacancies=[];$assigned=0;
            foreach ($blocks as $slot) {
                $people=$this->db->rows("SELECT employment_id FROM assignments WHERE group_id=? AND company_id=? AND department_id=? AND position_id=?
                    UNION SELECT employment_id FROM store_loans WHERE group_id=? AND company_id=? AND receiving_store=? AND position_id=? AND state='active' ORDER BY employment_id",
                    [...array_slice($scope,0,2),$week['store_id'],$slot['position_id'],...array_slice($scope,0,2),$week['store_id'],$slot['position_id']]);
                $employee=null;$loan=null;$conflicts=[];
                foreach ($people as $candidate) {
                    try {
                        $loan=$this->staff->eligible($actor,$company,$week,$slot,$candidate['employment_id']);
                        $employee=$candidate['employment_id'];
                        break;
                    } catch (BusinessError $error) {$conflicts[]=['employment_id'=>$candidate['employment_id'],'reason'=>$error->reason];}
                }
                $slotId=$this->db->insert('INSERT INTO store_slots(group_id,company_id,roster_id,position_id,starts_at,ends_at,employment_id,loan_id) VALUES(?,?,?,?,?,?,?,?)',
                    [...$scope,$slot['position_id'],$slot['starts_at'],$slot['ends_at'],$employee,$loan]);
                if ($employee===null) {$vacancies[]=['slot_id'=>$slotId,'conflicts'=>$conflicts];} else {++$assigned;}
            }
            $this->db->run('UPDATE store_rosters SET version=version+1 WHERE id=?',[$id]);
            return ['roster_id'=>$id,'version'=>$version+1,'assigned'=>$assigned,'vacancies'=>$vacancies];
        });
    }

    public function publish(Access $actor,int $company,int $id,string $key,int $version):array
    {
        $this->rosters->subject($actor,$company,$id);
        return $this->ops->once($actor,$company,'roster.publish',$key,compact('id','version'),function () use ($actor,$company,$id,$version) {
            $week=$this->rosters->draft($actor,$company,$id,$version);
            $slots=$this->db->rows('SELECT * FROM store_slots WHERE group_id=? AND company_id=? AND roster_id=? ORDER BY employment_id,id FOR UPDATE',[$actor->groupId,$company,$id]);
            if (!$slots) {throw new BusinessError(409,'empty_roster');}
            foreach ($slots as $slot) {
                if ($slot['employment_id']!==null) {$this->issue($actor,$company,$week,$slot);}
            }
            $this->db->run("UPDATE store_rosters SET state='published',published_at=UTC_TIMESTAMP(6),version=version+1 WHERE id=?",[$id]);
            $this->ops->audit($actor,$company,'roster',$id,'roster.published',['version'=>$version+1,'slots'=>count($slots)]);
            return ['roster_id'=>$id,'version'=>$version+1,'state'=>'published','slots'=>count($slots)];
        });
    }

    /** Caller locks the slot and has already authorized publication or self-claim. */
    public function issue(Access $actor,int $company,array $week,array $slot):array
    {
        $loan=$this->staff->eligible($actor,$company,$week,$slot,$slot['employment_id']);
        $shift=$this->attendance->materializeSlot($actor,$company,$week,$slot);
        $this->db->run('UPDATE store_slots SET employment_id=?,shift_id=?,loan_id=? WHERE group_id=? AND company_id=? AND id=?',
            [$slot['employment_id'],$shift['shift_id'],$loan,$actor->groupId,$company,$slot['id']]);
        return $shift;
    }

    public function mine(Access $actor,int $company,string $week):array
    {
        $actor->company($company,'employee');
        return $this->db->rows("SELECT s.id AS slot_id,r.id AS roster_id,r.store_id,r.version,s.starts_at,s.ends_at,s.break_minutes,s.shift_id,s.position_id,
                s.employment_id,r.timezone FROM store_slots s JOIN store_rosters r ON r.group_id=s.group_id AND r.company_id=s.company_id AND r.id=s.roster_id
            JOIN employments e ON e.group_id=s.group_id AND e.company_id=s.company_id AND e.id=s.employment_id
            JOIN employees p ON p.group_id=e.group_id AND p.id=e.employee_id
            WHERE s.group_id=? AND s.company_id=? AND p.account_id=? AND r.week_start=? AND r.state='published' ORDER BY s.starts_at,s.id",
            [$actor->groupId,$company,$actor->accountId,Input::date($week,'week_start')]);
    }
}
