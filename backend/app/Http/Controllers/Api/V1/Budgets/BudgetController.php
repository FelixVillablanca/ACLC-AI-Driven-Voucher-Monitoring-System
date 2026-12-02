<?php

namespace App\Http\Controllers\Api\V1\Budgets;

use App\Domain\Budgets\Actions\SaveBudget;
use App\Domain\Budgets\Queries\BudgetBoard;
use App\Domain\Budgets\Support\FiscalYear;
use App\Http\Controllers\Controller;
use App\Http\Requests\Budgets\SaveBudgetRequest;
use App\Models\BudgetChangeRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The Accounting Officer's Budgets (2026-11-27; Framer AwnFnuBYJ overview, kpJmhDxKE department, MGf9CXv2s edit).
 * Company = X-Company-ID (role:accounting_officer + company). Since 2026-11-29 an officer sees and proposes only for
 * the departments they're a member of; another department / company = 404. Nothing applies at once: every new budget
 * and every change is a proposal for a Supervisor (202).
 *   GET    /officer/budgets?year=                  overview (my departments)
 *   GET    /officer/budgets/departments/{id}?year= one of my departments
 *   POST   /officer/budgets                        propose a new budget (202)
 *   PATCH  /officer/budgets/{id}                   propose a change (202)
 *   PATCH  /officer/budgets/requests/{id}          update a waiting proposal
 *   DELETE /officer/budgets/requests/{id}          cancel a waiting proposal
 */
class BudgetController extends Controller
{
    public function __construct(private SaveBudget $save) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->board($request)->overview($this->year($request))]);
    }

    public function department(Request $request, int $department): JsonResponse
    {
        return response()->json(['data' => $this->board($request)->department($department, $this->year($request))]);
    }

    public function store(SaveBudgetRequest $request): JsonResponse
    {
        $r = $this->save->propose($request->validated(), $request->user(), $request->attributes->get('company'), $request->ip());

        return response()->json(['data' => $this->proposal($r)], 202);
    }

    public function update(SaveBudgetRequest $request, int $budget): JsonResponse
    {
        $r = $this->save->change($budget, $request->validated(), $request->user(), $request->attributes->get('company'), $request->ip());

        return response()->json(['data' => $this->proposal($r)], 202);
    }

    public function reviseRequest(SaveBudgetRequest $request, int $changeRequest): JsonResponse
    {
        $r = $this->save->revise($changeRequest, $request->validated(), $request->user(), $request->attributes->get('company'), $request->ip());

        return response()->json(['data' => $this->proposal($r)]);
    }

    private function proposal(BudgetChangeRequest $r): array
    {
        return [
            'applied' => false, // a Supervisor decides (2026-11-29)
            'request_id' => $r->id, 'kind' => $r->kind, 'department_id' => $r->department_id, 'fiscal_year' => $r->fiscal_year,
            'requested_budget' => (string) $r->requested_budget, 'requested_alert_pct' => (float) $r->requested_alert_pct,
        ];
    }

    public function cancelRequest(Request $request, int $changeRequest): JsonResponse
    {
        $this->save->cancelRequest($changeRequest, $request->user(), $request->attributes->get('company'), $request->ip());

        return response()->json(['data' => ['cancelled' => true]]);
    }

    private function board(Request $request): BudgetBoard
    {
        return new BudgetBoard($request->attributes->get('company'), $request->user());
    }

    /** ?year= when it's a sensible fiscal year, else the current one. */
    private function year(Request $request): int
    {
        $current = FiscalYear::current($request->attributes->get('company'));
        $year = filter_var($request->query('year'), FILTER_VALIDATE_INT);

        return $year !== false && $year >= 2000 && $year <= $current + 5 ? $year : $current;
    }
}
