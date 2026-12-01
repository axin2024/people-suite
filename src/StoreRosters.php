<?php

declare(strict_types=1);

namespace PeopleSuite;

use DateTimeImmutable;
use DateTimeZone;

final class StoreRosters
{
    public function __construct(private readonly Database $db,private readonly Operations $ops)
    {
    }

    public function manage(Access $actor,int $company,int $store):void
    {
        $roles=$actor->roles($company);
        $record=$this->db->row('SELECT id FROM departments WHERE group_id=? AND company_id=? AND id=?',[$actor->groupId,$company,$store]);
        if (!$record || !(in_array('hr',$roles,true) || (in_array('manager',$roles,true) && $this->db->row(
            'SELECT account_id FROM store_managers WHERE group_id=? AND company_id=? AND store_id=? AND account_id=?',
            [$actor->groupId,$company,$store,$actor->accountId])))) {throw new BusinessError(404,'store_not_found');}
    }

    public function grant(Access $actor,int $company,string $key,array $input):array
    {
        $actor->company($company,'hr');
        $store=Input::integer($input['store_id']??null,'store_id');
        $account=Input::integer($input['account_id']??null,'account_id');
        $allowed=Input::integer($input['allowed']??null,'allowed',0,1);
        $this->manage($actor,$company,$store);
        return $this->ops->once($actor,$company,'roster.grant',$key,compact('store','account','allowed'),function () use ($actor,$company,$store,$account,$allowed) {
            $params=[$actor->groupId,$company,$store,$account];
            if ($allowed) {
                if (!$this->db->row("SELECT account_id FROM company_roles WHERE group_id=? AND company_id=? AND account_id=? AND role='manager' FOR SHARE",[$actor->groupId,$company,$account])) {
                    throw new BusinessError(422,'store_manager_role_required');
                }
                $this->db->run('INSERT INTO store_managers(group_id,company_id,store_id,account_id) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE account_id=store_managers.account_id',$params);
            } else {
                $this->db->run('DELETE FROM store_managers WHERE group_id=? AND company_id=? AND store_id=? AND account_id=?',$params);
            }
            return ['store_id'=>$store,'account_id'=>$account,'allowed'=>$allowed];
        });
    }

    public function open(Access $actor,int $company,string $key,array $input):array
    {
        $store=Input::integer($input['store_id']??null,'store_id');
        $this->manage($actor,$company,$store);
        $week=Input::date($input['week_start']??null,'week_start');
        if ((new DateTimeImmutable($week,new DateTimeZone('UTC')))->format('N')!=='1') {throw new BusinessError(422,'week_must_start_monday');}
        $rest=Input::integer($input['rest_minutes']??600,'rest_minutes',0,2880);
        $copy=isset($input['copy_roster_id'])?Input::integer($input['copy_roster_id'],'copy_roster_id'):null;
        return $this->ops->once($actor,$company,'roster.open',$key,compact('store','week','rest','copy'),function () use ($actor,$company,$store,$week,$rest,$copy) {
            $g=$actor->groupId;
            $this->db->row('SELECT id FROM departments WHERE group_id=? AND company_id=? AND id=? FOR UPDATE',[$g,$company,$store]);
            $this->manage($actor,$company,$store);
            if ($this->db->row('SELECT id FROM store_rosters WHERE group_id=? AND company_id=? AND store_id=? AND week_start=?',[$g,$company,$store,$week])) {
                throw new BusinessError(409,'store_week_exists');
            }
            $zone=$this->db->row('SELECT timezone FROM companies WHERE group_id=? AND id=?',[$g,$company])['timezone'];
            $id=$this->db->insert('INSERT INTO store_rosters(group_id,company_id,store_id,week_start,timezone,rest_minutes) VALUES(?,?,?,?,?,?)',[$g,$company,$store,$week,$zone,$rest]);
            if ($copy!==null) {
                $source=$this->subject($actor,$company,$copy,true);
                if ($source['store_id']!==$store || $source['week_start']===$week) {throw new BusinessError(422,'template_store_mismatch');}
                $timezone=new DateTimeZone($zone);
                $start=new DateTimeImmutable($week,$timezone);
                $rows=$this->db->rows('SELECT position_id,starts_at,required_count FROM store_demand WHERE group_id=? AND company_id=? AND roster_id=? ORDER BY starts_at',[$g,$company,$copy]);
                foreach ($rows as $row) {
                    $old=(new DateTimeImmutable('@'.$row['starts_at']))->setTimezone(new DateTimeZone($source['timezone']));
                    $day=$start->modify('+'.((int)$old->format('N')-1).' days');
                    $at=$day->setTime((int)$old->format('G'),(int)$old->format('i'));
                    if ($at->format('H:i')!==$old->format('H:i')) {throw new BusinessError(409,'template_time_missing_after_dst_change');}
                    $this->put($g,$company,$id,$row['position_id'],$at->getTimestamp(),$row['required_count']);
                }
            }
            return ['id'=>$id,'version'=>1,'week_start'=>$week,'store_id'=>$store];
        });
    }

