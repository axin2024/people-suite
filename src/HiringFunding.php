<?php

declare(strict_types=1);

namespace PeopleSuite;

final class HiringFunding
{
    public function __construct(private readonly Database $db, private readonly Organization $organization)
    {
    }

    public function approved(Access $actor, int $company, int $after): array
    {
        $actor->company($company, 'hr');
        return $this->db->rows(
            "SELECT b.id,b.position_id,b.department_id,b.revision,b.start_month AS starts_on,
                    DATE_ADD(b.start_month,INTERVAL b.months MONTH) AS ends_before,p.code AS position_code
             FROM workforce_budget_requests b JOIN positions p
               ON p.group_id=b.group_id AND p.company_id=b.company_id AND p.id=b.position_id
             WHERE b.group_id=? AND b.company_id=? AND b.state='approved' AND b.fte_bp=10000 AND b.id>?
             ORDER BY b.id LIMIT 100", [$actor->groupId, $company, $after],
        );
    }

    public function bind(Access $actor, int $company, int $position, int $req, int $approval, int $revision, string $start): array
    {
        $record = $this->approval($actor->groupId, $company, $approval, $revision);
        $this->validateDate($actor, $company, $position, $record, $start);
        $this->db->run(
            'INSERT INTO hiring_funding (group_id,company_id,position_id,requisition_id,request_id,approval_revision)
             VALUES (?,?,?,?,?,?)', [$actor->groupId, $company, $position, $req, $approval, $revision],
        );
        return $record;
    }

    public function forRequisition(Access $actor, int $company, int $position, int $req): ?array
    {
        $binding = $this->db->row(
            'SELECT request_id,approval_revision FROM hiring_funding WHERE group_id=? AND company_id=? AND position_id=? AND requisition_id=?',
            [$actor->groupId, $company, $position, $req],
        );
        return $binding === null ? null : $this->approval(
            $actor->groupId, $company, (int) $binding['request_id'], (int) $binding['approval_revision'],
        );
    }

    public function validateDate(Access $actor, int $company, int $position, array $approval, string $date): void
    {
        if ((int) $approval['position_id'] !== $position || $date < $approval['starts_on'] || $date >= $approval['ends_before']) {
            throw new BusinessError(409, 'outside_approved_hiring_period');
        }
        $revision = $this->organization->activeRevision($actor, $company, $position, $date);
        if ($revision['department_id'] !== $approval['department_id']) {
            throw new BusinessError(409, 'approved_hiring_department_changed');
        }
        if ($this->db->row(
            'SELECT 1 FROM workforce_budget_reservations WHERE group_id=? AND company_id=? AND request_id=? AND period_start=? AND fte_bp=10000',
            [$actor->groupId, $company, $approval['id'], substr($date, 0, 7) . '-01'],
        ) === null) {
            throw new BusinessError(409, 'approved_hiring_month_unfunded');
        }
    }

    public function available(Access $actor, int $company, int $approval, string $date): void
    {
        foreach ($this->occupancy($actor, $company, $approval, $date) as $record) {
            if ($record['status'] !== 'released') {
                throw new BusinessError(409, 'approved_hiring_capacity_exhausted');
            }
        }
    }

    public function ledger(Access $actor, int $company, int $approval): array
    {
        $actor->company($company, 'hr');
        return $this->db->transaction(function () use ($actor, $company, $approval): array {
            $record = $this->approval($actor->groupId, $company, $approval);
            $this->organization->lockPosition($actor, $company, (int) $record['position_id']);
            $day = (new TalentSkills($this->db, new Operations($this->db)))->today($actor, $company);
            $rows = $this->occupancy($actor, $company, $approval, min($day, $record['ends_before']));
            $counts = array_count_values(array_column($rows, 'status'));
            $held = $counts['held'] ?? 0;
            $filled = $counts['filled'] ?? 0;
            return ['approval' => $record, 'approved' => 1, 'vacant' => max(0, 1 - $held - $filled),
                'held' => $held, 'filled' => $filled, 'occupancy' => $rows, 'requisitions' => $this->db->rows(
                    'SELECT r.id,r.position_id,r.proposed_start,r.state,r.justification FROM hiring_funding f
                     JOIN requisitions r ON r.group_id=f.group_id AND r.company_id=f.company_id AND r.position_id=f.position_id AND r.id=f.requisition_id
                     WHERE f.group_id=? AND f.company_id=? AND f.request_id=? ORDER BY r.id', [$actor->groupId, $company, $approval],
                )];
        });
    }

