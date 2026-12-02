<?php

namespace App\Domain\Budgets\Actions;

use App\Domain\Audit\AuditTrail;
use App\Domain\Budgets\Support\FiscalYear;
use App\Domain\Tenancy\Support\DepartmentTeam;
use App\Exceptions\ApiException;
use App\Models\BudgetAllocation;
use App\Models\BudgetChangeRequest;
use App\Models\Company;
use App\Models\Department;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The Supervisor's budget approval (Framer adI8wBXHd Budgets overview, KHqkVA77a Approve top-up). Since 2026-11-29
 * EVERY budget is a proposal from the department's officers (SaveBudget) and only takes effect here, in ONE transaction:
 *   approve   new budget ('allocate'): creates the yearly allocation (the amount asked, or a smaller one), "Used" starting
 *             at what the department already had approved that year (409 BUDGET_EXISTS if one appeared meanwhile).
 *             change: applies the new amount (asked, or a smaller change in the same direction) and the alert %
 *             (409 BUDGET_CHANGED if the budget isn't what the proposal was made against).
 *   decline   a note is required; nothing changes.
 * 409 REQUEST_ALREADY_DECIDED (decided / cancelled first), 403 SELF_SIGNOFF. Audit row + a bell notice to the
 * department's officers (its team) and whoever proposed it.
 */
class DecideBudgetChange
{
    public function __construct(private ConsumeBudget $consume) {}

    public function approve(int $requestId, ?string $approvedBudget, ?string $note, User $supervisor, Company $company, ?string $ip): BudgetChangeRequest
    {
        return DB::transaction(function () use ($requestId, $approvedBudget, $note, $supervisor, $company, $ip) {
            [$request, $budget] = $this->lock($requestId, $supervisor, $company);
            $asked = (string) $request->requested_budget;
            $total = $approvedBudget !== null ? bcadd($approvedBudget, '0', 2) : $asked;

            if ($request->isNew()) {
                if (bccomp($total, '0', 2) <= 0 || bccomp($total, $asked, 2) > 0) {
                    throw ValidationException::withMessages(['approved_budget' => ['Approve more than ₱0.00 and at most the ₱'.number_format((float) $asked, 2).' proposed.']]);
                }
                $budget = BudgetAllocation::create([
                    'company_id' => $company->id,
                    'department_id' => $request->department_id,
                    'fiscal_year' => $request->fiscal_year,
                    'total_budget' => $total,
                    'used_amount' => ConsumeBudget::usedFor($company, (int) $request->department_id, (int) $request->fiscal_year),
                    'alert_threshold_pct' => $request->requested_alert_pct,
                    'created_by' => $request->requested_by,
                    'updated_by' => $supervisor->id,
                ]);
                $request->forceFill(['budget_allocation_id' => $budget->id]);
                $old = null;
                $action = 'budget_allocated';
                $before = 0.0;
            } else {
                $this->assertChangeAmount($request, $total);
                $old = ['total_budget' => (string) $budget->total_budget, 'alert_threshold_pct' => (string) $budget->alert_threshold_pct];
                $before = $budget->usedPct();
                $budget->forceFill(['total_budget' => $total, 'alert_threshold_pct' => $request->requested_alert_pct, 'updated_by' => $supervisor->id])->save();
                $action = 'budget_change_approved';
            }
            $request->forceFill(['status' => 'approved', 'decided_by' => $supervisor->id, 'decided_at' => now(), 'decision_note' => $note ?: null])->save();

            AuditTrail::record([
                'user_id' => $supervisor->id, 'company_id' => $company->id, 'action' => $action,
                'table_name' => 'budget_allocations', 'record_id' => $budget->id,
                'old_values' => $old,
                'new_values' => ['department_id' => $budget->department_id, 'fiscal_year' => $budget->fiscal_year,
                    'total_budget' => $total, 'alert_threshold_pct' => (string) $request->requested_alert_pct,
                    'request_id' => $request->id, 'requested_budget' => $asked, 'proposed_by' => $request->requested_by,
                    'reason' => $note ?: $request->reason],
                'ip_address' => $ip,
            ]);
            $this->consume->checkAlert($budget, $company, $before);

            $partly = bccomp($total, $asked, 2) !== 0;
            $label = FiscalYear::label($company, (int) $budget->fiscal_year);
            $this->notify($request, $company,
                ($request->isNew() ? 'Budget approved' : 'Budget change approved').($partly ? ' (a smaller amount)' : '').': '.$this->department($request),
                "{$supervisor->full_name} approved the {$label} budget at ₱".number_format((float) $total, 2)
                .($partly ? ' (₱'.number_format((float) $asked, 2).' was proposed)' : '')
                .'.'.($note ? ' “'.mb_strimwidth($note, 0, 160, '…').'”' : ''));

            return $request->fresh();
        });
    }

    public function decline(int $requestId, string $note, User $supervisor, Company $company, ?string $ip): BudgetChangeRequest
    {
        return DB::transaction(function () use ($requestId, $note, $supervisor, $company, $ip) {
            [$request, $budget] = $this->lock($requestId, $supervisor, $company, checkBudget: false);
            $request->forceFill(['status' => 'declined', 'decided_by' => $supervisor->id, 'decided_at' => now(), 'decision_note' => $note])->save();

            AuditTrail::record([
                'user_id' => $supervisor->id, 'company_id' => $company->id, 'action' => 'budget_change_declined',
                'table_name' => $budget ? 'budget_allocations' : 'budget_change_requests',
                'record_id' => $budget?->id ?? $request->id,
                'old_values' => ['request_id' => $request->id, 'status' => 'pending'],
                'new_values' => ['request_id' => $request->id, 'kind' => $request->kind, 'status' => 'declined',
                    'requested_budget' => (string) $request->requested_budget, 'reason' => $note],
                'ip_address' => $ip,
            ]);
            $this->notify($request, $company,
                ($request->isNew() ? 'Budget proposal declined: ' : 'Budget change declined: ').$this->department($request),
                "{$supervisor->full_name} declined the proposed ₱".number_format((float) $request->requested_budget, 2)
                .($budget ? '. The budget stays at ₱'.number_format((float) $budget->total_budget, 2) : '. There is no budget yet; you can propose a new one')
                .'. “'.mb_strimwidth($note, 0, 160, '…').'”');

            return $request->fresh();
        });
    }

    /** "Approve less": any amount between the current budget (exclusive) and what was asked, in the direction asked. */
    private function assertChangeAmount(BudgetChangeRequest $request, string $total): void
    {
        $from = (string) $request->current_budget;
        $asked = (string) $request->requested_budget;
        $up = bccomp($asked, $from, 2) >= 0;
        $ok = $up ? (bccomp($total, $from, 2) > 0 && bccomp($total, $asked, 2) <= 0)
            : (bccomp($total, $from, 2) < 0 && bccomp($total, $asked, 2) >= 0);
        if (bccomp($asked, $from, 2) === 0) {
            $ok = bccomp($total, $asked, 2) === 0; // only the alert % changes
        }
        if (! $ok) {
            throw ValidationException::withMessages(['approved_budget' => [$up
                ? 'Approve more than ₱'.number_format((float) $from, 2).' and at most the ₱'.number_format((float) $asked, 2).' asked for.'
                : 'Approve less than ₱'.number_format((float) $from, 2).' and at least the ₱'.number_format((float) $asked, 2).' asked for.']]);
        }
    }

    /** @return array{0: BudgetChangeRequest, 1: ?BudgetAllocation} (no allocation for a new-budget proposal) */
    private function lock(int $requestId, User $supervisor, Company $company, bool $checkBudget = true): array
    {
        /** @var BudgetChangeRequest $request */
        $request = BudgetChangeRequest::query()->where('company_id', $company->id)->whereKey($requestId)->lockForUpdate()->firstOrFail();
        if ($request->status !== 'pending') {
            throw new ApiException('This proposal was already '.$request->status.'. The list is refreshed.', 'REQUEST_ALREADY_DECIDED', 409);
        }
        if ((int) $request->requested_by === (int) $supervisor->id) {
            throw new ApiException('You asked for this change, so another Supervisor has to decide on it.', 'SELF_SIGNOFF', 403);
        }

        if ($request->isNew()) {
            $exists = BudgetAllocation::query()->where('company_id', $company->id)->where('department_id', $request->department_id)
                ->where('fiscal_year', $request->fiscal_year)->lockForUpdate()->exists();
            if ($checkBudget && $exists) {
                throw new ApiException('This department got a budget for that year in the meantime. Decline this proposal.', 'BUDGET_EXISTS', 409);
            }

            return [$request, null];
        }

        /** @var BudgetAllocation $budget */
        $budget = BudgetAllocation::query()->where('company_id', $company->id)->whereKey($request->budget_allocation_id)->lockForUpdate()->firstOrFail();
        if ($checkBudget && bccomp((string) $budget->total_budget, (string) $request->current_budget, 2) !== 0) {
            throw new ApiException('This budget changed after the request was made. Decline it and ask Accounting to send a new one.', 'BUDGET_CHANGED', 409);
        }

        return [$request, $budget];
    }

    /** The department's officers (its team) + whoever proposed it. */
    private function notify(BudgetChangeRequest $request, Company $company, string $title, string $message): void
    {
        $ids = DepartmentTeam::recipientIds($company->id, (int) $request->department_id);
        if ($request->requested_by) {
            $ids[] = (int) $request->requested_by;
        }
        foreach (array_unique($ids) as $id) {
            Notification::create(['recipient_id' => $id, 'type' => 'budget_change', 'title' => $title, 'message' => $message." ({$company->name})"]);
        }
    }

    private function department(BudgetChangeRequest $request): string
    {
        return (string) Department::query()->whereKey($request->department_id)->value('name');
    }
}
