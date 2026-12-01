<?php

declare(strict_types=1);

namespace PeopleSuite;

final class StoreCosting
{
    public function __construct(private readonly Database $db)
    {
    }

    public function rate(Access $actor,int $company,string $key,array $input):array
    {
        $actor->company($company,'payroll_maker');
        $position=Input::integer($input['position_id']??null,'position_id');
        $date=Input::date($input['starts_on']??null,'starts_on');
        $price=Input::integer($input['hourly_minor']??null,'hourly_minor',0,1000000000);
        return (new Operations($this->db))->once($actor,$company,'roster.rate',$key,compact('position','date','price'),function () use ($actor,$company,$position,$date,$price) {
            $ops=new Operations($this->db);
            (new Organization($this->db,$ops))->activeRevision($actor,$company,$position,$date);
            $scope=[$actor->groupId,$company,$position];
            $this->db->row('SELECT id FROM positions WHERE group_id=? AND company_id=? AND id=? FOR UPDATE',$scope);
            $existing=$this->db->row('SELECT id,hourly_minor FROM store_hour_rates WHERE group_id=? AND company_id=? AND position_id=? AND starts_on=?',[...$scope,$date]);
            if ($existing && $existing['hourly_minor']!==$price) {throw new BusinessError(409,'effective_rate_already_set');}
            if ($existing) {return ['rate_id'=>$existing['id'],'position_id'=>$position,'starts_on'=>$date,'hourly_minor'=>$price];}
            $id=$this->db->insert('INSERT INTO store_hour_rates(group_id,company_id,position_id,starts_on,hourly_minor,created_by) VALUES(?,?,?,?,?,?)',[$actor->groupId,$company,$position,$date,$price,$actor->accountId]);
            return ['rate_id'=>$id,'position_id'=>$position,'starts_on'=>$date,'hourly_minor'=>$price];
        });
    }