    public function get(Access $actor, int $company, int $id, ?int $revision = null): array
    {
        $actor->company($company, 'hr');
        return $this->approval($actor->groupId, $company, $id, $revision);
    }

    private function approval(int $group, int $company, int $id, ?int $revision = null): array
    {
        $record = $this->db->row(
            "SELECT b.id,b.position_id,b.department_id,b.revision,b.start_month AS starts_on,
                    DATE_ADD(b.start_month,INTERVAL b.months MONTH) AS ends_before,h.actor_id AS approved_by,h.recorded_at AS approved_at
             FROM workforce_budget_requests b JOIN workforce_budget_history h
               ON h.group_id=b.group_id AND h.company_id=b.company_id AND h.request_id=b.id AND h.revision=b.revision
             WHERE b.group_id=? AND b.company_id=? AND b.id=? AND b.state='approved' AND b.fte_bp=10000",
            [$group, $company, $id],
        ) ?? throw new BusinessError(404, 'approved_hiring_budget_not_found');
        if ($revision !== null && (int) $record['revision'] !== $revision) {
            throw new BusinessError(409, 'budget_revision_changed');
        }
        return $record;
    }

    private function occupancy(Access $actor, int $company, int $approval, string $date): array
    {
        return $this->db->rows(
            "SELECT s.id AS slot_id, f.requisition_id, o.id AS offer_id, m.id AS move_id, s.starts_on,
                    d.decision_ref, p.id AS onboarding_id, a.id AS assignment_id, a.employment_id,
                    CASE WHEN s.released_at IS NOT NULL OR (a.effective_until IS NOT NULL AND a.effective_until<=?) THEN 'released'
                         WHEN a.id IS NOT NULL THEN 'filled' ELSE 'held' END AS status
             FROM headcount_slots s
             LEFT JOIN offers o ON o.group_id=s.group_id AND o.company_id=s.company_id AND o.position_id=s.position_id AND o.id=s.offer_id
             LEFT JOIN applications x ON x.group_id=o.group_id AND x.company_id=o.company_id AND x.position_id=o.position_id AND x.id=o.application_id
             LEFT JOIN hiring_funding f ON f.group_id=x.group_id AND f.company_id=x.company_id AND f.position_id=x.position_id AND f.requisition_id=x.requisition_id
             LEFT JOIN offer_decisions d ON d.group_id=o.group_id AND d.company_id=o.company_id AND d.position_id=o.position_id AND d.offer_id=o.id AND d.action='accept'
             LEFT JOIN onboarding_plans p ON p.group_id=o.group_id AND p.company_id=o.company_id AND p.position_id=o.position_id AND p.offer_id=o.id
             LEFT JOIN internal_moves m ON m.group_id=s.group_id AND m.company_id=s.company_id AND m.slot_id=s.id
             LEFT JOIN internal_openings i ON i.id=m.opening_id
             LEFT JOIN assignments a ON a.group_id=s.group_id AND a.company_id=s.company_id AND a.position_id=s.position_id AND a.slot_id=s.id
             WHERE s.group_id=? AND s.company_id=? AND (f.request_id=? OR i.budget_id=?)
             ORDER BY s.id", [$date, $actor->groupId, $company, $approval, $approval],
        );
    }
}
