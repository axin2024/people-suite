<?php

declare(strict_types=1);

use PeopleSuite\Access;
use PeopleSuite\Employment;
use PeopleSuite\Onboarding;
use PeopleSuite\WorkforceAccess;

$count = 0;
$check = function (bool $condition, string $message) use (&$count): void {
    verify($condition, $message);
    $count++;
};
$workforce = new WorkforceAccess($db, $operations);
$intakes = new Employment($db, $operations, $organization);
$clock = fn (string $instant) => new Onboarding($db, $operations, $organization, $recruitment, $intakes, $workforce, new DateTimeImmutable($instant));
$before = $clock('2025-12-01T15:59:59Z');
$due = $clock('2025-12-01T16:00:00Z');
$hiringDept = $organization->createDepartment($actor, $alpha, 'hiring-dept', ['code' => 'HIRE', 'name' => 'Engineering', 'effective_from' => '2025-01-01'])['department_id'];
$hiringPosition = $organization->createPosition($actor, $alpha, 'hiring-pos', ['code' => 'ENG-DEC', 'title' => 'December engineer',
    'department_id' => $hiringDept, 'effective_from' => '2025-01-01'])['position_id'];
$organization->grantRecruitingPosition($actor, $alpha, $hiringPosition, $recruiter->accountId);
$organization->budget($actor, $alpha, $hiringPosition, 'physical-december-opening', ['starts_on' => '2025-12-01', 'ends_before' => '2025-12-02', 'capacity' => 2]);
$laterBudget = $organization->budget($actor, $alpha, $hiringPosition, 'physical-december-rest', ['starts_on' => '2025-12-02', 'ends_before' => '2026-01-01', 'capacity' => 2]);
$budgets->assign($actor, $alpha, 'hiring-manager', ['department_id' => $hiringDept, 'manager_id' => $budgetManager->accountId, 'granted' => true]);
$budgets->limits($financeReviewer, $alpha, 'hiring-limit', ['department_id' => $hiringDept, 'start_month' => '2025-12-01', 'months' => 1,
    'capacity_bp' => 10000, 'cost_cap_minor' => 1000000, 'previous_revision' => 0]);
$request = $budgets->submit($budgetManager, $alpha, 'hiring-request', ['department_id' => $hiringDept, 'position_id' => $hiringPosition,
    'start_month' => '2025-12-01', 'months' => 1, 'fte_bp' => 10000, 'monthly_minor' => 900000, 'grade' => 'P4']);
$approval = (int) $request['request_id'];
$budgets->change($actor, $alpha, $approval, 'review', 'hiring-review', ['budget_rev' => 1, 'grade' => 'P4', 'reason' => 'Engineering allocation']);
$budgets->change($financeReviewer, $alpha, $approval, 'approve', 'hiring-approval', ['budget_rev' => 2, 'reason' => 'December approved']);
$publish = ['approval_revision' => 3, 'proposed_start' => '2025-12-01', 'justification' => 'December engineering hire'];
reject(fn () => $before->publishRequisition($actor, $alpha, $approval, 'outside-date', array_replace($publish, ['proposed_start' => '2026-01-01'])), 'outside_approved_hiring_period');
$check($db->row('SELECT COUNT(*) AS n FROM requisitions WHERE company_id=? AND position_id=?', [$alpha, $hiringPosition])['n'] === 0,
    'A failed publish rolls back the pending requisition.');
$opened = $before->publishRequisition($actor, $alpha, $approval, 'publish-hiring', $publish);
$reqId = $opened['requisition_id'];
$check($opened == $before->publishRequisition($actor, $alpha, $approval, 'publish-hiring', $publish), 'Publishing replays the same requisition.');
$details = $recruitment->requisitionApplications($recruiter, $alpha, $hiringPosition, $reqId, 0)['requisition'];
$ledger = fn () => $before->funding()->ledger($actor, $alpha, $approval);
$check($details['approval']['department_id'] === $hiringDept && $details['approval']['revision'] === 3
    && $details['approval']['starts_on'] === '2025-12-01' && $details['approval']['ends_before'] === '2026-01-01'
    && $ledger()['vacant'] === 1, 'Read back approved scope, revision, December and one approved vacancy.');