    public function subject(Access $actor,int $company,int $id,bool $lock=false):array
    {
        $week=$this->db->row('SELECT * FROM store_rosters WHERE group_id=? AND company_id=? AND id=?'.($lock?' FOR UPDATE':''),[$actor->groupId,$company,$id]);
        if (!$week) {throw new BusinessError(404,'roster_not_found');}
        $this->manage($actor,$company,$week['store_id']);
        return $week;
    }

    public function draft(Access $actor,int $company,int $id,int $version):array
    {
        $week=$this->subject($actor,$company,$id,true);
        if ($week['state']!=='draft' || $week['version']!==$version) {throw new BusinessError(409,'refresh_roster_draft');}
        return $week;
    }

    public function range(array $week,int $from,int $until):void
    {
        $tz=new DateTimeZone($week['timezone']);
        $weekStart=new DateTimeImmutable($week['week_start'],$tz);
        $first=(new DateTimeImmutable('@'.$from))->setTimezone($tz);
        if ($from<$weekStart->getTimestamp() || $until>$weekStart->modify('+7 days')->getTimestamp() || $until<=$from ||
            !in_array($first->format('i:s'),['00:00','30:00'],true) || ($until-$from)%1800!==0) {
            throw new BusinessError(422,'interval_must_cover_half_hours_in_roster_week');
        }
    }

    public function demand(Access $actor,int $company,int $id,string $key,array $input):array
    {
        $this->subject($actor,$company,$id);
        $version=Input::integer($input['version']??null,'version');
        $position=Input::integer($input['position_id']??null,'position_id');
        $from=Input::instant($input['starts_at']??null,'starts_at');
        $until=Input::instant($input['ends_at']??null,'ends_at');
        $count=Input::integer($input['required_count']??null,'required_count',0,1000);
        return $this->ops->once($actor,$company,'roster.demand',$key,compact('id','version','position','from','until','count'),function () use ($actor,$company,$id,$version,$position,$from,$until,$count) {
            $week=$this->draft($actor,$company,$id,$version);
            $this->range($week,$from,$until);
            $zone=new DateTimeZone($week['timezone']);
            $org=new Organization($this->db,$this->ops);
            $checked=[];
            for ($at=$from;$at<$until;$at+=1800) {
                $day=(new DateTimeImmutable('@'.$at))->setTimezone($zone)->format('Y-m-d');
                if (!isset($checked[$day])) {
                    $revision=$org->activeRevision($actor,$company,$position,$day);
                    if ($revision['department_id']!==$week['store_id']) {throw new BusinessError(422,'position_outside_store');}
                    $checked[$day]=true;
                }
                $this->put($actor->groupId,$company,$id,$position,$at,$count);
            }
            $this->db->run('UPDATE store_rosters SET version=version+1 WHERE id=?',[$id]);
            return ['roster_id'=>$id,'version'=>$version+1,'intervals'=>intdiv($until-$from,1800)];
        });
    }

    private function put(int $group,int $company,int $id,int $position,int $at,int $count):void
    {
        $this->db->run('INSERT INTO store_demand(group_id,company_id,roster_id,position_id,starts_at,required_count) VALUES(?,?,?,?,?,?) AS incoming
            ON DUPLICATE KEY UPDATE required_count=incoming.required_count',[$group,$company,$id,$position,$at,$count]);
    }

    public function board(Access $actor,int $company,int $id):array
    {
        $week=$this->subject($actor,$company,$id);
        $params=[$actor->groupId,$company,$id];
        $week['intervals']=$this->db->rows('SELECT d.position_id,d.starts_at,d.required_count,
            (SELECT COUNT(*) FROM store_slots s WHERE s.group_id=d.group_id AND s.company_id=d.company_id AND s.roster_id=d.roster_id
                AND s.position_id=d.position_id AND s.employment_id IS NOT NULL AND s.starts_at<=d.starts_at AND s.ends_at>=d.starts_at+1800) AS assigned_count
            FROM store_demand d WHERE d.group_id=? AND d.company_id=? AND d.roster_id=? ORDER BY d.starts_at,d.position_id',$params);
        foreach ($week['intervals'] as &$interval) {$interval['gap']=max(0,$interval['required_count']-$interval['assigned_count']);}
        unset($interval);
        $week['slots']=$this->db->rows('SELECT id,position_id,starts_at,ends_at,break_minutes,employment_id,shift_id FROM store_slots WHERE group_id=? AND company_id=? AND roster_id=? ORDER BY starts_at,id',$params);
        return $week;
    }
}
