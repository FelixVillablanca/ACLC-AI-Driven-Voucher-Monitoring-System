<?php

namespace App\Domain\Budgets\Actions;

use App\Domain\Approvals\Support\ApprovalRoute;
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

/**
 * A department's budget PROPOSALS (departments = officer teams, user decisions 2026-11-29). Nothing an officer does
 * here changes a budget: every new budget and every change waits for a Supervisor (DecideBudgetChange). Rules:
 *  - only the department's own officer members see it (anyone else: 404, like another company's department), and
 *    only its HEAD may propose, update or cancel (user decision 2026-11-29; other members 403 HEAD_ONLY, a department
 *    without a head 403 NO_DEPARTMENT_HEAD)
 *  - at most ONE pending proposal per department + fiscal year (409 BUDGET_REQUEST_PENDING)
 *  - propose     a new yearly budget (409 BUDGET_EXISTS when the department already has one for that year)
 *  - change      a new amount and/or alert % for an existing budget; stale form (was_total / was_alert_pct) → 409
 *                BUDGET_CHANGED; nothing different → 409 NOTHING_CHANGED
 *  - revise      the head updates a waiting proposal (stale: was_requested / was_alert_pct → 409 PROPOSAL_CHANGED)
 *  - cancel      the head takes a waiting proposal back (a new head may handle the old head's proposal)
 * Each step is ONE transaction with an audit row; the company's Supervisors get a bell notice for new / updated ones.
 */
class SaveBudget
{
    /** @param array{department_id: int, fiscal_year: int, total_budget: string, alert_threshold_pct: numeric, reason: string} $data */
    public function propose(array $data, User $officer, Company $company, ?string $ip): BudgetChangeRequest
    {
        return DB::transaction(function () use ($data, $officer, $company, $ip) {
            $department = $this->memberDepartment((int) $data['department_id'], $officer, $company);
            $year = (int) $data['fiscal_year'];
            $exists = BudgetAllocation::query()->where('company_id', $company->id)->where('department_id', $department->id)
                ->where('fiscal_year', $year)->lockForUpdate()->exists();
            if ($exists) {
                throw new ApiException("{$department->name} already has a ".FiscalYear::label($company, $year).' budget. Propose a change to it instead.', 'BUDGET_EXISTS', 409);
            }
            $this->assertNoPending($department, $year);

            $request = BudgetChangeRequest::create([
                'company_id' => $company->id,
                'kind' => 'allocate',
                'department_id' => $department->id,
                'fiscal_year' => $year,
                'requested_budget' => bcadd((string) $data['total_budget'], '0', 2),
                'requested_alert_pct' => $data['alert_threshold_pct'],
                'reason' => $data['reason'],
                'status' => 'pending',
                'requested_by' => $officer->id,
            ]);
            $this->auditRequest($officer, $company, 'budget_proposed', $request, null, $this->proposal($request), $ip);
            $this->tellSupervisors($company, $request, $department, "New budget proposal: {$department->name}",
                "{$officer->full_name} proposes a ".FiscalYear::label($company, $year).' budget of ₱'.number_format((float) $request->requested_budget, 2)
                ." for {$department->name} in {$company->name}. “".mb_strimwidth($request->reason, 0, 160, '…').'”');

            return $request;
        });
    }

