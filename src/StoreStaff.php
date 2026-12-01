<?php

declare(strict_types=1);

namespace PeopleSuite;

use DateTimeImmutable;
use DateTimeZone;

final class StoreStaff
{
    private readonly StoreRosters $rosters;
    private readonly WorkforceAccess $workforce;

    public function __construct(private readonly Database $db,private readonly Operations $ops)
    {
        $this->rosters=new StoreRosters($db,$ops);
        $this->workforce=new WorkforceAccess($db,$ops);
    }

    public function own(Access $actor,int $company,int $employment):void
    {
        $actor->company($company,'employee');
        if (!$this->db->row('SELECT e.id FROM employments e JOIN employees p ON p.group_id=e.group_id AND p.id=e.employee_id
            WHERE e.group_id=? AND e.company_id=? AND e.id=? AND p.account_id=?',[$actor->groupId,$company,$employment,$actor->accountId])) {
            throw new BusinessError(404,'employment_not_found');
        }
    }

    public function available(Access $actor,int $company,string $key,array $input):array
    {
        $employment=Input::integer($input['employment_id']??null,'employment_id');
        $this->own($actor,$company,$employment);
        $start=Input::instant($input['starts_at']??null,'starts_at');
        $end=Input::instant($input['ends_at']??null,'ends_at');
        if ($end<=$start) {throw new BusinessError(422,'invalid_availability_interval');}
        $allowed=Input::integer($input['available']??1,'available',0,1);
        return $this->ops->once($actor,$company,'roster.available',$key,compact('employment','start','end','allowed'),function () use ($actor,$company,$employment,$start,$end,$allowed) {
            $this->workforce->lockEmployment($actor,$company,$employment);
            $params=[$actor->groupId,$company,$employment,$start,$end];
            if ($allowed) {
                $this->db->run('INSERT INTO store_availability(group_id,company_id,employment_id,starts_at,ends_at) VALUES(?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE starts_at=store_availability.starts_at',$params);
            } else {
                $this->db->run('DELETE FROM store_availability WHERE group_id=? AND company_id=? AND employment_id=? AND starts_at=? AND ends_at=?',$params);
            }
            return ['employment_id'=>$employment,'available'=>$allowed,'starts_at'=>$start,'ends_at'=>$end];
        });
    }

    private function assignment(Access $actor,int $company,int $employment,string $first,string $last):array
    {
        return $this->db->row('SELECT department_id,position_id FROM assignments WHERE group_id=? AND company_id=? AND employment_id=?
            AND effective_from<=? AND (effective_until IS NULL OR effective_until>?)',[$actor->groupId,$company,$employment,$first,$last])
            ?? throw new BusinessError(409,'assignment_dates_do_not_cover_shift');
    }

    public function offer(Access $actor,int $company,string $key,array $input):array
    {
        $home=Input::integer($input['home_store']??null,'home_store');
        $this->rosters->manage($actor,$company,$home);
        $store=Input::integer($input['receiving_store']??null,'receiving_store');
        $employment=Input::integer($input['employment_id']??null,'employment_id');
        $position=Input::integer($input['position_id']??null,'position_id');
        $first=Input::date($input['starts_on']??null,'starts_on');
        $last=Input::date($input['ends_on']??null,'ends_on');
        $share=Input::integer($input['home_share_bps']??null,'home_share_bps',0,10000);
        if ($first>$last || $store===$home) {throw new BusinessError(422,'invalid_loan');}
        return $this->ops->once($actor,$company,'roster.loan-offer',$key,compact('home','store','employment','position','first','last','share'),function () use ($actor,$company,$home,$store,$employment,$position,$first,$last,$share) {
            $this->rosters->manage($actor,$company,$home);
            $this->workforce->lockEmployment($actor,$company,$employment,$last);
            if ($this->assignment($actor,$company,$employment,$first,$last)['department_id']!==$home) {throw new BusinessError(404,'employment_not_found');}
            $org=new Organization($this->db,$this->ops);
            if ($org->activeRevision($actor,$company,$position,$first)['department_id']!==$store ||
                $org->activeRevision($actor,$company,$position,$last)['department_id']!==$store) {throw new BusinessError(422,'position_outside_store');}
            $id=$this->db->insert('INSERT INTO store_loans(group_id,company_id,employment_id,home_store,receiving_store,position_id,starts_on,ends_on,home_share_bps,offered_by) VALUES(?,?,?,?,?,?,?,?,?,?)',
                [$actor->groupId,$company,$employment,$home,$store,$position,$first,$last,$share,$actor->accountId]);
            return ['loan_id'=>$id,'state'=>'offered'];
        });
    }

    private function loan(Access $actor,int $company,int $id,string $action,bool $lock=false):array
    {
        $loan=$this->db->row('SELECT * FROM store_loans WHERE group_id=? AND company_id=? AND id=?'.($lock?' FOR UPDATE':''),[$actor->groupId,$company,$id]);
        if (!$loan) {throw new BusinessError(404,'loan_not_found');}
        $this->rosters->manage($actor,$company,$loan[$action==='approve'?'receiving_store':'home_store']);
        return $loan;
    }

    public function decide(Access $actor,int $company,int $id,string $action,string $key):array
    {
        if (!in_array($action,['approve','revoke'],true)) {throw new BusinessError(404,'route_not_found');}
        $this->loan($actor,$company,$id,$action);
        return $this->ops->once($actor,$company,'roster.loan-'.$action,$key,['loan'=>$id],function () use ($actor,$company,$id,$action) {
            $loan=$this->loan($actor,$company,$id,$action,true);
            $this->workforce->lockEmployment($actor,$company,$loan['employment_id']);
            if ($action==='approve') {
                if ($loan['state']!=='offered' || $actor->accountId===$loan['offered_by']) {throw new BusinessError(409,'independent_receiving_approval_required');}
                if ($this->db->row("SELECT id FROM store_loans WHERE group_id=? AND company_id=? AND employment_id=? AND state='active' AND starts_on<=? AND ends_on>=? LIMIT 1",
                    [$actor->groupId,$company,$loan['employment_id'],$loan['ends_on'],$loan['starts_on']])) {throw new BusinessError(409,'loan_dates_overlap');}
                $this->db->run("UPDATE store_loans SET state='active',approved_by=? WHERE id=?",[$actor->accountId,$id]);
                return ['loan_id'=>$id,'state'=>'active'];
            }
            $this->db->run("UPDATE store_loans SET state='revoked' WHERE id=?",[$id]);
            return ['loan_id'=>$id,'state'=>'revoked'];
        });
    }

    /** Called under the employment lock for assignment and publication. */
    public function eligible(Access $actor,int $company,array $week,array $slot,int $employee):?int
    {
        $start=(int)$slot['starts_at'];$end=(int)$slot['ends_at'];
        $tz=new DateTimeZone($week['timezone']);
        $first=(new DateTimeImmutable('@'.$start))->setTimezone($tz)->format('Y-m-d');
        $last=(new DateTimeImmutable('@'.($end-1)))->setTimezone($tz)->format('Y-m-d');
        $scope=[$actor->groupId,$company,$employee];
        $employment=$this->workforce->lockEmployment($actor,$company,$employee,$first);
        if ($employment['ends_before']!==null && $last>=$employment['ends_before']) {
            throw new BusinessError(409,'employment_not_effective',['workday'=>$last]);
        }
        $this->workforce->requireNewWorkAllowed($actor,$company,$employee,$last);
        $assignment=$this->assignment($actor,$company,$employee,$first,$last);
        $role=(new Organization($this->db,$this->ops))->activeRevision($actor,$company,$slot['position_id'],$last);
        if ($role['department_id']!==$week['store_id']) {throw new BusinessError(409,'position_outside_store');}
        $loan=null;
        if ($assignment['department_id']!==$week['store_id'] || $assignment['position_id']!==$slot['position_id']) {
            $loan=$this->db->row("SELECT id FROM store_loans WHERE group_id=? AND company_id=? AND employment_id=? AND home_store=? AND receiving_store=?
                AND position_id=? AND state='active' AND starts_on<=? AND ends_on>=?",[...$scope,$assignment['department_id'],$week['store_id'],$slot['position_id'],$first,$last]);
            if (!$loan) {throw new BusinessError(409,'worker_not_qualified_for_store');}
        }
        $windows=$this->db->rows('SELECT starts_at,ends_at FROM store_availability WHERE group_id=? AND company_id=? AND employment_id=? AND starts_at<? AND ends_at>? ORDER BY starts_at,ends_at',
            [...$scope,$end,$start]);
        $covered=$start;
        foreach ($windows as $window) {
            if ($window['starts_at']>$covered) {break;}
            $covered=max($covered,$window['ends_at']);
        }
        if ($covered<$end) {throw new BusinessError(409,'outside_worker_availability');}
        if ($this->db->row("SELECT id FROM leave_requests WHERE group_id=? AND company_id=? AND employment_id=? AND state='approved' AND workday BETWEEN ? AND ? LIMIT 1",[...$scope,$first,$last])) {
            throw new BusinessError(409,'worker_on_leave');
        }
        $rest=$week['rest_minutes']*60;
        $conflict=$this->db->row("SELECT h.id FROM shifts h LEFT JOIN store_slots s ON s.group_id=h.group_id AND s.company_id=h.company_id AND s.shift_id=h.id
            LEFT JOIN store_rosters r ON r.group_id=s.group_id AND r.company_id=s.company_id AND r.id=s.roster_id
            WHERE h.group_id=? AND h.company_id=? AND h.employment_id=? AND h.state='scheduled' AND h.id<>?
            AND h.starts_at<?+GREATEST(?,COALESCE(r.rest_minutes,0)*60) AND h.ends_at>?-GREATEST(?,COALESCE(r.rest_minutes,0)*60) LIMIT 1",
            [...$scope,$slot['shift_id']??0,$end,$rest,$start,$rest]);
        if (!$conflict) {
            $conflict=$this->db->row("SELECT s.id FROM store_slots s JOIN store_rosters r ON r.group_id=s.group_id AND r.company_id=s.company_id AND r.id=s.roster_id
                WHERE s.group_id=? AND s.company_id=? AND s.employment_id=? AND r.state='draft' AND s.id<>?
                AND s.starts_at<?+GREATEST(?,r.rest_minutes*60) AND s.ends_at>?-GREATEST(?,r.rest_minutes*60) LIMIT 1",
                [...$scope,$slot['id']??0,$end,$rest,$start,$rest]);
        }
        if ($conflict) {throw new BusinessError(409,'insufficient_rest_or_shift_overlap');}
        return $loan['id']??null;
    }
}
