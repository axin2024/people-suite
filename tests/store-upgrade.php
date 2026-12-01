<?php

declare(strict_types=1);

use PeopleSuite\Accounts;
use PeopleSuite\Attendance;
use PeopleSuite\BusinessError;
use PeopleSuite\Database;
use PeopleSuite\Operations;
use PeopleSuite\Payroll;
use PeopleSuite\PayrollAdjustments;
use PeopleSuite\PayrollCalculator;
use PeopleSuite\AttendanceCertifications;
use PeopleSuite\WorkforceAccess;

// Run this probe with the application's working directory set to either the V4 archive or V5 checkout.
require getcwd().'/src/bootstrap.php';
$db=Database::connect();
if (!str_starts_with($db->row('SELECT DATABASE() db')['db'],'hcm_demo_store_')) {exit(2);}
$secret=trim((string)fgets(STDIN));
$accounts=new Accounts($db);
$hr=$accounts->authenticate('north-demo','hr@example.test',$secret);
$manager=$accounts->authenticate('north-demo','manager@example.test',$secret);
$company=$db->row('SELECT id FROM companies WHERE group_id=? AND code=?',[$hr->groupId,'DEMO'])['id'];
$emp=$db->row('SELECT MIN(id) id FROM employments WHERE group_id=? AND company_id=?',[$hr->groupId,$company])['id'];
$ops=new Operations($db);
$work=new WorkforceAccess($db,$ops);
$att=new Attendance($db,$ops,$work);
$mode=$argv[1]??'';
$day='2026-06-02';
if ($mode==='seed') {
    $result=$att->schedule($hr,$company,$emp,'legacy-open',['workday'=>$day,'starts_at'=>$day.'T09:00:00+08:00','ends_at'=>$day.'T17:00:00+08:00']);
} else {
    $id=$db->row('SELECT id FROM shifts WHERE group_id=? AND company_id=? AND employment_id=? AND workday=?',[$hr->groupId,$company,$emp,$day])['id'];
    if ($mode==='facts') {
        $payroll=new Payroll($db,$ops,$att,new AttendanceCertifications($db,$ops,$work,$att),new PayrollCalculator(),new PayrollAdjustments($db,$ops));
        $slip=$db->row('SELECT MIN(id) id FROM payslips WHERE group_id=? AND company_id=?',[$hr->groupId,$company])['id'];
        try {$payroll->payslip($manager,$company,$slip);throw new RuntimeException('Unexpected payroll access');}
        catch (BusinessError $e) {if ($e->reason!=='company_not_found') {throw $e;}}
        $result=['company'=>$company,'employment'=>$emp,'shift'=>$id,'state'=>$att->detail($hr,$company,$id)['attendance']['state'],'manager_denied'=>true,
            'roles'=>$db->rows('SELECT account_id,role FROM company_roles WHERE group_id=? AND company_id=? ORDER BY account_id,role',[$hr->groupId,$company])];
    } elseif ($mode==='resume') {
        foreach (['in'=>'09:00','out'=>'17:00'] as $direction=>$time) {
            $att->punch($hr,$company,$id,'legacy-'.$direction,['source'=>'store-upgrade','event_ref'=>'legacy-'.$direction,'direction'=>$direction,'punched_at'=>$day.'T'.$time.':00+08:00']);
        }
        $facts=$att->detail($hr,$company,$id);
        $att->reconcile($hr,$company,$id,'resume-approved',['version'=>$facts['attendance']['version'],'state'=>'worked','decision_ref'=>'legacy-done','explanation'=>'旧班次续办']);
        $facts=$att->detail($hr,$company,$id);
        $result=['shift'=>$id,'state'=>$facts['attendance']['state'],'minutes'=>$facts['attendance']['worked_minutes'],'punches'=>count($facts['punches'])];
        if ($result['minutes']!==480 || $result['state']!=='worked' || $result['punches']!==2) {throw new RuntimeException('Unexpected resumed attendance');}
    } else {exit(2);}
}
echo json_encode($result,JSON_THROW_ON_ERROR)."\n";