    /** @param array{total_budget: string, alert_threshold_pct: numeric, reason: string, was_total: string, was_alert_pct: numeric} $data */
    public function change(int $budgetId, array $data, User $officer, Company $company, ?string $ip): BudgetChangeRequest
    {
        return DB::transaction(function () use ($budgetId, $data, $officer, $company, $ip) {
            /** @var BudgetAllocation $budget */
            $budget = BudgetAllocation::query()->where('company_id', $company->id)->whereKey($budgetId)->lockForUpdate()->firstOrFail();
            $department = $this->memberDepartment((int) $budget->department_id, $officer, $company);
            // optimistic concurrency: the form sends the numbers it showed ("was"); someone else changed them → 409
            if (bccomp((string) $data['was_total'], (string) $budget->total_budget, 2) !== 0
                || bccomp((string) $data['was_alert_pct'], (string) $budget->alert_threshold_pct, 2) !== 0) {
                throw new ApiException('This budget changed while you were editing. The latest numbers are loaded: check them and try again.', 'BUDGET_CHANGED', 409);
            }
            $this->assertNoPending($department, (int) $budget->fiscal_year);

            $total = bcadd((string) $data['total_budget'], '0', 2);
            $alert = bcadd((string) $data['alert_threshold_pct'], '0', 2);
            if (bccomp($total, (string) $budget->total_budget, 2) === 0 && bccomp($alert, (string) $budget->alert_threshold_pct, 2) === 0) {
                throw new ApiException('Nothing changed: the amount and the alert % are the same as now.', 'NOTHING_CHANGED', 409);
            }

            $request = BudgetChangeRequest::create([
                'company_id' => $company->id,
                'kind' => 'change',
                'department_id' => $department->id,
                'fiscal_year' => (int) $budget->fiscal_year,
                'budget_allocation_id' => $budget->id,
                'current_budget' => $budget->total_budget,
                'requested_budget' => $total,
                'current_alert_pct' => $budget->alert_threshold_pct,
                'requested_alert_pct' => $alert,
                'reason' => $data['reason'],
                'status' => 'pending',
                'requested_by' => $officer->id,
            ]);
            AuditTrail::record([
                'user_id' => $officer->id, 'company_id' => $company->id, 'action' => 'budget_change_requested',
                'table_name' => 'budget_allocations', 'record_id' => $budget->id,
                'old_values' => $this->values($budget),
                'new_values' => ['total_budget' => $total, 'alert_threshold_pct' => $alert, 'request_id' => $request->id, 'reason' => $data['reason']],
                'ip_address' => $ip,
            ]);
            $this->tellSupervisors($company, $request, $department, "Budget change needs your approval: {$department->name}",
                "{$officer->full_name} asks to change the ".FiscalYear::label($company, (int) $budget->fiscal_year)
                .' budget from ₱'.number_format((float) $budget->total_budget, 2).' to ₱'.number_format((float) $total, 2)
                ." in {$company->name}. “".mb_strimwidth($data['reason'], 0, 160, '…').'”');

            return $request;
        });
    }

    /**
     * Update a waiting proposal (the department head).
     *
     * @param  array{total_budget: string, alert_threshold_pct: numeric, reason: string, was_requested: string, was_alert_pct: numeric}  $data
     */
    public function revise(int $requestId, array $data, User $officer, Company $company, ?string $ip): BudgetChangeRequest
    {
        return DB::transaction(function () use ($requestId, $data, $officer, $company, $ip) {
            $request = $this->lockPending($requestId, $officer, $company);
            if (bccomp((string) $data['was_requested'], (string) $request->requested_budget, 2) !== 0
                || bccomp((string) $data['was_alert_pct'], (string) $request->requested_alert_pct, 2) !== 0) {
                throw new ApiException('Someone updated this proposal while you were editing. The latest version is loaded: check it and try again.', 'PROPOSAL_CHANGED', 409);
            }

            $total = bcadd((string) $data['total_budget'], '0', 2);
            $alert = bcadd((string) $data['alert_threshold_pct'], '0', 2);
            if (! $request->isNew() && bccomp($total, (string) $request->current_budget, 2) === 0 && bccomp($alert, (string) $request->current_alert_pct, 2) === 0) {
                throw new ApiException('That’s the budget as it is now. Cancel the proposal instead if nothing should change.', 'NOTHING_CHANGED', 409);
            }
            $old = $this->proposal($request);
            $request->forceFill(['requested_budget' => $total, 'requested_alert_pct' => $alert, 'reason' => $data['reason']])->save();
            $this->auditRequest($officer, $company, 'budget_proposal_updated', $request, $old, $this->proposal($request), $ip);

            $department = Department::find($request->department_id);
            $this->tellSupervisors($company, $request, $department, "Budget proposal updated: {$department?->name}",
                "{$officer->full_name} updated the proposal to ₱".number_format((float) $total, 2)." in {$company->name}. “"
                .mb_strimwidth($data['reason'], 0, 160, '…').'”');

            return $request->fresh();
        });
    }

    /** Take a waiting proposal back (the department head). */
    public function cancelRequest(int $requestId, User $officer, Company $company, ?string $ip): BudgetChangeRequest
    {
        return DB::transaction(function () use ($requestId, $officer, $company, $ip) {
            $request = $this->lockPending($requestId, $officer, $company);
            $request->forceFill(['status' => 'cancelled', 'decided_by' => $officer->id, 'decided_at' => now()])->save();
            $this->auditRequest($officer, $company, 'budget_change_cancelled', $request,
                ['request_id' => $request->id, 'status' => 'pending'], ['request_id' => $request->id, 'status' => 'cancelled'], $ip);

            return $request;
        });
    }

