<?php

declare(strict_types=1);

namespace PeopleSuite;

use DateTimeImmutable;
use PDOException;

final class Onboarding
{
    private readonly HiringFunding $funding;
    private readonly TalentSkills $clock;

    public function __construct(
        private readonly Database $db,
        private readonly Operations $operations,
        private readonly Organization $organization,
        private readonly Recruitment $recruitment,
        private readonly Employment $employment,
        private readonly WorkforceAccess $access,
        private readonly ?DateTimeImmutable $instant = null,
    ) {
        $this->funding = new HiringFunding($db, $organization);
        $this->clock = new TalentSkills($db, $operations);
    }

    public function funding(): HiringFunding
    {
        return $this->funding;
    }

    public function publishRequisition(Access $actor, int $company, int $approval, string $key, array $input): array
    {
        $actor->company($company, 'hr');
        $revision = Input::integer($input['approval_revision'] ?? null, 'approval_revision');
        $start = Input::date($input['proposed_start'] ?? null, 'proposed_start');
        $justification = Input::text($input['justification'] ?? null, 'justification', 600);
        return $this->operations->once($actor, $company, 'onboarding.publish_requisition', $key, compact('approval', 'revision', 'start', 'justification'),
            function () use ($actor, $company, $approval, $key, $revision, $start, $justification): array {
                $record = $this->funding->get($actor, $company, $approval, $revision);
                $position = (int) $record['position_id'];
                $nested = 'v4-req-' . substr(hash('sha256', $key), 0, 32);
                $request = $this->recruitment->request($actor, $company, $position, $nested,
                    ['proposed_start' => $start, 'justification' => $justification]);
                return $this->recruitment->open($actor, $company, $position, (int) $request['requisition_id'], $nested, 1, $approval, $revision);
            });
    }

