<?php

namespace App\Domain\Budgets\Queries;

use App\Domain\Audit\AuditCatalog;
use App\Domain\Budgets\Support\FiscalYear;
use App\Domain\Tenancy\Support\DepartmentTeam;
use App\Domain\Vouchers\VoucherStatus as S;
use App\Models\BudgetAllocation;
use App\Models\BudgetChangeRequest;
use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What the Accounting Officer's Budgets pages show (2026-11-27), for the company in X-Company-ID. Real data only:
 *   overview($year)              Framer AwnFnuBYJ: 4 cards + one row per department (with or without a budget)
 *   department($id, $year)       Framer kpJmhDxKE: the numbers, usage bar, monthly spend, by category,
 *                                a pending sign-off request and the change history
 *   alertCount()                 the sidebar's "N alert(s)": this fiscal year's budgets at or over their alert %
 * "Pending" = vouchers still in review (pending + under_review): not spent yet, but on their way.
 * "Unbudgeted" (2026-11-28) = approved spending in that fiscal year that no budget covers: departments with no budget
 *   for the year, and vouchers with no department. It isn't lost: a budget allocated later starts with it (usedFor).
 * Since 2026-11-29 (departments = officer teams) an Accounting Officer sees only the departments they're a member of
 * (another one = 404); the Supervisor sees the whole company. Every budget is a proposal first: each row carries the
 * department's waiting proposal (`proposal`, a new budget or a change), and nothing is "signed off above" an amount.
 */
class BudgetBoard
{
    private const IN_REVIEW = [S::Pending->value, S::UnderReview->value];

    /** @var list<int>|null the officer's departments; null = the whole company (Supervisor) */
    private ?array $departmentIds;

    public function __construct(private Company $company, private User $viewer)
    {
        $this->departmentIds = $viewer->role === DepartmentTeam::MEMBER_ROLE ? DepartmentTeam::departmentIdsOf($viewer) : null;
    }

    /** Limits a query on department_id to the officer's departments (no-op for the Supervisor). */
    private function scope($query, string $column = 'department_id')
    {
        return $this->departmentIds === null ? $query : $query->whereIn($column, $this->departmentIds ?: [0]);
    }

    /** department id => head user id (null = no head), for the departments shown */
    private ?array $heads = null;

    /**
     * May the viewer propose for this department? Only its HEAD (user decision 2026-11-29); the other members see the
     * budget and its proposals without the buttons. Supervisors never propose.
     */
    private function canPropose(int $departmentId): bool
    {
        return $this->departmentIds !== null && in_array($departmentId, $this->departmentIds, true)
            && $this->headOf($departmentId)['id'] === (int) $this->viewer->id;
    }

    /** @return array{id: ?int, name: ?string} */
    private function headOf(int $departmentId): array
    {
        $this->heads ??= DB::table('departments')->where('departments.company_id', $this->company->id)
            ->leftJoin('users', 'users.id', '=', 'departments.head_user_id')
            ->get(['departments.id', 'departments.head_user_id', 'users.first_name', 'users.last_name'])
            ->mapWithKeys(fn ($d) => [(int) $d->id => [
                'id' => $d->head_user_id ? (int) $d->head_user_id : null,
                'name' => $d->head_user_id ? trim("{$d->first_name} {$d->last_name}") : null,
            ]])->all();

        return $this->heads[$departmentId] ?? ['id' => null, 'name' => null];
    }

    /**
     * For a member who isn't the head: why there are no buttons (null for the head and for Supervisors).
     * "Only the head (Jose Ramos) proposes changes." / "No head yet: ask your Admin to choose one."
     */
    private function proposeNote(int $departmentId): ?string
    {
        if ($this->departmentIds === null || ! in_array($departmentId, $this->departmentIds, true) || $this->canPropose($departmentId)) {
            return null;
        }
        $head = $this->headOf($departmentId);

        return $head['id']
            ? "Only the department head ({$head['name']}) can propose or change this budget."
            : 'This department has no head yet, so nobody can propose its budget. Ask your Admin to choose one.';
    }