    // ------------------------------------------------------------------ the rules

    /**
     * The department, locked, when the officer is its HEAD. Not on its team: 404 (as for another company's); on the
     * team but not the head: 403 HEAD_ONLY / NO_DEPARTMENT_HEAD (user decision 2026-11-29).
     */
    private function memberDepartment(int $departmentId, User $officer, Company $company): Department
    {
        $department = Department::query()->where('company_id', $company->id)->whereKey($departmentId)->lockForUpdate()->first();
        if (! $department || ! DepartmentTeam::isMember($officer, $department->id)) {
            throw new ApiException('We could not find what you are looking for.', 'NOT_FOUND', 404);
        }
        self::assertHead($department, $officer);

        return $department;
    }

    /** Only the head proposes; the message names them, or says the department has none yet. */
    public static function assertHead(Department $department, User $officer): void
    {
        if ((int) $department->head_user_id === (int) $officer->id) {
            return;
        }
        if (! $department->head_user_id) {
            throw new ApiException(
                "{$department->name} has no head yet, so nobody can propose its budget. Ask your Admin to choose a head.",
                'NO_DEPARTMENT_HEAD', 403);
        }
        $head = User::query()->whereKey($department->head_user_id)->first(['first_name', 'last_name']);
        throw new ApiException(
            'Only the head of '.$department->name.($head ? " ({$head->first_name} {$head->last_name})" : '')
            .' can propose or change its budget. You can still see it.',
            'HEAD_ONLY', 403);
    }

    private function assertNoPending(Department $department, int $year): void
    {
        $pending = BudgetChangeRequest::query()->where('department_id', $department->id)->where('fiscal_year', $year)
            ->where('status', 'pending')->lockForUpdate()->exists();
        if ($pending) {
            throw new ApiException("A budget proposal for {$department->name} is already waiting for a Supervisor. Update that one, or cancel it first.", 'BUDGET_REQUEST_PENDING', 409);
        }
    }

    private function lockPending(int $requestId, User $officer, Company $company): BudgetChangeRequest
    {
        /** @var BudgetChangeRequest|null $request */
        $request = BudgetChangeRequest::query()->where('company_id', $company->id)->whereKey($requestId)->lockForUpdate()->first();
        if (! $request || ! DepartmentTeam::isMember($officer, (int) $request->department_id)) {
            throw new ApiException('We could not find what you are looking for.', 'NOT_FOUND', 404);
        }
        self::assertHead(Department::query()->findOrFail($request->department_id), $officer);
        if ($request->status !== 'pending') {
            throw new ApiException('This proposal was already '.$request->status.'.', 'REQUEST_ALREADY_DECIDED', 409);
        }

        return $request;
    }

    private function tellSupervisors(Company $company, BudgetChangeRequest $request, ?Department $department, string $title, string $message): void
    {
        foreach (ApprovalRoute::supervisorsOf($company) as $supervisor) {
            Notification::create(['recipient_id' => $supervisor->id, 'type' => 'budget_change', 'title' => $title, 'message' => $message]);
        }
    }

    private function proposal(BudgetChangeRequest $r): array
    {
        return [
            'request_id' => $r->id, 'kind' => $r->kind, 'department_id' => $r->department_id, 'fiscal_year' => $r->fiscal_year,
            'requested_budget' => (string) $r->requested_budget, 'requested_alert_pct' => (string) $r->requested_alert_pct, 'reason' => $r->reason,
        ];
    }

    /** New-budget proposals have no allocation yet: their rows go on the request itself (the history follows the allocation once it exists). */
    private function auditRequest(User $by, Company $company, string $action, BudgetChangeRequest $r, ?array $old, array $new, ?string $ip): void
    {
        AuditTrail::record([
            'user_id' => $by->id, 'company_id' => $company->id, 'action' => $action,
            'table_name' => $r->budget_allocation_id ? 'budget_allocations' : 'budget_change_requests',
            'record_id' => $r->budget_allocation_id ?: $r->id,
            'old_values' => $old, 'new_values' => $new,
            'ip_address' => $ip,
        ]);
    }

    private function values(BudgetAllocation $b): array
    {
        return [
            'department_id' => $b->department_id,
            'fiscal_year' => $b->fiscal_year,
            'total_budget' => (string) $b->total_budget,
            'alert_threshold_pct' => (string) $b->alert_threshold_pct,
        ];
    }
}