$newRole = function (string $email, string $name, string $role, int $company) use ($accounts, $organization, $actor, $db): Access {
    $id = $accounts->createAccount($actor->groupId, $email, $name, DEMO_PASSWORD);
    $organization->grantRole($actor, $company, $id, $role);
    return new Access($db, $actor->groupId, $id);
};
$owners = [];
$applications = [];
foreach (['one' => '林一', 'two' => '周二'] as $name => $display) {
    $email = "hire-{$name}@example.test";
    $owner = $newRole($email, $display, 'employee', $alpha);
    $app = $recruitment->apply($recruiter, $alpha, $hiringPosition, $reqId, 'apply-' . $name, ['identity_ref' => 'DEC-' . $name, 'display_name' => $display]);
    $applications[$name] = $app['application_id'];
    $review = $recruitment->interview($recruiter, $alpha, $hiringPosition, $app['application_id'], 'interview-' . $name,
        ['version' => 1, 'rating' => 5, 'notes' => 'Engineering interview']);
    $draft = $recruitment->draft($recruiter, $alpha, $hiringPosition, $app['application_id'], 'draft-' . $name,
        ['version' => $review['version'], 'effective_on' => '2025-12-01', 'monthly_minor' => 900000]);
    $id = $draft['offer_id'];
    $recruitment->decide($actor, $alpha, $hiringPosition, $id, 'sign', 'sign-hire-' . $name, ['version' => 1, 'decision_ref' => 'DEC-SIGN-' . $name]);
    $owners[$id] = ['account' => $owner, 'email' => $email, 'name' => $name, 'application' => $app['application_id']];
}
$results = raceRequests('accept', $group, $alpha, $hiringPosition, array_keys($owners));
$first = null;
$secondOffer = null;
foreach ($results as $offer => $result) {
    if (($result['state'] ?? null) === 'accepted') $first = $offer;
    elseif (($result['error'] ?? null) === 'approved_hiring_capacity_exhausted') $secondOffer = $offer;
}
$check($first !== null && $secondOffer !== null && $ledger()['held'] === 1 && $ledger()['filled'] === 0, 'The approved seat serializes independently of the native capacity of two.');
$loser = $recruitment->dossier($recruiter, $alpha, $hiringPosition, $owners[$secondOffer]['application']);
$check($loser['offers'][0]['state'] === 'signed' && $loser['offers'][0]['version'] === 2 && count($loser['decisions']) === 1,
    'Losing candidate remains signed with no false acceptance decision.');
$template = $before->template($actor, $alpha, 'dec-template', ['position_id' => $hiringPosition, 'site' => 'SHA-DEV', 'previous_revision' => 0,
    'steps' => [
        ['code' => 'WELCOME', 'title' => '领取工牌', 'owner_role' => 'employee', 'due_offset' => 0],
        ['code' => 'INDUCT', 'title' => '完成岗位介绍', 'owner_role' => 'manager', 'due_offset' => 0],
        ['code' => 'ACCESS', 'title' => '开放工程工作台', 'owner_role' => 'onboarding_support', 'due_offset' => 1],
    ],
]);
$personTerms = fn (int $offer, string $code) => ['position_id' => $hiringPosition, 'offer_id' => $offer, 'offer_version' => 3,
    'template_id' => $template['template_id'], 'employee_account' => $owners[$offer]['account']->accountId,
    'manager_account' => $budgetManager->accountId, 'employee_code' => $code, 'contract_ref' => 'DEC-CONTRACT-' . $offer];
