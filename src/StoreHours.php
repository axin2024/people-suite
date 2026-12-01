<?php

declare(strict_types=1);

namespace PeopleSuite;

final class StoreHours
{
    private readonly Attendance $attendance;
    private readonly StoreRosters $rosters;
    private readonly StoreStaff $staff;
    private readonly WorkforceAccess $workforce;

    public function __construct(private readonly Database $db,private readonly Operations $ops)
    {
        $this->workforce=new WorkforceAccess($db,$ops);
        $this->attendance=new Attendance($db,$ops,$this->workforce);
        $this->rosters=new StoreRosters($db,$ops);
        $this->staff=new StoreStaff($db,$ops);
    }

    private function subject(Access $actor,int $company,int $id,string $role,bool $lock=false):array
    {
        $shift=$this->db->row("SELECT h.id,h.starts_at,h.ends_at,h.employment_id,h.workday,s.id AS slot_id,s.break_minutes,s.position_id,s.loan_id,
                r.store_id,r.timezone,p.account_id,UNIX_TIMESTAMP() AS observed_at
            FROM shifts h JOIN store_slots s ON s.group_id=h.group_id AND s.company_id=h.company_id AND s.shift_id=h.id
            JOIN store_rosters r ON r.group_id=s.group_id AND r.company_id=s.company_id AND r.id=s.roster_id
            JOIN employments e ON e.group_id=h.group_id AND e.company_id=h.company_id AND e.id=h.employment_id
            JOIN employees p ON p.group_id=e.group_id AND p.id=e.employee_id
            WHERE h.group_id=? AND h.company_id=? AND h.id=? AND h.state='scheduled' AND r.state='published'".($lock?' FOR UPDATE':''),
            [$actor->groupId,$company,$id]);
        if (!$shift) {throw new BusinessError(404,'roster_shift_not_found');}
        if ($role==='employee' || ($role==='read' && $shift['account_id']===$actor->accountId)) {
            $this->staff->own($actor,$company,$shift['employment_id']);
        } else {
            $this->rosters->manage($actor,$company,$shift['store_id']);
        }
        if ($lock) {$this->workforce->lockEmployment($actor,$company,$shift['employment_id']);}
        return $shift;
    }

    private function facts(Access $actor,int $company,array $shift):array
    {
        $scope=[$actor->groupId,$company,$shift['id']];
        $raw=$this->attendance->rosterEvidence($actor,$company,$shift);
        $events=$this->db->rows('SELECT id,direction,punched_at FROM punch_events WHERE group_id=? AND company_id=? AND shift_id=? ORDER BY punched_at,id',$scope);
        $planned=intdiv($shift['ends_at']-$shift['starts_at'],60)-$shift['break_minutes'];
        $span=$events?intdiv(end($events)['punched_at']-$events[0]['punched_at'],60):0;
        $net=min($raw['worked_minutes'],max(0,$span-$shift['break_minutes']));
        $flags=$raw['anomalies'];
        $tz=new \DateTimeZone($shift['timezone']);
        $endDay=(new \DateTimeImmutable('@'.($shift['ends_at']-1)))->setTimezone($tz)->format('Y-m-d');
        if ($shift['workday']!==$endDay) {$flags[]='cross_midnight';}
        if ($net>$planned) {$flags[]='over_plan';}
        $correction=$this->db->row("SELECT id,seq,attendance_version,actual_in,actual_out,reason FROM store_time_corrections WHERE group_id=? AND company_id=? AND shift_id=? AND state='pending' ORDER BY seq DESC LIMIT 1",$scope);
        $review=$this->db->row('SELECT id,revision,worked_minutes,attendance_version,reason FROM store_time_reviews WHERE group_id=? AND company_id=? AND shift_id=? ORDER BY revision DESC LIMIT 1',$scope);
        return ['shift_id'=>$shift['id'],'employment_id'=>$shift['employment_id'],'workday'=>$shift['workday'],'store_id'=>$shift['store_id'],'attendance_version'=>$raw['version'],
            'starts_at'=>$shift['starts_at'],'ends_at'=>$shift['ends_at'],'observed_at'=>$shift['observed_at'],
            'punches'=>$events,'clock_minutes'=>$net,'planned_minutes'=>$planned,'break_minutes'=>$shift['break_minutes'],'flags'=>$flags,'clock_anomalies'=>$raw['anomalies'],'correction'=>$correction,'review'=>$review];
    }

    public function view(Access $actor,int $company,int $id):array
    {
        return $this->facts($actor,$company,$this->subject($actor,$company,$id,'read'));
    }

