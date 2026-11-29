<?php

declare(strict_types=1);

namespace PeopleSuite;

use DateTimeImmutable;
use DateTimeZone;

final class MovementReport
{
    public function __construct(private readonly Database $db) {}

    public function month(Access $actor,int $company,string $period): array
    {
        $actor->company($company,'hr','payroll_reviewer');
        if (!str_ends_with($period,'-01')) throw new BusinessError(422,'invalid_field',['field'=>'period']);
        return $this->db->transaction(function () use ($actor,$company,$period) {
            $scope=[$actor->groupId,$company];
            $clock=$this->db->row('SELECT timezone,UTC_TIMESTAMP() utc_now FROM companies WHERE group_id=? AND id=?',$scope);
            $zone=new DateTimeZone($clock['timezone']);
            $utc=new DateTimeZone('UTC');
            $today=(new DateTimeImmutable($clock['utc_now'],$utc))->setTimezone($zone)->setTime(0,0);
            $start=new DateTimeImmutable($period,$zone);
            $end=min($start->modify('+1 month'),$today->modify('+1 day'));
            $until=$end->format('Y-m-d');
            $departments=array_column($this->db->rows('SELECT id,name FROM departments WHERE group_id=? AND company_id=? AND effective_from<? ORDER BY id',
                [...$scope,$until]),'name','id');
            $rows=[];
            foreach ($departments as $id=>$name) $rows[$id]=['department_id'=>$id,'department'=>$name,'internal_fills'=>0,'external_fills'=>0,
                'assignments_ended'=>0,'vacant_days'=>0,'internal_fill_rate'=>null];
            $positions=$this->db->rows("WITH changes AS (
                SELECT a.group_id,a.company_id,a.department_id,a.position_id,a.position_revision_id,
                    IF(i.employment_id IS NULL,'internal','external') kind
                FROM assignments a LEFT JOIN employment_intakes i ON a.version=1 AND i.group_id=a.group_id
                    AND i.company_id=a.company_id AND i.employment_id=a.employment_id
                WHERE a.group_id=? AND a.company_id=? AND a.effective_from>=? AND a.effective_from<?
                UNION ALL
                SELECT a.group_id,a.company_id,a.department_id,a.position_id,a.position_revision_id,
                    CASE WHEN n.id IS NOT NULL OR EXISTS (
                             SELECT 1 FROM internal_moves m WHERE m.group_id=a.group_id AND m.source_company_id=a.company_id
                                 AND m.source_assignment_id=a.id AND m.state='effective' AND m.effective_date=a.effective_until
                         ) THEN 'transfer'
                         WHEN e.ends_before=a.effective_until THEN 'separation' ELSE 'other' END kind
                FROM assignments a JOIN employments e ON e.group_id=a.group_id AND e.company_id=a.company_id AND e.id=a.employment_id
                LEFT JOIN assignments n ON n.group_id=a.group_id AND n.company_id=a.company_id AND n.employment_id=a.employment_id
                    AND n.effective_from=a.effective_until AND n.version=a.version+1
                WHERE a.group_id=? AND a.company_id=? AND a.effective_until>=? AND a.effective_until<?
            )
            SELECT c.department_id,c.position_id,c.position_revision_id,r.title,
                SUM(c.kind='external') external_fills,SUM(c.kind='internal') internal_fills,SUM(c.kind='transfer') transfer_out,
                SUM(c.kind='separation') separations,SUM(c.kind='other') other_ended
            FROM changes c JOIN position_revisions r ON r.group_id=c.group_id AND r.company_id=c.company_id AND r.id=c.position_revision_id
            GROUP BY c.department_id,c.position_id,c.position_revision_id,r.title
            ORDER BY c.department_id,c.position_id,c.position_revision_id",[...$scope,$period,$until,...$scope,$period,$until]);
            foreach ($positions as &$r) {
                foreach (['external_fills','internal_fills','transfer_out','separations','other_ended'] as $key) $r[$key]=(int)$r[$key];
                $row=&$rows[$r['department_id']];
                $row['internal_fills']+=$r['internal_fills'];
                $row['external_fills']+=$r['external_fills'];
                $row['assignments_ended']+=$r['transfer_out']+$r['separations']+$r['other_ended'];
                unset($row);
            }
            unset($r);
            foreach ($rows as &$row) {
                $total=$row['internal_fills']+$row['external_fills'];
                if ($total>0) $row['internal_fill_rate']=round($row['internal_fills']/$total,4);
            }
            unset($row);
            $vacancies=[];
            $openings=$this->db->rows("SELECT o.id,o.title,o.department_id,o.created_at,m.effective_date
                FROM internal_openings o LEFT JOIN internal_moves m ON m.opening_id=o.id AND m.state='effective'
                WHERE o.group_id=? AND o.company_id=? AND o.created_at<? AND (m.effective_date IS NULL OR m.effective_date>?)
                ORDER BY o.department_id,o.id",[...$scope,$end->setTimezone($utc)->format('Y-m-d H:i:s'),$period]);
            foreach ($openings as $o) {
                $opened=(new DateTimeImmutable($o['created_at'],$utc))->setTimezone($zone)->setTime(0,0);
                $first=max($opened,$start);
                $last=$o['effective_date']===null?$end:min($end,new DateTimeImmutable($o['effective_date'],$zone));
                if ($first>=$last) continue;
                $days=$first->diff($last)->days;
                $rows[$o['department_id']]['vacant_days']+=$days;
                $vacancies[]=['opening_id'=>$o['id'],'department_id'=>$o['department_id'],'title'=>$o['title'],'from'=>$first->format('Y-m-d'),
                    'ends_before'=>$last->format('Y-m-d'),'vacant_days'=>$days];
            }
            return ['period'=>$period,'as_of'=>$today->format('Y-m-d'),'departments'=>array_values($rows),'positions'=>$positions,'vacancies'=>$vacancies];
        },repeatableRead:true);
    }
}