$firstPlan = $before->create($actor, $alpha, 'first-dec-plan', $personTerms($first, 'DEC-FIRST'))['plan_id'];
reject(fn () => $before->create($actor, $alpha, 'second-duplicate-plan', $personTerms($first, 'DEC-DUP')), 'onboarding_plan_exists');
reject(fn () => $intakes->onboard($actor, $alpha, $hiringPosition, $first, 'legacy-bypass', [
    'version' => 3, 'employee_code' => 'DEC-FIRST', 'contract_ref' => 'BYPASS',
]), 'onboarding_plan_required');
$cancelTerms = ['revision' => 1, 'decision_ref' => 'DEC-WITHDRAWN'];
$cancelled = $before->change($actor, $alpha, $firstPlan, 'cancel', 'first-dec-cancel', $cancelTerms);
$check($cancelled == $before->change($actor, $alpha, $firstPlan, 'cancel', 'first-dec-cancel', $cancelTerms)
    && $cancelled == $before->change($actor, $alpha, $firstPlan, 'cancel', 'new-dec-cancel', $cancelTerms)
    && $ledger()['vacant'] === 1 && $ledger()['occupancy'][0]['status'] === 'released',
    'Repeated cancellation releases one slot and preserves the acceptance receipt.');
$accepted = $recruitment->decide($actor, $alpha, $hiringPosition, $secondOffer, 'accept', 'race-' . $secondOffer,
    ['version' => 2, 'decision_ref' => 'race-' . $secondOffer]);
$check($accepted['slot_id'] !== $results[$first]['slot_id'] && $ledger()['held'] === 1, 'Second offer can reuse the capacity with its own slot.');
reject(fn () => $before->create($actor, $alpha, 'identity-collision', $personTerms($secondOffer, 'RACE-EMP')), 'onboarding_identity_conflict');
$terms = $personTerms($secondOffer, 'DEC-EFFECTIVE');
$planId = $before->create($actor, $alpha, 'effective-plan', $terms)['plan_id'];
reject(fn () => $before->change($actor, $alpha, $planId, 'reschedule', 'outside-onboard', ['revision' => 1, 'starts_on' => '2026-01-01']), 'outside_approved_hiring_period');
$slot = fn () => $db->row('SELECT id,budget_id,starts_on,ends_before,released_at FROM headcount_slots WHERE id=?', [$accepted['slot_id']]);
$check($before->plan($actor, $alpha, $planId)['plan']['starts_on'] === '2025-12-01' && $slot()['starts_on'] === '2025-12-01' && $slot()['released_at'] === null,
    'Rejected reschedule leaves date, slot and reservation intact.');
$before->change($actor, $alpha, $planId, 'reschedule', 'valid-onboard-reschedule', ['revision' => 1, 'starts_on' => '2025-12-02']);
$before->change($actor, $alpha, $planId, 'documents', 'check-dec-docs', ['revision' => 2, 'document_ref' => 'DEC-DOC-CHECKED']);
$check($slot()['starts_on'] === '2025-12-02' && $slot()['budget_id'] === $laterBudget['budget_id']
    && $recruitment->dossier($recruiter, $alpha, $hiringPosition, $owners[$secondOffer]['application'])['offers'][0]['effective_on'] === '2025-12-01',
    'An approved reschedule updates the slot while preserving the signed offer date.');
reject(fn () => $before->activate($actor, $alpha, $planId), 'onboarding_not_due');
$check($before->due($actor, $alpha, 0)['results'] === [] && $ledger()['filled'] === 0, 'One second before Shanghai December 2 the slot is only reserved.');
$activation = $due->due($actor, $alpha, 0)['results'][0];
$check($activation['state'] === 'effective' && $activation['starts_on'] === '2025-12-02' && $activation['tasks'] === ['assigned' => 2, 'failed' => 1, 'completed' => 0],
    'At local midnight one assignment activates and separately retains the missing support owner.');
$replay = $due->due($actor, $alpha, 0)['results'][0];
$check($replay == $activation, 'Due work replay retains one employment, assignment and deterministic task rows.');
$current = $due->plan($actor, $alpha, $planId);
$check(count($current['tasks']) === 3 && $current['tasks'][2]['failure'] === 'owner_unavailable'
    && count(array_filter($current['history'], fn ($item) => $item['action'] === 'effective')) === 1, 'Failed dispatch is isolated and activation is written once.');