    public function template(Access $actor, int $company, string $key, array $input): array
    {
        $actor->company($company, 'hr');
        $position = Input::integer($input['position_id'] ?? null, 'position_id');
        $site = strtoupper(Input::code($input['site'] ?? null, 'site'));
        $version = Input::integer($input['previous_revision'] ?? null, 'previous_revision', 0);
        $items = $input['steps'] ?? null;
        if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 30) {
            throw new BusinessError(422, 'invalid_field', ['field' => 'steps']);
        }
        $steps = [];
        foreach ($items as $item) {
            $code = strtoupper(Input::code($item['code'] ?? null, 'code'));
            $owner = $item['owner_role'] ?? null;
            if (isset($steps[$code]) || !in_array($owner, ['employee', 'manager', 'onboarding_support'], true)) {
                throw new BusinessError(422, 'invalid_field', ['field' => 'steps']);
            }
            $steps[$code] = ['code' => $code, 'owner_role' => $owner,
                'title' => Input::text($item['title'] ?? null, 'title', 160),
                'due_offset' => Input::integer($item['due_offset'] ?? 0, 'due_offset', 0, 90)];
        }
        return $this->operations->once($actor, $company, 'onboarding.template', $key, compact('position', 'site', 'version', 'steps'),
            function () use ($actor, $company, $position, $site, $version, $steps): array {
                $this->organization->lockPosition($actor, $company, $position);
                $scope = [$actor->groupId, $company, $position, $site];
                $prior = $this->db->row('SELECT MAX(revision) AS revision FROM onboarding_templates
                    WHERE group_id=? AND company_id=? AND position_id=? AND site=?', $scope);
                if ((int) $prior['revision'] !== $version) {
                    throw new BusinessError(409, 'onboarding_template_revision_changed');
                }
                $id = $this->db->insert('INSERT INTO onboarding_templates (group_id,company_id,position_id,site,revision,steps)
                    VALUES (?,?,?,?,?,?)', [...$scope, $version + 1, json_encode(array_values($steps), JSON_THROW_ON_ERROR)]);
                $facts = ['template_id' => $id, 'position_id' => $position, 'site' => $site, 'revision' => $version + 1];
                $this->operations->audit($actor, $company, 'onboarding_template', $id, 'published', $facts);
                return $facts;
            });
    }

    public function templates(Access $actor, int $company, int $after): array
    {
        $actor->company($company, 'hr');
        $rows = $this->db->rows('SELECT id,position_id,site,revision,steps FROM onboarding_templates
            WHERE group_id=? AND company_id=? AND id>? ORDER BY id LIMIT 100', [$actor->groupId, $company, $after]);
        foreach ($rows as &$row) {
            $row['steps'] = json_decode($row['steps'], true, flags: JSON_THROW_ON_ERROR);
        }
        return $rows;
    }

    public function offers(Access $actor, int $company, int $after): array
    {
        $actor->company($company, 'hr');
        return $this->db->rows("SELECT o.id,o.position_id,o.effective_on,o.version,c.display_name,f.request_id AS approval_id,
                   f.approval_revision,s.id AS slot_id
            FROM offers o JOIN applications a ON a.group_id=o.group_id AND a.company_id=o.company_id AND a.position_id=o.position_id AND a.id=o.application_id
            JOIN candidates c ON c.group_id=a.group_id AND c.id=a.candidate_id
            JOIN hiring_funding f ON f.group_id=a.group_id AND f.company_id=a.company_id AND f.position_id=a.position_id AND f.requisition_id=a.requisition_id
            JOIN headcount_slots s ON s.group_id=o.group_id AND s.company_id=o.company_id AND s.position_id=o.position_id AND s.offer_id=o.id
            LEFT JOIN onboarding_plans p ON p.group_id=o.group_id AND p.company_id=o.company_id AND p.position_id=o.position_id AND p.offer_id=o.id
            WHERE o.group_id=? AND o.company_id=? AND o.state='accepted' AND s.released_at IS NULL AND p.id IS NULL AND o.id>?
            ORDER BY o.id LIMIT 100", [$actor->groupId, $company, $after]);
    }

    public function create(Access $actor, int $company, string $key, array $input): array
    {
        $actor->company($company, 'hr');
        $position = Input::integer($input['position_id'] ?? null, 'position_id');
        $offer = Input::integer($input['offer_id'] ?? null, 'offer_id');
        $version = Input::integer($input['offer_version'] ?? null, 'offer_version');
        $template = Input::integer($input['template_id'] ?? null, 'template_id');
        $employee = Input::integer($input['employee_account'] ?? null, 'employee_account');
        $manager = Input::integer($input['manager_account'] ?? null, 'manager_account');
        $support = isset($input['support_account']) ? Input::integer($input['support_account'], 'support_account') : null;
        $code = Input::code($input['employee_code'] ?? null, 'employee_code');
        $contract = Input::code($input['contract_ref'] ?? null, 'contract_ref');
        $terms = compact('position', 'offer', 'version', 'template', 'employee', 'manager', 'support', 'code', 'contract');
        return $this->operations->once($actor, $company, 'onboarding.create', $key, $terms, function () use ($actor, $company, $terms): array {
            ['position' => $position, 'offer' => $offer, 'version' => $version, 'template' => $template,
                'employee' => $employee, 'manager' => $manager, 'support' => $support, 'code' => $code, 'contract' => $contract] = $terms;
            $offered = $this->lockOffer($actor, $company, $position, $offer);
            $this->requireAccepted($offered, $version);
            $approval = $this->approval($actor, $company, $offered, $offered['effective_on']);
            $scope = [$actor->groupId, $company, $position];
            if ($this->db->row('SELECT id FROM onboarding_plans WHERE group_id=? AND company_id=? AND position_id=? AND offer_id=?',
                [...$scope, $offer]) !== null) {
                throw new BusinessError(409, 'onboarding_plan_exists');
            }
            if ($this->db->row('SELECT id FROM onboarding_templates WHERE group_id=? AND company_id=? AND position_id=? AND id=?',
                [...$scope, $template]) === null) {
                throw new BusinessError(404, 'onboarding_template_not_found');
            }
            $this->checkIdentity($actor, $company, (int) $offered['candidate_id'], $code, $employee, $manager);
            if ($support !== null && !$this->hasRole($actor, $company, $support, 'onboarding_support')) {
                throw new BusinessError(404, 'onboarding_support_not_found');
            }
            $id = $this->db->insert('INSERT INTO onboarding_plans
                (group_id,company_id,position_id,offer_id,offer_version,template_id,starts_on,employee_code,contract_ref,employee_account,manager_account,support_account)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', [...$scope, $offer, $version, $template, $offered['effective_on'], $code, $contract, $employee, $manager, $support]);
            return $this->audit($actor, $company, $id, 'created', ['state' => 'awaiting_documents', 'revision' => 1,
                'offer_id' => $offer, 'offer_version' => $version, 'template_id' => $template,
                'approval_id' => (int) $approval['id'], 'approval_revision' => (int) $approval['revision']]);
        });
    }

    public function plans(Access $actor, int $company, int $after): array
    {
        $actor->company($company, 'hr');
        return $this->db->rows("SELECT p.id,p.position_id,p.offer_id,p.offer_version,p.starts_on,p.state,p.revision,p.employment_id,
                   t.site,t.revision AS template_revision,c.display_name,
                   (SELECT COUNT(*) FROM onboarding_tasks q WHERE q.plan_id=p.id AND q.state='failed') AS failed_tasks
            FROM onboarding_plans p JOIN onboarding_templates t ON t.id=p.template_id
            JOIN offers o ON o.id=p.offer_id JOIN applications a ON a.id=o.application_id JOIN candidates c ON c.id=a.candidate_id
            WHERE p.group_id=? AND p.company_id=? AND p.id>? ORDER BY p.id LIMIT 100", [$actor->groupId, $company, $after]);
    }

    public function plan(Access $actor, int $company, int $id): array
    {
        $actor->company($company, 'hr');
        $row = $this->findPlan($actor, $company, $id);
        $scope = [$actor->groupId, $company, $id];
        return ['plan' => $row, 'tasks' => $this->db->rows('SELECT id,step_code,owner_role,owner_id,title,due_on,state,evidence_ref,failure
                FROM onboarding_tasks WHERE group_id=? AND company_id=? AND plan_id=? ORDER BY id', $scope),
            'history' => $this->db->rows("SELECT action,facts,actor_id,occurred_at FROM audit_events
                WHERE group_id=? AND company_id=? AND object_id=? AND object_type='onboarding_plan' ORDER BY id", $scope)];
    }

    public function change(Access $actor, int $company, int $id, string $action, string $key, array $input): array
    {
        $actor->company($company, 'hr');
        $revision = Input::integer($input['revision'] ?? null, 'revision');
        $data = match ($action) {
            'documents' => ['document_ref' => Input::code($input['document_ref'] ?? null, 'document_ref')],
            'reschedule' => ['starts_on' => Input::date($input['starts_on'] ?? null, 'starts_on')],
            'cancel' => ['decision_ref' => Input::code($input['decision_ref'] ?? null, 'decision_ref')],
            'identity' => ['employee_code' => Input::code($input['employee_code'] ?? null, 'employee_code'),
                'employee_account' => Input::integer($input['employee_account'] ?? null, 'employee_account'),
                'manager_account' => Input::integer($input['manager_account'] ?? null, 'manager_account')],
            'support' => ['support_account' => Input::integer($input['support_account'] ?? null, 'support_account')],
            default => throw new BusinessError(404, 'route_not_found'),
        };
        return $this->operations->once($actor, $company, 'onboarding.' . $action, $key, compact('id', 'revision', 'data'),
            function () use ($actor, $company, $id, $action, $revision, $data): array {
                [$plan, $offer] = $this->lockPlan($actor, $company, $id);
                if ($action === 'cancel' && $plan['state'] === 'cancelled') {
                    return ['plan_id' => $id, 'state' => 'cancelled', 'revision' => (int) $plan['revision']];
                }
                $pending = in_array($plan['state'], ['awaiting_documents', 'ready'], true);
                if ((int) $plan['revision'] !== $revision || (!$pending && !($action === 'support' && $plan['state'] === 'effective'))) {
                    throw new BusinessError(409, 'onboarding_plan_state_changed');
                }
                if ($pending) {
                    $this->requireAccepted($offer, (int) $plan['offer_version']);
                }
                if ($action === 'cancel') {
                    $this->recruitment->decide($actor, $company, (int) $plan['position_id'], (int) $plan['offer_id'], 'revoke',
                        'plan-cancel-' . $id, ['version' => $plan['offer_version'], 'decision_ref' => $data['decision_ref']]);
                    return ['plan_id' => $id, 'state' => 'cancelled', 'revision' => $revision + 1];
                }
                $state = $plan['state'];
                $facts = [];
                if ($action === 'documents') {
                    $state = 'ready';
                    $this->db->run('UPDATE onboarding_plans SET document_ref=?,state=? WHERE id=?', [$data['document_ref'], $state, $id]);
                } elseif ($action === 'reschedule') {
                    $date = $data['starts_on'];
                    $this->approval($actor, $company, $offer, $date);
                    if ($date < $this->clock->today($actor, $company, $this->instant)) {
                        throw new BusinessError(409, 'onboarding_start_in_past');
                    }
                    $this->organization->rescheduleOfferSlot($actor, $company, (int) $plan['position_id'], (int) $plan['offer_id'], $date);
                    $this->db->run('UPDATE onboarding_plans SET starts_on=? WHERE id=?', [$date, $id]);
                    $facts = ['prior_starts_on' => $plan['starts_on'], 'starts_on' => $date];
                } elseif ($action === 'identity') {
                    $this->checkIdentity($actor, $company, (int) $offer['candidate_id'], $data['employee_code'], $data['employee_account'], $data['manager_account']);
                    $this->db->run('UPDATE onboarding_plans SET employee_code=?,employee_account=?,manager_account=? WHERE id=?',
                        [...array_values($data), $id]);
                } else {
                    if (!$this->hasRole($actor, $company, $data['support_account'], 'onboarding_support')) {
                        throw new BusinessError(404, 'onboarding_support_not_found');
                    }
                    $this->db->run('UPDATE onboarding_plans SET support_account=? WHERE id=?', [$data['support_account'], $id]);
                }
                $this->db->run('UPDATE onboarding_plans SET revision=revision+1 WHERE id=?', [$id]);
                return $this->audit($actor, $company, $id, $action, ['state' => $state, 'revision' => $revision + 1] + $facts);
            });
    }

    public function activate(Access $actor, int $company, int $id): array
    {
        $actor->company($company, 'hr');
        $result = $this->db->transaction(function () use ($actor, $company, $id): array {
            [$plan, $offer] = $this->lockPlan($actor, $company, $id);
            if ($plan['state'] === 'effective') {
                return $this->activationReceipt($actor, $company, $id);
            }
            if ($plan['state'] !== 'ready' || $plan['starts_on'] > $this->clock->today($actor, $company, $this->instant)) {
                throw new BusinessError(409, 'onboarding_not_due');
            }
            $this->requireAccepted($offer, (int) $plan['offer_version']);
            $approval = $this->approval($actor, $company, $offer, $plan['starts_on']);
            $this->checkIdentity($actor, $company, (int) $offer['candidate_id'], $plan['employee_code'], (int) $plan['employee_account'], (int) $plan['manager_account']);
            $key = 'hire-plan-' . $id;
            try {
                $receipt = $this->employment->onboard($actor, $company, (int) $plan['position_id'], (int) $plan['offer_id'], $key,
                    ['version' => $plan['offer_version'], 'employee_code' => $plan['employee_code'], 'contract_ref' => $plan['contract_ref']], $id);
                $this->access->linkAccount($actor, $company, (int) $receipt['employment_id'], $key, (int) $plan['employee_account']);
                $this->access->assignManager($actor, $company, (int) $receipt['employment_id'], $key,
                    ['account_id' => $plan['manager_account'], 'effective_from' => $plan['starts_on']]);
            } catch (PDOException $error) {
                if ((int) ($error->errorInfo[1] ?? 0) !== 1062) {
                    throw $error;
                }
                throw new BusinessError(409, 'onboarding_identity_or_contract_conflict');
            }
            $this->db->run("UPDATE onboarding_plans SET state='effective',revision=revision+1,employment_id=? WHERE id=?", [$receipt['employment_id'], $id]);
            return $this->audit($actor, $company, $id, 'effective', $receipt + ['state' => 'effective',
                'offer_id' => (int) $plan['offer_id'], 'offer_version' => (int) $plan['offer_version'],
                'approval_id' => (int) $approval['id'], 'approval_revision' => (int) $approval['revision']]);
        });
        return $result + ['tasks' => $this->dispatch($actor, $company, $id)];
    }

    public function due(Access $actor, int $company, int $after): array
    {
        $actor->company($company, 'hr');
        $day = $this->clock->today($actor, $company, $this->instant);
        $rows = $this->db->rows("SELECT p.id FROM onboarding_plans p JOIN onboarding_templates t ON t.id=p.template_id
            WHERE p.group_id=? AND p.company_id=? AND p.id>? AND ((p.state='ready' AND p.starts_on<=?) OR
              (p.state='effective' AND JSON_LENGTH(t.steps)>(SELECT COUNT(*) FROM onboarding_tasks q WHERE q.plan_id=p.id AND q.state<>'failed')))
            ORDER BY p.id LIMIT 100", [$actor->groupId, $company, $after, $day]);
        $results = [];
        $cursor = $after;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $cursor = $id;
            try {
                $results[] = $this->activate($actor, $company, $id);
            } catch (BusinessError $error) {
                $results[] = ['plan_id' => $id, 'error' => $error->reason];
            }
        }
        return ['business_date' => $day, 'results' => $results, 'next_after' => count($rows) === 100 ? $cursor : null];
    }

    private function dispatch(Access $actor, int $company, int $id): array
    {
        $plan = $this->findPlan($actor, $company, $id);
        $template = $this->db->row('SELECT steps FROM onboarding_templates WHERE id=?', [$plan['template_id']]);
        $steps = json_decode($template['steps'], true, flags: JSON_THROW_ON_ERROR);
        foreach ($steps as $step) {
            $this->db->transaction(function () use ($actor, $company, $id, $step): void {
                $current = $this->findPlan($actor, $company, $id, true);
                $scope = [$actor->groupId, $company, $id, $step['code']];
                $task = $this->db->row('SELECT state FROM onboarding_tasks WHERE group_id=? AND company_id=? AND plan_id=? AND step_code=?', $scope);
                if ($task !== null && $task['state'] !== 'failed') {
                    return;
                }
                $role = $step['owner_role'];
                $owner = match ($role) {
                    'employee' => $current['employee_account'],
                    'manager' => $current['manager_account'],
                    'onboarding_support' => $current['support_account'],
                };
                $valid = $owner !== null && $this->hasRole($actor, $company, (int) $owner, $role);
                if (!$valid && $task !== null) {
                    return;
                }
                $due = (new DateTimeImmutable($current['starts_on']))->modify('+' . $step['due_offset'] . ' days')->format('Y-m-d');
                $state = $valid ? 'assigned' : 'failed';
                $failure = $valid ? null : 'owner_unavailable';
                $this->db->run('INSERT INTO onboarding_tasks
                    (group_id,company_id,plan_id,step_code,owner_role,owner_id,title,due_on,state,failure)
                    VALUES (?,?,?,?,?,?,?,?,?,?) AS new_task ON DUPLICATE KEY UPDATE
                    owner_id=new_task.owner_id,state=new_task.state,failure=new_task.failure',
                    [...$scope, $role, $valid ? $owner : null, $step['title'], $due, $state, $failure]);
                $this->audit($actor, $company, $id, 'task_' . $state, ['step_code' => $step['code'], 'due_on' => $due]);
            });
        }
        $counts = array_count_values(array_column($this->db->rows(
            'SELECT state FROM onboarding_tasks WHERE group_id=? AND company_id=? AND plan_id=?',
            [$actor->groupId, $company, $id],
        ), 'state'));
        return array_replace(['assigned' => 0, 'failed' => 0, 'completed' => 0], $counts);
    }

    public function tasks(Access $actor, int $company, int $after): array
    {
        return $this->ownedTasks($actor, $company, $after);
    }

    public function finishTask(Access $actor, int $company, int $id, string $key, array $input): array
    {
        $evidence = Input::code($input['evidence_ref'] ?? null, 'evidence_ref');
        $actor->company($company, 'employee', 'manager', 'onboarding_support');
        return $this->operations->once($actor, $company, 'onboarding.complete_task', $key, compact('id', 'evidence'),
            function () use ($actor, $company, $id, $evidence): array {
                $task = $this->ownedTasks($actor, $company, $id, true)[0] ?? throw new BusinessError(404, 'onboarding_task_not_found');
                if ($task['state'] === 'completed') {
                    if ($task['evidence_ref'] !== $evidence) {
                        throw new BusinessError(409, 'onboarding_task_already_completed');
                    }
                    return $task;
                }
                $this->db->run("UPDATE onboarding_tasks SET state='completed',evidence_ref=? WHERE id=?", [$evidence, $id]);
                $this->audit($actor, $company, (int) $task['plan_id'], 'task_completed', ['step_code' => $task['step_code'], 'task_id' => $id]);
                $task['state'] = 'completed';
                $task['evidence_ref'] = $evidence;
                return $task;
            });
    }

    private function ownedTasks(Access $actor, int $company, int $cursor, bool $single = false): array
    {
        $actor->company($company, 'employee', 'manager', 'onboarding_support');
        $today = $this->clock->today($actor, $company, $this->instant);
        $comparison = $single ? 'q.id=? FOR UPDATE' : 'q.id>? ORDER BY q.id LIMIT 100';
        return $this->db->rows("SELECT q.id,q.plan_id,q.step_code,q.title,q.due_on,q.owner_role,q.state,q.evidence_ref,t.site
            FROM onboarding_tasks q JOIN company_roles r ON r.group_id=q.group_id AND r.company_id=q.company_id AND r.account_id=q.owner_id AND r.role=q.owner_role
            JOIN onboarding_plans p ON p.group_id=q.group_id AND p.company_id=q.company_id AND p.id=q.plan_id
            JOIN onboarding_templates t ON t.id=p.template_id
            JOIN employments w ON w.group_id=p.group_id AND w.company_id=p.company_id AND w.id=p.employment_id
            JOIN employees e ON e.group_id=w.group_id AND e.id=w.employee_id
            WHERE q.group_id=? AND q.company_id=? AND q.owner_id=? AND q.state IN ('assigned','completed')
                AND w.starts_on<=? AND (w.ends_before IS NULL OR w.ends_before>?)
                AND (q.owner_role='onboarding_support' OR (q.owner_role='employee' AND e.account_id=q.owner_id)
                  OR (q.owner_role='manager' AND EXISTS (
                    SELECT 1 FROM reporting_lines l WHERE l.group_id=w.group_id AND l.company_id=w.company_id AND l.employment_id=w.id
                      AND l.manager_account_id=q.owner_id AND l.effective_from<=? AND (l.effective_until IS NULL OR l.effective_until>?))))
                AND " . $comparison, [$actor->groupId, $company, $actor->accountId, $today, $today, $today, $today, $cursor]);
    }

    private function activationReceipt(Access $actor, int $company, int $id): array
    {
        $audit = $this->db->row("SELECT facts FROM audit_events WHERE group_id=? AND company_id=? AND object_type='onboarding_plan' AND object_id=? AND action='effective'",
            [$actor->groupId, $company, $id]);
        return json_decode($audit['facts'], true, flags: JSON_THROW_ON_ERROR);
    }

    private function findPlan(Access $actor, int $company, int $id, bool $lock = false): array
    {
        return $this->db->row('SELECT * FROM onboarding_plans WHERE group_id=? AND company_id=? AND id=?' . ($lock ? ' FOR UPDATE' : ''),
            [$actor->groupId, $company, $id]) ?? throw new BusinessError(404, 'onboarding_plan_not_found');
    }

    private function lockPlan(Access $actor, int $company, int $id): array
    {
        $plan = $this->findPlan($actor, $company, $id);
        $offer = $this->lockOffer($actor, $company, (int) $plan['position_id'], (int) $plan['offer_id']);
        return [$this->findPlan($actor, $company, $id, true), $offer];
    }

    private function lockOffer(Access $actor, int $company, int $position, int $offer): array
    {
        $this->organization->lockPosition($actor, $company, $position);
        return $this->db->row('SELECT o.state,o.version,o.effective_on,o.position_id,a.candidate_id,a.requisition_id
            FROM offers o JOIN applications a ON a.group_id=o.group_id AND a.company_id=o.company_id AND a.position_id=o.position_id AND a.id=o.application_id
            WHERE o.group_id=? AND o.company_id=? AND o.position_id=? AND o.id=? FOR UPDATE',
            [$actor->groupId, $company, $position, $offer]) ?? throw new BusinessError(404, 'offer_not_found');
    }

    private function requireAccepted(array $offer, int $version): void
    {
        if ($offer['state'] !== 'accepted' || (int) $offer['version'] !== $version) {
            throw new BusinessError(409, 'offer_state_conflict');
        }
    }

    private function approval(Access $actor, int $company, array $offer, string $date): array
    {
        $position = (int) $offer['position_id'];
        $approval = $this->funding->forRequisition($actor, $company, $position, (int) $offer['requisition_id'])
            ?? throw new BusinessError(409, 'onboarding_requires_approved_hiring_budget');
        $this->funding->validateDate($actor, $company, $position, $approval, $date);
        return $approval;
    }

    private function checkIdentity(Access $actor, int $company, int $candidate, string $code, int $employee, int $manager): void
    {
        if (!$this->hasRole($actor, $company, $employee, 'employee')) {
            throw new BusinessError(404, 'employee_account_not_found');
        }
        if ($employee === $manager || !$this->hasRole($actor, $company, $manager, 'manager')) {
            throw new BusinessError(404, 'manager_not_found');
        }
        $people = $this->db->rows('SELECT candidate_id,employee_code,account_id FROM employees
            WHERE group_id=? AND (candidate_id=? OR employee_code=? OR account_id=?)', [$actor->groupId, $candidate, $code, $employee]);
        foreach ($people as $person) {
            if ((int) $person['candidate_id'] !== $candidate || strcasecmp($person['employee_code'], $code) !== 0
                || ($person['account_id'] !== null && (int) $person['account_id'] !== $employee)) {
                throw new BusinessError(409, 'onboarding_identity_conflict');
            }
        }
    }

    private function hasRole(Access $actor, int $company, int $account, string $role): bool
    {
        return $this->db->row('SELECT 1 FROM company_roles r JOIN accounts a ON a.group_id=r.group_id AND a.id=r.account_id
            WHERE r.group_id=? AND r.company_id=? AND r.account_id=? AND r.role=? AND a.enabled=1',
            [$actor->groupId, $company, $account, $role]) !== null;
    }

    private function audit(Access $actor, int $company, int $id, string $action, array $facts): array
    {
        $facts = ['plan_id' => $id] + $facts;
        $this->operations->audit($actor, $company, 'onboarding_plan', $id, $action, $facts);
        return $facts;
    }
}
