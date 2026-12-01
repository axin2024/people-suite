<?php

declare(strict_types=1);

namespace PeopleSuite;

final class StoreDirectory
{
    public function __construct(private readonly Database $db) {}

    public function week(Access $actor,int $company,string $week):array
    {
        $actor->company($company,'hr','manager','employee','payroll_maker','payroll_reviewer');
        $date=Input::date($week,'week_start');
        $end=(new \DateTimeImmutable($date))->modify('+7 days')->format('Y-m-d');
        $roles=$actor->roles($company);
        $scope=[$actor->groupId,$company];
        $directory=['stores'=>[],'positions'=>[],'rosters'=>[],'loans'=>[],'employees'=>[],'own'=>[],'managers'=>[]];
        $people=' FROM employments e JOIN employees p ON p.group_id=e.group_id AND p.id=e.employee_id ';
        if (in_array('employee',$roles,true)) {
            $directory['own']=$this->db->rows('SELECT e.id,p.display_name,e.starts_on,e.ends_before'.$people.'
                WHERE e.group_id=? AND e.company_id=? AND p.account_id=? AND e.starts_on<? AND (e.ends_before IS NULL OR e.ends_before>?) ORDER BY e.id',
                [...$scope,$actor->accountId,$end,$date]);
        }
        $hr=in_array('hr',$roles,true);
        $manager=in_array('manager',$roles,true);
        if (!$hr && !$manager && !array_intersect(['payroll_maker','payroll_reviewer'],$roles)) {return $directory;}
        $directory['stores']=$this->db->rows('SELECT d.id,d.name,d.code,(? OR m.account_id IS NOT NULL) AS managed FROM departments d
            LEFT JOIN store_managers m ON m.group_id=d.group_id AND m.company_id=d.company_id AND m.store_id=d.id AND m.account_id=? AND ?
            WHERE d.group_id=? AND d.company_id=? ORDER BY d.code',[(int)$hr,$actor->accountId,(int)$manager,...$scope]);
        $directory['positions']=$this->db->rows('SELECT p.position_id AS id,p.department_id AS store_id,p.title,q.code,p.effective_from,p.effective_until
            FROM position_revisions p JOIN positions q ON q.group_id=p.group_id AND q.company_id=p.company_id AND q.id=p.position_id
            WHERE p.group_id=? AND p.company_id=? AND p.active=1 AND p.effective_from<? AND (p.effective_until IS NULL OR p.effective_until>?) ORDER BY q.code,p.effective_from',
            [...$scope,$end,$date]);
        if ($hr) {
            $directory['managers']=$this->db->rows("SELECT a.id,a.display_name FROM accounts a JOIN company_roles r ON r.group_id=a.group_id AND r.account_id=a.id
                WHERE r.group_id=? AND r.company_id=? AND r.role='manager' AND a.enabled=1 ORDER BY a.display_name,a.id",$scope);
        }
        $managed=array_column(array_filter($directory['stores'],static fn($s)=>(bool)$s['managed']),'id');
        if (!$managed) {return $directory;}
        $ids=implode(',',array_fill(0,count($managed),'?'));
        $directory['rosters']=$this->db->rows("SELECT id,store_id,week_start,state,version FROM store_rosters
            WHERE group_id=? AND company_id=? AND store_id IN ($ids) AND week_start BETWEEN DATE_SUB(?,INTERVAL 7 DAY) AND ? ORDER BY week_start DESC,store_id",
            [...$scope,...$managed,$date,$date]);
        $directory['loans']=$this->db->rows("SELECT l.id,l.employment_id,p.display_name,l.home_store,l.receiving_store,l.position_id,l.starts_on,l.ends_on,l.home_share_bps,l.state
            FROM store_loans l JOIN employments e ON e.group_id=l.group_id AND e.company_id=l.company_id AND e.id=l.employment_id
            JOIN employees p ON p.group_id=e.group_id AND p.id=e.employee_id
            WHERE l.group_id=? AND l.company_id=? AND (l.home_store IN ($ids) OR l.receiving_store IN ($ids)) AND l.starts_on<? AND l.ends_on>=? ORDER BY l.id",
            [...$scope,...$managed,...$managed,$end,$date]);
        $directory['employees']=$this->db->rows("SELECT DISTINCT e.id,p.display_name,a.department_id AS store_id,a.position_id".$people."
            JOIN assignments a ON a.group_id=e.group_id AND a.company_id=e.company_id AND a.employment_id=e.id
            WHERE e.group_id=? AND e.company_id=? AND a.department_id IN ($ids) AND a.effective_from<? AND (a.effective_until IS NULL OR a.effective_until>?)
            AND e.starts_on<? AND (e.ends_before IS NULL OR e.ends_before>?) ORDER BY p.display_name,e.id",[...$scope,...$managed,$end,$date,$end,$date]);
        return $directory;
    }
}