$employee = $owners[$secondOffer]['account'];
$employeeTasks = $due->tasks($employee, $alpha, 0);
$managerTasks = $due->tasks($budgetManager, $alpha, 0);
$check(array_column($employeeTasks, 'step_code') === ['WELCOME'] && array_column($managerTasks, 'step_code') === ['INDUCT']
    && array_diff(['employee_code', 'document_ref', 'monthly_minor', 'contract_ref'], array_keys($managerTasks[0])) === ['employee_code', 'document_ref', 'monthly_minor', 'contract_ref'],
    'Employee and manager receive distinct tasks with no employment identity, salary or document fields.');
reject(fn () => $due->finishTask($employee, $alpha, $managerTasks[0]['id'], 'wrong-owner', ['evidence_ref' => 'SYN-OK']), 'onboarding_task_not_found');
$supportUser = $newRole('hire-support@example.test', 'Engineering support', 'onboarding_support', $alpha);
$due->change($actor, $alpha, $planId, 'support', 'fix-support-assignment', ['revision' => $current['plan']['revision'], 'support_account' => $supportUser->accountId]);
$fixed = $due->due($actor, $alpha, 0)['results'][0];
$afterTasks = $due->plan($actor, $alpha, $planId)['tasks'];
$check($fixed['tasks'] === ['assigned' => 3, 'failed' => 0, 'completed' => 0] && array_column($current['tasks'], 'id') === array_column($afterTasks, 'id')
    && $current['tasks'][0] === $afterTasks[0] && $current['tasks'][1] === $afterTasks[1]
    && array_column($due->tasks($supportUser, $alpha, 0), 'step_code') === ['ACCESS'], 'Retry affects only the failed task and preserves all task keys.');
$completed = $due->finishTask($employee, $alpha, $employeeTasks[0]['id'], 'finish-badge', ['evidence_ref' => 'DEC-VERIFIED-BADGE']);
$check($completed['state'] === 'completed' && $due->finishTask($employee, $alpha, $employeeTasks[0]['id'], 'finish-badge', ['evidence_ref' => 'DEC-VERIFIED-BADGE']) == $completed,
    'Task completion returns the same evidence with a repeated key.');
$snapshot = $ledger();
$check($snapshot['held'] === 0 && $snapshot['filled'] === 1 && $snapshot['vacant'] === 0 &&
    $snapshot['occupancy'][1]['slot_id'] === $accepted['slot_id'] && $snapshot['occupancy'][1]['assignment_id'] === $activation['assignment_id']
    && $snapshot['occupancy'][1]['onboarding_id'] === $planId, 'Read actual assignment, decision and onboarding for the now filled seat.');
$otherHr = $newRole('hire-other-hr@example.test', 'Other legal entity HR', 'hr', $beta);
reject(fn () => $due->funding()->ledger($otherHr, $alpha, $approval), 'company_not_found');
reject(fn () => $due->funding()->ledger($otherHr, $beta, $approval), 'approved_hiring_budget_not_found');
reject(fn () => $recruitment->dossier($otherHr, $alpha, $hiringPosition, $owners[$secondOffer]['application']), 'company_not_found');
reject(fn () => $due->plan($otherHr, $beta, $planId), 'onboarding_plan_not_found');
reject(fn () => $due->plan($employee, $alpha, $planId), 'company_not_found');
$proof = ['assertions' => $count, 'group' => $group, 'company' => $alpha, 'approval_id' => $approval, 'plan_id' => $planId,
    'offer_id' => $secondOffer, 'slot_id' => $accepted['slot_id'], 'assignment_id' => $activation['assignment_id'],
    'employment_id' => $activation['employment_id'], 'employee' => $owners[$secondOffer]['email'], 'manager' => 'dept-manager@example.test',
    'approval_revision' => 3, 'start_date' => '2025-12-02', 'after' => ['vacant' => 0, 'held' => 0, 'filled' => 1]];
if ($evidence = getenv('HCM_ONBOARDING_EVIDENCE')) {
    file_put_contents($evidence, json_encode($proof, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL);
}
echo json_encode($proof, JSON_THROW_ON_ERROR) . PHP_EOL;