    /** @return list<int> fiscal years to pick from: those with budgets, this one and the next, newest first */
    public function years(): array
    {
        $current = FiscalYear::current($this->company);
        $years = $this->scope(BudgetAllocation::query()->where('company_id', $this->company->id))->distinct()->pluck('fiscal_year')->map(fn ($y) => (int) $y)->all();

        return collect([...$years, $current, $current + 1])->unique()->sortDesc()->values()->all();
    }

    public function overview(int $year): array
    {
        $budgets = $this->budgets($year)->keyBy('department_id');
        $requests = $this->pendingRequests($year);

        $rows = $this->scope(Department::query()->where('company_id', $this->company->id), 'id')
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $budgets->keys()))
            ->orderBy('name')->get(['id', 'name', 'code', 'is_active'])
            ->map(fn (Department $d) => [
                'department' => ['id' => $d->id, 'name' => $d->name, 'code' => $d->code, 'is_active' => (bool) $d->is_active],
                'budget' => ($b = $budgets->get($d->id)) ? $this->budgetData($b, $requests->get($d->id)) : null,
                'proposal' => ($r = $requests->get($d->id)) ? $this->requestData($r) : null,
                'can_propose' => $this->canPropose($d->id) && $d->is_active,
                'head' => $this->headOf($d->id)['name'],
                'propose_note' => $this->proposeNote($d->id),
            ])
            ->sortBy(fn ($r) => $r['budget'] ? -$r['budget']['used_pct'] : PHP_INT_MAX)->values();

        $total = (string) $budgets->reduce(fn ($c, $b) => bcadd($c, (string) $b->total_budget, 2), '0.00');
        $used = (string) $budgets->reduce(fn ($c, $b) => bcadd($c, (string) $b->used_amount, 2), '0.00');
        $over = $rows->filter(fn ($r) => $r['budget'] && $r['budget']['over_alert'])->values();

        return [
            'company' => $this->company->name,
            'fiscal_year' => $year,
            'current_year' => FiscalYear::current($this->company),
            'label' => FiscalYear::label($this->company, $year),
            'years' => array_map(fn ($y) => ['year' => $y, 'label' => FiscalYear::label($this->company, $y)], $this->years()),
            'period' => $this->period($year),
            'summary' => [
                'total_allocated' => $total,
                'departments' => $budgets->count(),
                'used' => $used,
                'used_pct' => BudgetAllocation::pct($used, $total),
                'remaining' => bcsub($total, $used, 2),
                'pending_amount' => $this->isCurrent($year) ? (string) $this->inReview()->selectRaw('COALESCE(SUM(amount), 0) as t')->value('t') : null,
                'pending_count' => $this->isCurrent($year) ? $this->inReview()->count() : null,
                'over_alert' => $over->count(),
                'over_alert_first' => $over->first() ? ['name' => $over->first()['department']['name'], 'used_pct' => $over->first()['budget']['used_pct']] : null,
            ],
            'rows' => $rows->all(),
            'unbudgeted' => $this->unbudgeted($year, $budgets->keys()->all()),
            // a new budget can be proposed for one of the departments I head with no budget and no waiting proposal
            'can_allocate' => $rows->contains(fn ($r) => $r['can_propose'] && ! $r['budget'] && ! $r['proposal']),
            // only heads propose (2026-11-29): how many of my departments I head
            'heads_count' => $this->departmentIds === null ? null : $rows->filter(fn ($r) => $this->canPropose($r['department']['id']))->count(),
            'every_budget_needs_approval' => true, // since 2026-11-29: a Supervisor approves every new budget and change
            'my_departments' => $this->departmentIds === null ? null : count($this->departmentIds),
        ];
    }

    public function department(int $departmentId, int $year): array
    {
        $department = $this->scope(Department::query()->where('company_id', $this->company->id), 'id')
            ->with('head:id,first_name,last_name')->findOrFail($departmentId);
        $budget = $this->budgets($year)->firstWhere('department_id', $department->id);
        $request = $this->pendingRequests($year)->get($department->id);
        [$from, $to] = FiscalYear::range($this->company, $year);

        $current = $this->isCurrent($year);
        $pending = $current ? $this->inReview()->where('department_id', $department->id) : null;
        $pendingAmount = $pending ? (string) (clone $pending)->selectRaw('COALESCE(SUM(amount), 0) as t')->value('t') : '0.00';
        $data = $budget ? $this->budgetData($budget, $request) : null;
        if ($data) {
            $data['remaining'] = bcsub((string) $budget->total_budget, (string) $budget->used_amount, 2);
            $data['after_pending_pct'] = BudgetAllocation::pct(bcadd((string) $budget->used_amount, $pendingAmount, 2), (string) $budget->total_budget);
        }

        return [
            'company' => $this->company->name,
            'fiscal_year' => $year,
            'current_year' => FiscalYear::current($this->company),
            'label' => FiscalYear::label($this->company, $year),
            'years' => array_map(fn ($y) => ['year' => $y, 'label' => FiscalYear::label($this->company, $y)], $this->years()),
            'period' => $this->period($year),
            'department' => [
                'id' => $department->id, 'name' => $department->name, 'code' => $department->code, 'is_active' => (bool) $department->is_active,
                'head' => $department->head ? trim($department->head->first_name.' '.$department->head->last_name) : null,
                'vouchers_this_month' => DB::table('vouchers')->where('company_id', $this->company->id)->where('department_id', $department->id)
                    ->whereNotIn('status', [S::Draft->value, S::Cancelled->value])
                    ->whereBetween('submitted_at', [Carbon::now()->startOfMonth(), Carbon::now()])->count(),
            ],
            'budget' => $data,
            'pending' => $current ? [
                'amount' => $pendingAmount,
                'count' => (clone $pending)->count(),
                'top' => (clone $pending)->orderByDesc('amount')->limit(3)->get(['id', 'voucher_number', 'payee_name', 'amount', 'status'])
                    ->map(fn ($v) => ['id' => $v->id, 'voucher_number' => $v->voucher_number, 'payee_name' => $v->payee_name, 'amount' => (string) $v->amount, 'status' => $v->status])->all(),
            ] : null,
            'monthly' => $this->monthly($department->id, $from, $year),
            'categories' => $this->categories($department->id, $from, $to),
            'request' => $request ? $this->requestData($request) : null,
            'history' => $budget ? $this->history($budget->id) : [],
            'can_propose' => $this->canPropose($department->id) && $department->is_active,
            'head' => $this->headOf($department->id)['name'],
            'propose_note' => $this->proposeNote($department->id),
            'every_budget_needs_approval' => true,
        ];
    }

    public function alertCount(): int
    {
        return $this->scope(BudgetAllocation::query()->where('company_id', $this->company->id))->where('fiscal_year', FiscalYear::current($this->company))
            ->where('total_budget', '>', 0)->whereRaw('used_amount * 100 >= total_budget * alert_threshold_pct')->count();
    }

    /**
     * Approved spending of the fiscal year that no budget covers.
     *
     * @param  list<int>  $budgetedDepartments
     * @return array{amount: string, count: int, departments: list<array{id: int, name: string, amount: string, count: int}>, no_department: array{amount: string, count: int}}
     */
    private function unbudgeted(int $year, array $budgetedDepartments): array
    {
        [$from, $to] = FiscalYear::range($this->company, $year);
        $rows = DB::table('vouchers as v')
            ->leftJoin('departments as d', 'd.id', '=', 'v.department_id')
            ->where('v.company_id', $this->company->id)->where('v.status', S::Approved->value)
            ->whereBetween('v.approved_at', [$from, $to])
            ->when($this->departmentIds !== null, fn ($q) => $q->whereIn('v.department_id', $this->departmentIds ?: [0]))
            ->where(fn ($q) => $q->whereNull('v.department_id')
                ->when($budgetedDepartments !== [], fn ($q) => $q->orWhereNotIn('v.department_id', $budgetedDepartments),
                    fn ($q) => $q->orWhereNotNull('v.department_id')))
            ->groupBy('v.department_id', 'd.name')
            ->selectRaw('v.department_id, d.name, COALESCE(SUM(v.amount), 0) as amount, COUNT(*) as n')
            ->get();

        $none = $rows->firstWhere('department_id', null);
        $departments = $rows->whereNotNull('department_id')
            ->map(fn ($r) => ['id' => (int) $r->department_id, 'name' => (string) $r->name, 'amount' => number_format((float) $r->amount, 2, '.', ''), 'count' => (int) $r->n])
            ->sortByDesc(fn ($r) => (float) $r['amount'])->values()->all();
        $total = $rows->reduce(fn ($c, $r) => bcadd($c, (string) $r->amount, 2), '0.00');

        return [
            'amount' => $total,
            'count' => (int) $rows->sum('n'),
            'departments' => $departments,
            'no_department' => ['amount' => $none ? number_format((float) $none->amount, 2, '.', '') : '0.00', 'count' => $none ? (int) $none->n : 0],
        ];
    }

    private function budgets(int $year)
    {
        return $this->scope(BudgetAllocation::query()->where('company_id', $this->company->id))->where('fiscal_year', $year)->get();
    }

    /** The waiting proposals of the year (new budgets and changes), one per department at most, keyed by department. */
    private function pendingRequests(int $year)
    {
        return $this->scope(BudgetChangeRequest::query()->where('company_id', $this->company->id))
            ->where('fiscal_year', $year)->where('status', 'pending')
            ->with('requester:id,first_name,last_name')->get()->keyBy('department_id');
    }

    private function budgetData(BudgetAllocation $b, ?BudgetChangeRequest $request): array
    {
        $pct = BudgetAllocation::pct((string) $b->used_amount, (string) $b->total_budget, 1);

        return [
            'id' => $b->id,
            'total' => (string) $b->total_budget,
            'used' => (string) $b->used_amount,
            'used_pct' => $pct,
            'alert_pct' => (float) $b->alert_threshold_pct,
            'over_alert' => bccomp((string) $b->total_budget, '0', 2) > 0 && $pct >= (float) $b->alert_threshold_pct,
            'alert_since' => $b->alert_sent_at?->toIso8601String(),
            'updated_at' => $b->updated_at?->toIso8601String(),
            'pending_request' => $request && ! $request->isNew() ? ['id' => $request->id, 'requested_budget' => (string) $request->requested_budget] : null,
        ];
    }

    private function requestData(BudgetChangeRequest $r): array
    {
        return [
            'id' => $r->id,
            'kind' => $r->kind, // allocate = a new budget, change = an existing one
            'current_budget' => $r->current_budget !== null ? (string) $r->current_budget : null,
            'requested_budget' => (string) $r->requested_budget,
            'current_alert_pct' => $r->current_alert_pct !== null ? (float) $r->current_alert_pct : null,
            'requested_alert_pct' => (float) $r->requested_alert_pct,
            'reason' => $r->reason,
            'requested_by' => $r->requester ? trim($r->requester->first_name.' '.$r->requester->last_name) : null,
            'mine' => (int) $r->requested_by === (int) $this->viewer->id,
            'can_edit' => $this->canPropose((int) $r->department_id), // the department head updates or cancels it
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    /** Approved spending per month of the fiscal year (12 entries; future months are marked). */
    private function monthly(int $departmentId, Carbon $from, int $year): array
    {
        $to = $from->copy()->addMonthsNoOverflow(12)->subSecond();
        $sums = DB::table('vouchers')->where('company_id', $this->company->id)->where('department_id', $departmentId)
            ->where('status', S::Approved->value)->whereBetween('approved_at', [$from, $to])
            ->selectRaw("DATE_FORMAT(approved_at, '%Y-%m') as ym, SUM(amount) as total")->groupBy('ym')->pluck('total', 'ym');
        $now = Carbon::now();

        return collect(range(0, 11))->map(function ($i) use ($from, $sums, $now) {
            $m = $from->copy()->addMonthsNoOverflow($i);

            return [
                'month' => $m->format('Y-m'),
                'label' => $m->format('M'),
                'approved' => (string) ($sums[$m->format('Y-m')] ?? '0.00'),
                'is_current' => $m->isSameMonth($now),
                'is_future' => $m->copy()->startOfMonth()->gt($now),
            ];
        })->all();
    }

    /** Approved spending of the fiscal year by category, biggest first (top 5 + "Other"). */
    private function categories(int $departmentId, Carbon $from, Carbon $to): array
    {
        $rows = DB::table('vouchers as v')->leftJoin('voucher_categories as c', 'c.id', '=', 'v.category_id')
            ->where('v.company_id', $this->company->id)->where('v.department_id', $departmentId)
            ->where('v.status', S::Approved->value)->whereBetween('v.approved_at', [$from, $to])
            ->groupBy('c.name')->selectRaw('COALESCE(c.name, ?) as name, SUM(v.amount) as total', ['No category'])
            ->orderByDesc('total')->get();
        $sum = (string) $rows->reduce(fn ($c, $r) => bcadd($c, (string) $r->total, 2), '0.00');
        $top = $rows->take(5)->map(fn ($r) => ['name' => $r->name, 'amount' => (string) $r->total]);
        if ($rows->count() > 5) {
            $rest = (string) $rows->slice(5)->reduce(fn ($c, $r) => bcadd($c, (string) $r->total, 2), '0.00');
            $top->push(['name' => 'Other', 'amount' => $rest]);
        }

        return $top->map(fn ($r) => $r + ['pct' => BudgetAllocation::pct($r['amount'], $sum)])->values()->all();
    }

    /** The budget's audit rows, newest first (who, what, old → new, reason). */
    private function history(int $budgetId): array
    {
        return DB::table('audit_logs as l')->leftJoin('users as u', 'u.id', '=', 'l.user_id')
            ->where(fn ($q) => $q->where(fn ($a) => $a->where('l.table_name', 'budget_allocations')->where('l.record_id', $budgetId))
                ->orWhere(fn ($p) => $p->where('l.table_name', 'budget_change_requests')
                    ->whereIn('l.record_id', DB::table('budget_change_requests')->where('budget_allocation_id', $budgetId)->select('id'))))
            ->orderByDesc('l.id')->limit(10)
            ->get(['l.id', 'l.action', 'l.old_values', 'l.new_values', 'l.created_at', 'u.first_name', 'u.last_name'])
            ->map(function ($r) {
                $old = json_decode((string) $r->old_values, true) ?: [];
                $new = json_decode((string) $r->new_values, true) ?: [];

                return [
                    'id' => $r->id,
                    'action' => $r->action,
                    'label' => AuditCatalog::describe($r->action)['label'],
                    'by' => $r->first_name ? trim($r->first_name.' '.$r->last_name) : 'System',
                    'at' => Carbon::parse($r->created_at)->toIso8601String(),
                    'from' => isset($old['total_budget']) ? ['total' => $old['total_budget'], 'alert_pct' => (float) ($old['alert_threshold_pct'] ?? 0)] : null,
                    // a proposal row carries requested_* (budget_proposed / budget_proposal_updated)
                    'to' => isset($new['total_budget']) ? ['total' => $new['total_budget'], 'alert_pct' => (float) ($new['alert_threshold_pct'] ?? 0)]
                        : (isset($new['requested_budget']) && ! isset($new['status']) ? ['total' => $new['requested_budget'], 'alert_pct' => (float) ($new['requested_alert_pct'] ?? 0)] : null),
                    'reason' => $new['reason'] ?? null,
                ];
            })->all();
    }

    private function inReview()
    {
        return $this->scope(DB::table('vouchers')->where('company_id', $this->company->id)->whereIn('status', self::IN_REVIEW));
    }

    private function isCurrent(int $year): bool
    {
        return $year === FiscalYear::current($this->company);
    }

    /** @return array{state: string, elapsed_pct: int, starts: string, ends: string} state = current | past | future */
    private function period(int $year): array
    {
        [$from, $to] = FiscalYear::range($this->company, $year);
        $current = FiscalYear::current($this->company);

        return [
            'state' => $year === $current ? 'current' : ($year < $current ? 'past' : 'future'),
            'elapsed_pct' => FiscalYear::elapsedPct($this->company, $year),
            'starts' => $from->toDateString(),
            'ends' => $to->toDateString(),
        ];
    }
}