    public function correct(Access $actor,int $company,int $id,string $key,array $input):array
    {
        $this->subject($actor,$company,$id,'employee');
        $from=Input::instant($input['actual_in']??null,'actual_in');
        $end=Input::instant($input['actual_out']??null,'actual_out');
        $reason=Input::text($input['reason']??null,'reason',600);
        $version=Input::integer($input['attendance_version']??null,'attendance_version');
        return $this->ops->once($actor,$company,'roster.time-correction',$key,compact('id','from','end','reason','version'),function () use ($actor,$company,$id,$from,$end,$reason,$version) {
            $shift=$this->subject($actor,$company,$id,'employee',true);
            $facts=$this->facts($actor,$company,$shift);
            if ($version!==$facts['attendance_version']) {throw new BusinessError(409,'refresh_clock_evidence');}
            if ($from<$shift['starts_at']-21600 || $end>$shift['ends_at']+21600 || $end>$shift['observed_at'] || $end-$from>86400 || $end-$from<=$shift['break_minutes']*60) {
                throw new BusinessError(422,'invalid_correction_interval');
            }
            $scope=[$actor->groupId,$company,$id];
            $seq=$this->db->row('SELECT COALESCE(MAX(seq),0)+1 AS n FROM store_time_corrections WHERE group_id=? AND company_id=? AND shift_id=?',$scope)['n'];
            $this->db->run("UPDATE store_time_corrections SET state='replaced' WHERE group_id=? AND company_id=? AND shift_id=? AND state='pending'",$scope);
            $correction=$this->db->insert('INSERT INTO store_time_corrections(group_id,company_id,shift_id,seq,attendance_version,actual_in,actual_out,reason,submitted_by) VALUES(?,?,?,?,?,?,?,?,?)',
                [...$scope,$seq,$version,$from,$end,$reason,$actor->accountId]);
            return ['shift_id'=>$id,'correction_id'=>$correction,'state'=>'pending'];
        });
    }

    public function approve(Access $actor,int $company,int $id,string $key,array $input):array
    {
        $this->subject($actor,$company,$id,'manager');
        $expected=Input::integer($input['attendance_version']??null,'attendance_version');
        $correction=isset($input['correction_id'])?Input::integer($input['correction_id'],'correction_id'):null;
        $reason=Input::text($input['reason']??null,'reason',600);
        return $this->ops->once($actor,$company,'roster.time-approve',$key,compact('id','expected','correction','reason'),function () use ($actor,$company,$id,$expected,$correction,$reason) {
            $shift=$this->subject($actor,$company,$id,'manager',true);
            if ($shift['account_id']===$actor->accountId || $shift['observed_at']<$shift['ends_at']) {throw new BusinessError(409,'independent_review_after_shift_required');}
            $facts=$this->facts($actor,$company,$shift);
            $pending=$facts['correction'];$prior=$facts['review'];
            if ($facts['attendance_version']!==$expected || ($pending['id']??null)!==$correction || ($pending && $pending['attendance_version']!==$expected)) {throw new BusinessError(409,'refresh_clock_evidence');}
            if (!$pending && $prior && $prior['attendance_version']===$expected) {return ['shift_id'=>$id,'review_id'=>$prior['id'],'worked_minutes'=>$prior['worked_minutes'],'revision'=>$prior['revision']];}
            if (!$pending && $facts['clock_anomalies']) {throw new BusinessError(409,'employee_correction_required',['flags'=>$facts['flags']]);}
            $minutes=$pending?intdiv($pending['actual_out']-$pending['actual_in'],60)-$shift['break_minutes']:$facts['clock_minutes'];
            if ($minutes<1) {throw new BusinessError(409,'no_worked_minutes');}
            $scope=[$actor->groupId,$company];
            $this->db->row('SELECT id FROM payroll_runs WHERE group_id=? AND company_id=? AND period_start=? FOR UPDATE',
                [...$scope,substr($shift['workday'],0,7).'-01']);
            $original=$this->db->row('SELECT home_store,receiving_store,home_share_bps,rate_id,hourly_minor,currency FROM store_time_reviews WHERE group_id=? AND company_id=? AND shift_id=? AND revision=1',[...$scope,$id]);
            if ($original===null) {
                $terms=$this->db->row('SELECT t.id AS rate_id,t.hourly_minor,c.currency FROM store_hour_rates t JOIN companies c ON c.group_id=t.group_id AND c.id=t.company_id
                    WHERE t.group_id=? AND t.company_id=? AND t.position_id=? AND t.starts_on<=? ORDER BY t.starts_on DESC LIMIT 1',[...$scope,$shift['position_id'],$shift['workday']]);
                if (!$terms) {throw new BusinessError(409,'effective_hourly_rate_required');}
                $loan=$shift['loan_id']?$this->db->row('SELECT home_store,receiving_store,home_share_bps FROM store_loans WHERE group_id=? AND company_id=? AND id=?',[...$scope,$shift['loan_id']]):null;
                $original=$terms+($loan??['home_store'=>$shift['store_id'],'receiving_store'=>$shift['store_id'],'home_share_bps'=>10000]);
            }
            $native=$this->attendance->approveRosterMinutes($actor,$company,$shift,$expected,$minutes,['flags'=>$facts['flags'],'punch_ids'=>array_column($facts['punches'],'id'),
                'correction_id'=>$correction,'break_minutes'=>$shift['break_minutes']],$reason);
            $rev=($prior['revision']??0)+1;
            $review=$this->db->insert('INSERT INTO store_time_reviews(group_id,company_id,slot_id,shift_id,employment_id,workday,revision,attendance_version,watermark,correction_id,worked_minutes,
                home_store,receiving_store,home_share_bps,rate_id,hourly_minor,currency,reviewer_id,reason) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [...$scope,$shift['slot_id'],$id,$shift['employment_id'],$shift['workday'],$rev,$native['version'],$native['watermark'],$correction,$minutes,
                $original['home_store'],$original['receiving_store'],$original['home_share_bps'],$original['rate_id'],$original['hourly_minor'],$original['currency'],$actor->accountId,$reason]);
            if ($correction) {$this->db->run("UPDATE store_time_corrections SET state='approved' WHERE id=?",[$correction]);}
            return ['shift_id'=>$id,'review_id'=>$review,'worked_minutes'=>$minutes,'revision'=>$rev];
        });
    }
}
