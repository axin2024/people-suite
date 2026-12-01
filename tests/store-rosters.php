<?php

declare(strict_types=1);

use PeopleSuite\Accounts;
use PeopleSuite\BusinessError;
use PeopleSuite\Database;
use PeopleSuite\Operations;
use PeopleSuite\Organization;
use PeopleSuite\Schema;
use PeopleSuite\StoreRosters;

require dirname(__DIR__).'/src/bootstrap.php';
$db=Database::connect();
if (!str_starts_with($db->row('SELECT DATABASE() AS db')['db'],'hcm_test_')) {throw new RuntimeException('A disposable hcm_test_ database is required.');}
(new Schema($db))->migrate();
$db->run("SET timestamp=UNIX_TIMESTAMP('2027-03-01 00:00:00')");
$group='shop-'.bin2hex(random_bytes(5));
$password=bin2hex(random_bytes(24));
$accounts=new Accounts($db);
$accounts->createGroup($group,'排班测试','hr@example.test','人事',$password);
$hr=$accounts->authenticate($group,'hr@example.test',$password);
$ops=new Operations($db);
$org=new Organization($db,$ops);
$company=$org->createCompany($hr,'RETAIL','门店运营','Asia/Shanghai','CNY')['company_id'];
$org->grantRole($hr,$company,$hr->accountId,'hr');
$makeUser=function($role,$label)use($accounts,$group,$org,$hr,$company,$password) {
    $email=$label.'@example.test';
    $id=$accounts->createAccount($hr->groupId,$email,$label,$password);
    $org->grantRole($hr,$company,$id,$role);
    return $accounts->authenticate($group,$email,$password);
};
$rosters=new StoreRosters($db,$ops);
$fixtures=[];
foreach (['east'=>'东店','west'=>'西店'] as $code=>$name) {
    $store=$org->createDepartment($hr,$company,$code,['code'=>$code,'name'=>$name,'effective_from'=>'2026-01-01'])['department_id'];
    $position=$org->createPosition($hr,$company,$code.'-cashier',['department_id'=>$store,'code'=>$code.'-cashier','title'=>'收银员','effective_from'=>'2026-01-01'])['position_id'];
    $manager=$makeUser('manager',$code);
    $rosters->grant($hr,$company,$code.'-manage',['store_id'=>$store,'account_id'=>$manager->accountId,'allowed'=>1]);
    $fixtures[$code]=compact('store','position','manager');
}
$assertions=0;
$same=function($expected,$actual,$name)use(&$assertions) {
    if ($expected!==$actual) {throw new RuntimeException($name.' '.json_encode([$expected,$actual],JSON_THROW_ON_ERROR));}
    ++$assertions;
};
$deny=function($reason,callable $fn)use($same) {
    try {$fn();} catch (BusinessError $e) {$same($reason,$e->reason,'Expected rejection');return;}
    throw new RuntimeException('Expected '.$reason);
};
['store'=>$east,'position'=>$cashier,'manager'=>$manager]=$fixtures['east'];
$week=$rosters->open($manager,$company,'open',['store_id'=>$east,'week_start'=>'2027-03-01','rest_minutes'=>600]);
$demand=['position_id'=>$cashier,'starts_at'=>'2027-03-01T09:00:00+08:00','ends_at'=>'2027-03-01T13:00:00+08:00','required_count'=>1,'version'=>1];
$rosters->demand($manager,$company,$week['id'],'baseline',$demand);
$override=array_replace($demand,['starts_at'=>'2027-03-01T10:00:00+08:00','ends_at'=>'2027-03-01T12:00:00+08:00','required_count'=>2,'version'=>2]);
$update=$rosters->demand($manager,$company,$week['id'],'holiday',$override);
$same(4,$update['intervals'],'10 to 12 spans four intervals');
$same([1,1,2,2,2,2,1,1],array_column($rosters->board($manager,$company,$week['id'])['intervals'],'gap'),'Only the four half hours have the extra vacancy');
$replayed=$rosters->demand($manager,$company,$week['id'],'holiday',$override);
ksort($replayed);
ksort($update);
$same($update,$replayed,'Retried overlay is idempotent');
$deny('refresh_roster_draft',fn()=>$rosters->demand($manager,$company,$week['id'],'stale',$override));
$deny('store_not_found',fn()=>$rosters->board($fixtures['west']['manager'],$company,$week['id']));
$copy=$rosters->open($manager,$company,'copy',['store_id'=>$east,'week_start'=>'2027-03-08','copy_roster_id'=>$week['id']]);
$copied=$rosters->board($manager,$company,$copy['id'])['intervals'];
$same([1,1,2,2,2,2,1,1],array_column($copied,'gap'),'Weekly copy retains local intervals');
$same(strtotime('2027-03-08T09:00:00+08:00'),$copied[0]['starts_at'],'Copied window starts on the requested week');
$org->budget($hr,$company,$cashier,'headcount',['starts_on'=>'2027-01-01','ends_before'=>'2028-01-01','capacity'=>6]);
$hire=function($label,$position) use ($db,$ops,$hr,$company,$org,$makeUser) {
    $recruit=new PeopleSuite\Recruitment($db,$ops,$org);
    $hires=new PeopleSuite\Employment($db,$ops,$org);
    $day='2027-02-01';
    $req=$recruit->request($hr,$company,$position,$label.'-req',['proposed_start'=>$day,'justification'=>'新增轮班岗位'])['requisition_id'];
    $recruit->open($hr,$company,$position,$req,$label.'-open',1);
    $app=$recruit->apply($hr,$company,$position,$req,$label.'-apply',['identity_ref'=>$label,'display_name'=>$label])['application_id'];
    $recruit->interview($hr,$company,$position,$app,$label.'-interview',['version'=>1,'rating'=>5,'notes'=>'岗位技能已核实']);
    $offer=$recruit->draft($hr,$company,$position,$app,$label.'-offer',['version'=>2,'effective_on'=>$day,'monthly_minor'=>640000])['offer_id'];
    foreach (['sign'=>1,'accept'=>2] as $decision=>$version) {
        $recruit->decide($hr,$company,$position,$offer,$decision,$label.'-'.$decision,['version'=>$version,'decision_ref'=>$label.'-'.$decision]);
    }
    $emp=$hires->onboard($hr,$company,$position,$offer,$label.'-onboard',['version'=>3,'employee_code'=>$label,'contract_ref'=>$label.'-contract'])['employment_id'];
    $worker=$makeUser('employee',$label);
    (new PeopleSuite\WorkforceAccess($db,$ops))->linkAccount($hr,$company,$emp,$label.'-account',$worker->accountId);
    return [$worker,$emp];
};
[$worker,$employee]=$hire('cashier-one',$cashier);
$staff=new PeopleSuite\StoreStaff($db,$ops);
$schedule=new PeopleSuite\StoreScheduling($db,$ops);
$attendance=new PeopleSuite\Attendance($db,$ops,new PeopleSuite\WorkforceAccess($db,$ops));
$availability=['employment_id'=>$employee,'starts_at'=>'2027-03-07T09:00:00+08:00','ends_at'=>'2027-03-12T22:00:00+08:00'];
$staff->available($worker,$company,'available',$availability);
$attendance->schedule($hr,$company,$employee,'previous-night',['workday'=>'2027-03-07','starts_at'=>'2027-03-07T18:00:00+08:00','ends_at'=>'2027-03-08T02:00:00+08:00']);
$proposed=['position_id'=>$cashier,'starts_at'=>'2027-03-08T10:00:00+08:00','ends_at'=>'2027-03-08T18:00:00+08:00','version'=>1,'employment_id'=>$employee];
$deny('insufficient_rest_or_shift_overlap',fn()=>$schedule->save($manager,$company,$copy['id'],'too-soon',$proposed));
$generated=$schedule->generate($manager,$company,$copy['id'],'generate',1);
$same(0,$generated['assigned'],'Insufficient rest leaves generated slots vacant.');
$same('insufficient_rest_or_shift_overlap',$generated['vacancies'][0]['conflicts'][0]['reason'],'Draft identifies the rejected assignment.');
$revised=$schedule->save($manager,$company,$copy['id'],'correct',array_replace($proposed,['version'=>2,'slot_id'=>$generated['vacancies'][0]['slot_id'],'starts_at'=>'2027-03-08T12:00:00+08:00']));
$same([],$schedule->mine($worker,$company,'2027-03-08'),'Draft does not appear on employee schedule');
$release=$schedule->publish($manager,$company,$copy['id'],'publish',$revised['version']);
$mine=$schedule->mine($worker,$company,'2027-03-08');
$same(1,count($mine),'Published assignment appears on employee schedule');
$same($release['version'],$mine[0]['version'],'Employee sees published revision');
$native=$db->row('SELECT employment_id,workday,state FROM shifts WHERE id=?',[$mine[0]['shift_id']]);
$same([$employee,'2027-03-08','scheduled'],array_values($native),'Roster materialized the original attendance shift');
$west=$fixtures['west'];
$offer=$staff->offer($manager,$company,'lend',['employment_id'=>$employee,'home_store'=>$east,'receiving_store'=>$west['store'],'position_id'=>$west['position'],'starts_on'=>'2027-03-09','ends_on'=>'2027-03-10','home_share_bps'=>6000]);
$westWeek=$rosters->open($west['manager'],$company,'west-open',['store_id'=>$west['store'],'week_start'=>'2027-03-08']);
$visiting=['version'=>1,'position_id'=>$west['position'],'employment_id'=>$employee,'starts_at'=>'2027-03-09T22:00:00+08:00','ends_at'=>'2027-03-10T06:00:00+08:00','break_minutes'=>30];
$deny('worker_not_qualified_for_store',fn()=>$schedule->save($west['manager'],$company,$westWeek['id'],'before-approve',$visiting));
$staff->decide($west['manager'],$company,$offer['loan_id'],'approve','approve-loan');
$deny('worker_not_qualified_for_store',fn()=>$schedule->save($west['manager'],$company,$westWeek['id'],'after-expiry',array_replace($visiting,['starts_at'=>'2027-03-11T09:00:00+08:00','ends_at'=>'2027-03-11T17:00:00+08:00'])));
$away=$schedule->save($west['manager'],$company,$westWeek['id'],'assign-loan',$visiting);
$extraSlot=$schedule->save($west['manager'],$company,$westWeek['id'],'later-vacancy',[
    'position_id'=>$west['position'],'starts_at'=>'2027-03-10T18:00:00+08:00','ends_at'=>'2027-03-10T22:00:00+08:00','version'=>$away['version'],
]);
$schedule->publish($west['manager'],$company,$westWeek['id'],'publish-west',$extraSlot['version']);
$same($employee,$schedule->mine($worker,$company,'2027-03-08')[1]['employment_id'],'Loan keeps the original employment');
$leave=new PeopleSuite\Leave($db,$ops,new PeopleSuite\WorkforceAccess($db,$ops));
$leave->grant($hr,$company,$employee,'credit-leave',['kind'=>'annual','year'=>2027,'minutes'=>480,'decision_ref'=>'quota']);
$absence=$leave->request($worker,$company,$employee,'leave-march',['kind'=>'annual','workday'=>'2027-03-09','minutes'=>450,'reference'=>'time-off','reason'=>'请假']);
$exchanges=new PeopleSuite\StoreExchanges($db,$ops);
$oldShift=$schedule->mine($worker,$company,'2027-03-08')[1]['shift_id'];
$opening=$exchanges->release($worker,$company,$away['slot_id'],'release',['shift_id'=>$oldShift,'employment_id'=>$employee,'leave_id'=>$absence['leave_id'],'reason'=>'请同事替班']);
$same('cancelled',$db->row('SELECT state FROM shifts WHERE id=?',[$oldShift])['state'],'Released native shift is cancelled');
$candidates=[];$loans=[];
foreach (['second','third'] as $label) {
    [$candidate,$emp]=$hire('cashier-'.$label,$cashier);
    $candidates[]=[$candidate,$emp];
    $staff->available($candidate,$company,'can-work',array_replace($availability,['employment_id'=>$emp]));
    $loan=$staff->offer($manager,$company,'lend-'.$label,['employment_id'=>$emp,'home_store'=>$east,'receiving_store'=>$west['store'],'position_id'=>$west['position'],'starts_on'=>'2027-03-09','ends_on'=>'2027-03-10','home_share_bps'=>6000]);
    $staff->decide($west['manager'],$company,$loan['loan_id'],'approve','approve-'.$label);
    $loans[$emp]=$loan['loan_id'];
    $same(true,in_array($away['slot_id'],array_column($exchanges->vacancies($candidate,$company,$emp,'2027-03-08'),'id'),true),'Qualified visiting worker sees the opening');
}
require __DIR__.'/store-claim-race.php';
$claims=raceStoreClaims($hr->groupId,$company,$away['slot_id'],$candidates);
$successes=array_values(array_filter($claims,static fn($r)=>isset($r['shift_id'])));
$same(1,count($successes),'Concurrent claims produce one new attendance shift');
$same(['vacancy_already_claimed'],array_column($claims,'error'),'The other claimant receives occupied status');
$winner=$successes[0];
$same($opening['exchange_id'],$winner['exchange_id'],'Original leave and replacement share the exchange id');
$same(1,(int)$db->row('SELECT COUNT(*) AS n FROM store_exchanges WHERE old_shift_id=? AND new_shift_id=?',[$oldShift,$winner['shift_id']])['n'],'Native old/new shifts linked exactly once');
$shift=$winner['shift_id'];
$emp=$winner['employment_id'];
$replacement=array_column($candidates,0,1)[$emp];
$maker=$makeUser('payroll_maker','pay-maker');
$reviewer=$makeUser('payroll_reviewer','pay-review');
$finance=$reviewer;
$hours=new PeopleSuite\StoreHours($db,$ops);
$costing=new PeopleSuite\StoreCosting($db);
$costing->rate($maker,$company,'set-rate',['position_id'=>$west['position'],'starts_on'=>'2027-03-01','hourly_minor'=>4000]);
$deny('independent_review_after_shift_required',fn()=>$hours->approve($west['manager'],$company,$shift,'too-early',['attendance_version'=>1,'reason'=>'确认']));
$db->run('SET timestamp='.(int)strtotime('2027-03-10T08:00:00+08:00'));
$imports=new PeopleSuite\AttendanceImports($db,$ops,$attendance);
$importPunch=function(string $key,string $ref,string $direction,string $when) use($imports,$shift,$company,$hr,$same) {
    $row=['row_ref'=>$ref,'shift_id'=>$shift,'source'=>'western-clock','event_ref'=>$ref,'direction'=>$direction,'punched_at'=>$when];
    $batch=$imports->submit($hr,$company,$key,['kind'=>'punches','rows'=>[$row]]);
    $imports->run($hr,$company,$batch['import_id'],[]);
    $same('succeeded',$imports->status($hr,$company,$batch['import_id'])['rows'][0]['state'],'Clock import succeeds');
};
$in='2027-03-09T22:00:00+08:00';
$out='2027-03-10T06:00:00+08:00';
$importPunch('first-clock-file','night-in','in',$in);
$importPunch('duplicate-clock-file','night-in','in',$in);
$facts=$hours->view($replacement,$company,$shift);
$same([1,['missing_out','cross_midnight']],[count($facts['punches']),$facts['flags']],'Repeated punch keeps one event and explains missing clock-out');
$deny('employee_correction_required',fn()=>$hours->approve($west['manager'],$company,$shift,'missing-out',['attendance_version'=>$facts['attendance_version'],'reason'=>'漏卡']));
$fix=['attendance_version'=>$facts['attendance_version'],'actual_in'=>$in,'actual_out'=>$out,'reason'=>'夜班漏下班卡'];
$correction=$hours->correct($replacement,$company,$shift,'correct-out',$fix);
$approval=['attendance_version'=>$facts['attendance_version'],'correction_id'=>$correction['correction_id'],'reason'=>'与门店交接记录一致'];
$deny('store_not_found',fn()=>$hours->approve($manager,$company,$shift,'wrong-store',$approval));
$approved=$hours->approve($west['manager'],$company,$shift,'approve-hours',$approval);
$same(450,$approved['worked_minutes'],'22 to 06 with a 30-minute break is 450 approved minutes');
$same(450,$attendance->detail($hr,$company,$shift)['attendance']['worked_minutes'],'Native shift contains approved minutes');
$deny('use_store_roster_review',fn()=>$attendance->reconcile($hr,$company,$shift,'bypass-hours',['version'=>3,'state'=>'worked','worked_minutes'=>900,'decision_ref'=>'direct-override','explanation'=>'绕过已核工时']));
$same([$approved['review_id']],array_column($costing->month($finance,$company,'2027-03-01')['pending'],'review_id'),'Finance can discover pending settlement');
$deny('company_not_found',fn()=>$costing->month($west['manager'],$company,'2027-03-01'));
$restartPost=function(string $key)use($hr,$company,$maker,$approved) {
    $proc=proc_open([PHP_BINARY,__DIR__.'/store-post-restart.php',$hr->groupId,$company,$maker->accountId,$approved['review_id'],$key],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);
    if (proc_close($proc)!==0) {throw new RuntimeException($err);}
    return json_decode($out,true,flags:JSON_THROW_ON_ERROR);
};
$posted=$restartPost('first-run');
$again=$restartPost('second-run');
$same($posted['entry_id'],$again['entry_id'],'Independent settlement processes recover the same entry');
$same([18000,12000],[$posted['home_minor'],$posted['receiving_minor']],'300 CNY splits between home and receiving stores');
$same(1,count($costing->month($finance,$company,'2027-03-01')['entries']),'Exactly one cost entry in source month');
$same(true,in_array($extraSlot['slot_id'],array_column($exchanges->vacancies($replacement,$company,$emp,'2027-03-08'),'id'),true),'Loan initially allows another claim');
$staff->decide($manager,$company,$loans[$emp],'revoke','revoke-winner');
$deny('worker_not_qualified_for_store',fn()=>$exchanges->claim($replacement,$company,$extraSlot['slot_id'],'revoked-claim',$emp));
$same($emp,$costing->month($finance,$company,'2027-03-01')['entries'][0]['employment_id'],'Loan revocation preserves historical cost ownership');
$workforce=new PeopleSuite\WorkforceAccess($db,$ops);
$certs=new PeopleSuite\AttendanceCertifications($db,$ops,$workforce,$attendance);
$payroll=new PeopleSuite\Payroll($db,$ops,$attendance,$certs,new PeopleSuite\PayrollCalculator(),new PeopleSuite\PayrollAdjustments($db,$ops));
foreach ($db->rows("SELECT id FROM shifts WHERE group_id=? AND company_id=? AND employment_id=? AND state='scheduled'",[$hr->groupId,$company,$employee]) as $original) {
    $record=$attendance->detail($hr,$company,$original['id']);
    $attendance->reconcile($hr,$company,$original['id'],'excuse-'.$original['id'],['version'=>$record['attendance']['version'],'state'=>'excused','decision_ref'=>'excused-'.$original['id'],'explanation'=>'已核准免出勤']);
}
foreach ([$employee=>2,$candidates[0][1]=>($emp===$candidates[0][1]?1:0),$candidates[1][1]=>($emp===$candidates[1][1]?1:0)] as $person=>$count) {
    $cert=$certs->certify($hr,$company,$person,'march-'.$person,['starts_on'=>'2027-03-01','ends_before'=>'2027-04-01','expected_shifts'=>$count,'decision_ref'=>'march-'.$person,'notes'=>'月度核准']);
    if ($person===$emp) {$same(450,$cert['worked_minutes'],'Payroll attendance certification contains one shift');}
}
$rule=$payroll->createRule($maker,$company,'rule',['rule_ref'=>'march','title'=>'月薪制','proration_basis'=>'actual_days']);
$run=$payroll->createRun($maker,$company,'march-run',['period_start'=>'2027-03-01'])['run_id'];
$trial=$payroll->trial($maker,$company,$run,'trial',['version'=>1,'rule_id'=>$rule['rule_id'],'attendance_watermark'=>$attendance->watermark($hr,$company)]);
$detail=$payroll->detail($reviewer,$company,$run,0);
$same([$posted['entry_id']],array_column($detail['store_costs'],'id'),'Payroll trial froze one traceable cost source');
$deny('company_not_found',fn()=>$payroll->payslip($west['manager'],$company,$detail['payslips'][0]['id']));
$decision=['version'=>$trial['version'],'decision_ref'=>'march-close','notes'=>'核对门店分摊'];
$submitted=$payroll->review($maker,$company,$run,'submit','submit',$decision);
$payroll->review($reviewer,$company,$run,'close','close',array_replace($decision,['version'=>$submitted['version'],'decision_ref'=>'reviewed-close']));
$sealed=$payroll->verifyClosure($reviewer,$company,$run);
$same(true,$sealed['valid'],'Closed payroll digest verified');
$importPunch('late-complete-file','night-out','out',$out);
$importPunch('late-complete-replay','night-out','out',$out);
$facts=$hours->view($replacement,$company,$shift);
$same([2,450],[count($facts['punches']),$facts['clock_minutes']],'Late complete punch pair independently yields 7.5 hours');
$short=$hours->correct($replacement,$company,$shift,'shorten',array_replace($fix,['attendance_version'=>$facts['attendance_version'],'actual_out'=>'2027-03-10T05:30:00+08:00','reason'=>'提前半小时交班']));
$approved2=$hours->approve($west['manager'],$company,$shift,'approve-short',array_replace($approval,['attendance_version'=>$facts['attendance_version'],'correction_id'=>$short['correction_id']]));
$adjustment=$costing->post($maker,$company,$approved2['review_id'],'adjust-april');
$same(['2027-04-01',-1200,-800],[$adjustment['posting_period'],$adjustment['home_minor'],$adjustment['receiving_minor']],'Closed source period moves the cost difference to April');
$row=$costing->month($finance,$company,'2027-04-01')['entries'][0];
$same(['2027-03-01',$posted['entry_id'],420],[$row['source_period'],$row['original_entry_id'],$row['worked_minutes']],'April adjustment preserves source and employment hours');
$same($sealed,$payroll->verifyClosure($reviewer,$company,$run),'Later correction leaves March closure verifiable');
$importPunch('extra-in-file','extra-in','in','2027-03-10T06:10:00+08:00');
$importPunch('extra-out-file','extra-out','out','2027-03-10T06:45:00+08:00');
$overtime=$hours->view($replacement,$company,$shift);
$same([495,true,true],[$overtime['clock_minutes'],in_array('over_plan',$overtime['flags'],true),in_array('outside_schedule',$overtime['flags'],true)],'Late punches distinguish over-plan time and clock anomaly');
$directory=new PeopleSuite\StoreDirectory($db);
$managerView=$directory->week($west['manager'],$company,'2027-03-08');
$same([$west['store']],array_column(array_filter($managerView['stores'],static fn($s)=>$s['managed']),'id'),'West manager only manages west');
$same([],array_column($managerView['employees'],'id'),'Home store employee directory is private');
$same([$emp],array_column($directory->week($replacement,$company,'2027-03-08')['own'],'id'),'Worker sees own employment only');
if ($fixture=getenv('HCM_STORE_BROWSER_FIXTURE')) {
    $org->budget($hr,$company,$west['position'],'west-headcount',['starts_on'=>'2027-01-01','ends_before'=>'2028-01-01','capacity'=>2]);
    [$native,$nativeId]=$hire('west-local',$west['position']);
    $leave->grant($hr,$company,$nativeId,'leave-credit',['kind'=>'annual','year'=>2027,'minutes'=>480,'decision_ref'=>'west-credit']);
    $staff->available($native,$company,'april-work',['employment_id'=>$nativeId,'starts_at'=>'2027-04-05T09:00:00+08:00','ends_at'=>'2027-04-08T12:00:00+08:00']);
    $record=['group'=>$group,'password'=>$password,'west'=>$west['store'],'position'=>$west['position'],'company'=>$company,'east'=>$east,'native'=>$nativeId,'replacement'=>$employee];
    file_put_contents($fixture,json_encode($record,JSON_THROW_ON_ERROR));
}
echo "Store workforce, payroll closure and adjustment: $assertions assertions passed.\n";