    public function post(Access $actor,int $company,int $review,string $key):array
    {
        $actor->company($company,'payroll_maker');
        return (new Operations($this->db))->once($actor,$company,'roster.cost-post',$key,['review_id'=>$review],function () use ($actor,$company,$review) {
            $scope=[$actor->groupId,$company];
            $row=$this->db->row('SELECT * FROM store_time_reviews WHERE group_id=? AND company_id=? AND id=? FOR UPDATE',[...$scope,$review]);
            if (!$row) {throw new BusinessError(404,'time_review_not_found');}
            $this->db->row('SELECT id FROM shifts WHERE group_id=? AND company_id=? AND id=? FOR UPDATE',[...$scope,$row['shift_id']]);
            $result=$this->db->row('SELECT id AS entry_id,posting_period,home_minor,receiving_minor FROM store_cost_entries WHERE group_id=? AND company_id=? AND review_id=?',[...$scope,$review]);
            if ($result) {return $result;}
            $prior=$this->db->row('SELECT COUNT(*) AS n,MIN(id) AS original_id,COALESCE(SUM(home_minor),0) AS home_total,COALESCE(SUM(receiving_minor),0) AS receiving_total
                FROM store_cost_entries WHERE group_id=? AND company_id=? AND shift_id=?',[...$scope,$row['shift_id']]);
            if ((int)$prior['n']!==$row['revision']-1) {throw new BusinessError(409,'post_previous_time_review_first');}
            $month=substr($row['workday'],0,7).'-01';
            $posting=$month;
            do {
                $run=$this->db->row('SELECT state FROM payroll_runs WHERE group_id=? AND company_id=? AND period_start=? FOR UPDATE',[...$scope,$posting]);
                if (!in_array($run['state']??null,['closed','published'],true)) {break;}
                $posting=(new \DateTimeImmutable($posting))->modify('first day of next month')->format('Y-m-d');
            } while (true);
            $total=intdiv($row['hourly_minor']*$row['worked_minutes']+30,60);
            $home=intdiv($total*$row['home_share_bps']+5000,10000);
            $receiving=$total-$home-(int)$prior['receiving_total'];
            $home-=(int)$prior['home_total'];
            $id=$this->db->insert('INSERT INTO store_cost_entries(group_id,company_id,review_id,shift_id,original_entry_id,source_period,posting_period,home_minor,receiving_minor,posted_by)
                VALUES(?,?,?,?,?,?,?,?,?,?)',[...$scope,$review,$row['shift_id'],$prior['original_id'],$month,$posting,$home,$receiving,$actor->accountId]);
            return ['entry_id'=>$id,'posting_period'=>$posting,'home_minor'=>$home,'receiving_minor'=>$receiving];
        });
    }

    private const DETAIL='SELECT e.id,e.original_entry_id,e.source_period,e.posting_period,e.home_minor,e.receiving_minor,v.id AS review_id,
        v.shift_id,v.employment_id,v.worked_minutes,v.revision,v.hourly_minor,v.home_store,v.receiving_store,v.currency,v.home_share_bps
        FROM store_cost_entries e JOIN store_time_reviews v ON v.group_id=e.group_id AND v.company_id=e.company_id AND v.id=e.review_id ';

    public function month(Access $actor,int $company,string $month):array
    {
        $actor->company($company,'payroll_maker','payroll_reviewer');
        $date=Input::date($month,'period_start');
        if (!str_ends_with($date,'-01')) {throw new BusinessError(422,'period_must_start_on_first_day');}
        $scope=[$actor->groupId,$company];
        $pending=$this->db->rows("SELECT v.id AS review_id,v.shift_id,v.employment_id,v.worked_minutes,v.revision,v.workday FROM store_time_reviews v
            WHERE v.group_id=? AND v.company_id=? AND v.workday>=? AND v.workday<DATE_ADD(?,INTERVAL 1 MONTH) AND NOT EXISTS
            (SELECT 1 FROM store_cost_entries e WHERE e.group_id=v.group_id AND e.company_id=v.company_id AND e.review_id=v.id) ORDER BY v.shift_id,v.revision",[...$scope,$date,$date]);
        return ['pending'=>$pending,'entries'=>$this->db->rows(self::DETAIL.'WHERE e.group_id=? AND e.company_id=? AND e.posting_period=? ORDER BY e.id',[...$scope,$date])];
    }

    public function freeze(array $scope,int $trial,string $month,int $watermark):void
    {
        $this->db->run('INSERT INTO store_trial_costs(group_id,company_id,trial_id,entry_id) SELECT e.group_id,e.company_id,?,e.id FROM store_cost_entries e
            JOIN store_time_reviews v ON v.group_id=e.group_id AND v.company_id=e.company_id AND v.id=e.review_id
            WHERE e.group_id=? AND e.company_id=? AND e.posting_period=? AND v.watermark<=?',[$trial,...$scope,$month,$watermark]);
    }

    public function forTrial(array $scope,int $trial):array
    {
        return $this->db->rows(self::DETAIL.'JOIN store_trial_costs t ON t.group_id=e.group_id AND t.company_id=e.company_id AND t.entry_id=e.id
            WHERE t.group_id=? AND t.company_id=? AND t.trial_id=? ORDER BY e.id',[...$scope,$trial]);
    }

    public function verifyCurrent(array $scope,int $trial,string $month):void
    {
        if ($this->db->row('SELECT e.id FROM store_cost_entries e WHERE e.group_id=? AND e.company_id=? AND e.posting_period=? AND NOT EXISTS
            (SELECT 1 FROM store_trial_costs t WHERE t.group_id=e.group_id AND t.company_id=e.company_id AND t.trial_id=? AND t.entry_id=e.id) LIMIT 1',[...$scope,$month,$trial])) {
            throw new BusinessError(409,'roster_costs_changed_recalculate_trial');
        }
        if ($this->db->row('SELECT v.id FROM store_time_reviews v WHERE v.group_id=? AND v.company_id=? AND v.workday>=? AND v.workday<DATE_ADD(?,INTERVAL 1 MONTH)
            AND NOT EXISTS(SELECT 1 FROM store_cost_entries e WHERE e.group_id=v.group_id AND e.company_id=v.company_id AND e.review_id=v.id) LIMIT 1',[...$scope,$month,$month])) {
            throw new BusinessError(409,'approved_roster_hours_await_settlement');
        }
    }
}
