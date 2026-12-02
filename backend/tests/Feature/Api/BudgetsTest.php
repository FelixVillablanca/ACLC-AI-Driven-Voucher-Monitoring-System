<?php

namespace Tests\Feature\Api;

use App\Models\BudgetAllocation;
use App\Models\Company;
use App\Models\Department;
use App\Models\PayeeType;
use App\Models\User;
use App\Models\VoucherCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Phase 4 budgets (2026-11-27): yearly department budgets (Framer AwnFnuBYJ overview, kpJmhDxKE department,
 * MGf9CXv2s edit allocation). Since 2026-11-29 (departments = officer teams) EVERY new budget and every change is a
 * proposal by one of the department's officers that only takes effect when a Supervisor approves it; members may
 * update or cancel a waiting proposal; officers see only their departments. Final approval uses the budget (+ alert),
 * and the tenancy / role / race rules.
 * Run:  php artisan test --filter=BudgetsTest
 */
class BudgetsTest extends TestCase
{
    use RefreshDatabase;

    private Company $apex;

    private Company $north;

    private User $clerk;

    private User $officer;

    private User $supervisor;

    private Department $it;

    private int $category;

    private int $payeeType;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->apex = Company::factory()->create(['name' => 'Apex Holdings Inc.', 'fiscal_year_start' => null]);
        $this->north = Company::factory()->create(['name' => 'Northfield']);
        $this->clerk = User::factory()->create(['first_name' => 'Juan', 'last_name' => 'Dela Cruz', 'company_id' => $this->apex->id]);
        $this->officer = User::factory()->officer()->create(['first_name' => 'Maria', 'last_name' => 'Santos', 'company_id' => $this->apex->id]);
        $this->supervisor = User::factory()->supervisor()->create(['first_name' => 'Ana', 'last_name' => 'Reyes', 'company_id' => $this->apex->id]);
        foreach ([$this->clerk, $this->officer, $this->supervisor] as $u) {
            $u->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        }
        // Maria heads IT: only the head proposes its budget (user decision 2026-11-29)
        $this->it = Department::factory()->for($this->apex)->create(['name' => 'IT & Systems', 'head_user_id' => $this->officer->id]);
        $this->category = VoucherCategory::create(['company_id' => $this->apex->id, 'name' => 'IT equipment'])->id;
        $this->payeeType = PayeeType::create(['company_id' => $this->apex->id, 'name' => 'Supplier'])->id;
        $this->onTeam($this->officer, $this->it); // departments are officer teams (2026-11-29)
    }

    private function api(string $method, string $uri, array $data = [], ?User $as = null, ?int $company = null)
    {
        return $this->actingAs($as ?? $this->officer)->json($method, '/api/v1'.$uri, $data, ['X-Company-ID' => (string) ($company ?? $this->apex->id)]);
    }

    /** An officer of IT proposes a new budget: the id of the waiting proposal (nothing is allocated yet). */
    private function propose(string $amount = '1000000.00', int $alert = 90): int
    {
        return $this->api('POST', '/officer/budgets', [
            'department_id' => $this->it->id, 'fiscal_year' => now()->year, 'total_budget' => $amount, 'alert_threshold_pct' => $alert,
            'reason' => 'Plan for the year',
        ])->assertStatus(202)->assertJsonPath('data.applied', false)->assertJsonPath('data.kind', 'allocate')->json('data.request_id');
    }

    /** Proposed and approved by the Supervisor: the new allocation's id. */
    private function allocate(string $amount = '1000000.00', int $alert = 90): int
    {
        $request = $this->propose($amount, $alert);
        $this->api('POST', "/supervisor/budgets/requests/{$request}/approve", [], $this->supervisor)->assertOk();

        return (int) DB::table('budget_change_requests')->where('id', $request)->value('budget_allocation_id');
    }

    /** Propose a change to an existing budget and let the Supervisor approve it as asked. */
    private function changeApproved(int $id, string $total, int $alert, string $wasTotal, int $wasAlert): void
    {
        $request = $this->api('PATCH', "/officer/budgets/{$id}", ['total_budget' => $total, 'alert_threshold_pct' => $alert, 'reason' => 'Top-up',
            'was_total' => $wasTotal, 'was_alert_pct' => $wasAlert])->assertStatus(202)->json('data.request_id');
        $this->api('POST', "/supervisor/budgets/requests/{$request}/approve", [], $this->supervisor)->assertOk();
    }

    /** A clerk's submitted voucher for $amount in IT. */
    private function submitted(string $amount): int
    {
        $id = $this->api('POST', '/vouchers', [
            'category_id' => $this->category, 'payment_method' => 'cash', 'payee_name' => 'Dell Philippines',
            'payee_type_id' => $this->payeeType, 'department_id' => $this->it->id, 'description' => 'Laptops',
            'line_items' => [['description' => 'Laptop', 'quantity' => '1', 'unit_price' => $amount]],
        ], $this->clerk)->assertCreated()->json('data.id');
        $this->api('POST', "/vouchers/{$id}/submit", [], $this->clerk)->assertOk();

        return $id;
    }

    public function test_the_overview_shows_approved_spending_no_budget_covers(): void
    {
        // two final approvals in IT (no budget yet) and one with no department
        foreach (['12000.00', '3000.00', '500.00'] as $amount) {
            $id = $this->submitted($amount);
            $this->api('POST', "/officer/vouchers/{$id}/approve")->assertOk();
            $this->api('POST', "/supervisor/vouchers/{$id}/approve", ['remarks' => 'OK'], $this->supervisor)->assertOk();
        }
        DB::table('vouchers')->where('amount', '500.00')->update(['department_id' => null]);
        $this->submitted('9999.00'); // still in review: not counted

        $this->api('GET', '/supervisor/budgets', [], $this->supervisor)->assertOk()
            ->assertJsonPath('data.unbudgeted.amount', '15500.00')
            ->assertJsonPath('data.unbudgeted.count', 3)
            ->assertJsonPath('data.unbudgeted.departments.0.name', 'IT & Systems')
            ->assertJsonPath('data.unbudgeted.departments.0.amount', '15000.00')
            ->assertJsonPath('data.unbudgeted.no_department', ['amount' => '500.00', 'count' => 1]);

        // once IT has a budget, its spending is covered (and counted as used)
        $this->allocate('100000.00');
        $this->api('GET', '/supervisor/budgets', [], $this->supervisor)
            ->assertJsonPath('data.unbudgeted.amount', '500.00')
            ->assertJsonPath('data.unbudgeted.departments', [])
            ->assertJsonPath('data.summary.used', '15000.00');
    }

    public function test_a_new_budget_is_only_a_proposal_until_a_supervisor_approves_it(): void
    {
        $request = $this->propose('1500000', 90);

        $this->assertDatabaseCount('budget_allocations', 0); // nothing allocated yet
        $this->assertDatabaseHas('budget_change_requests', ['id' => $request, 'kind' => 'allocate', 'department_id' => $this->it->id,
            'budget_allocation_id' => null, 'requested_budget' => '1500000.00', 'status' => 'pending']);
        $this->assertDatabaseHas('notifications', ['recipient_id' => $this->supervisor->id, 'type' => 'budget_change', 'title' => 'New budget proposal: IT & Systems']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'budget_proposed', 'table_name' => 'budget_change_requests', 'record_id' => $request, 'department_id' => $this->it->id]);
        $this->api('GET', '/officer/budgets')->assertJsonPath('data.rows.0.budget', null)
            ->assertJsonPath('data.rows.0.proposal.kind', 'allocate')
            ->assertJsonPath('data.rows.0.proposal.can_edit', true)
            ->assertJsonPath('data.can_allocate', false) // one waiting proposal per department + year
            ->assertJsonPath('data.every_budget_needs_approval', true);
        $this->api('GET', '/supervisor/budgets', [], $this->supervisor)
            ->assertJsonPath('data.requests.0.kind', 'allocate')->assertJsonPath('data.requests.0.change', '1500000.00')
            ->assertJsonPath('data.requests.0.budget_id', null);

        $this->api('POST', "/supervisor/budgets/requests/{$request}/approve", [], $this->supervisor)->assertOk();
        $id = (int) DB::table('budget_change_requests')->where('id', $request)->value('budget_allocation_id');

        $this->assertDatabaseHas('budget_allocations', ['id' => $id, 'fiscal_month' => null, 'total_budget' => '1500000.00', 'used_amount' => '0.00',
            'created_by' => $this->officer->id, 'updated_by' => $this->supervisor->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'budget_allocated', 'table_name' => 'budget_allocations', 'record_id' => $id, 'user_id' => $this->supervisor->id]);
        $this->assertDatabaseHas('notifications', ['recipient_id' => $this->officer->id, 'title' => 'Budget approved: IT & Systems']);

        $this->api('GET', '/officer/budgets')->assertOk()
            ->assertJsonPath('data.fiscal_year', now()->year)
            ->assertJsonPath('data.label', 'FY '.now()->year)
            ->assertJsonPath('data.summary.total_allocated', '1500000.00')
            ->assertJsonPath('data.summary.departments', 1)
            ->assertJsonPath('data.rows.0.department.name', 'IT & Systems')
            ->assertJsonPath('data.rows.0.budget.alert_pct', 90)
            ->assertJsonPath('data.rows.0.proposal', null)
            ->assertJsonMissingPath('data.signoff_above');

        $this->api('GET', "/officer/budgets/departments/{$this->it->id}")->assertOk()
            ->assertJsonPath('data.department.head', 'Maria Santos')
            ->assertJsonPath('data.budget.remaining', '1500000.00')
            ->assertJsonCount(12, 'data.monthly')
            ->assertJsonPath('data.history.0.action', 'budget_allocated')
            ->assertJsonPath('data.history.1.action', 'budget_proposed'); // the proposal's history follows the budget
    }

    public function test_allocate_validates_and_refuses_a_second_budget(): void
    {
        $this->api('POST', '/officer/budgets', ['department_id' => $this->it->id, 'fiscal_year' => now()->year, 'total_budget' => '10.555', 'alert_threshold_pct' => 30])
            ->assertStatus(422)->assertJsonValidationErrors(['total_budget', 'alert_threshold_pct', 'reason']); // a reason is always needed
        $this->api('POST', '/officer/budgets', ['department_id' => $this->it->id, 'fiscal_year' => now()->year + 4, 'total_budget' => '1000', 'alert_threshold_pct' => 80, 'reason' => 'Next plan'])
            ->assertStatus(422)->assertJsonValidationErrors(['fiscal_year']);
        $this->propose();
        $this->api('POST', '/officer/budgets', ['department_id' => $this->it->id, 'fiscal_year' => now()->year, 'total_budget' => '5000', 'alert_threshold_pct' => 80, 'reason' => 'Second try'])
            ->assertStatus(409)->assertJsonPath('code', 'BUDGET_REQUEST_PENDING');
        DB::table('budget_change_requests')->delete();
        $this->allocate();
        $this->api('POST', '/officer/budgets', ['department_id' => $this->it->id, 'fiscal_year' => now()->year, 'total_budget' => '5000', 'alert_threshold_pct' => 80, 'reason' => 'Second try'])
            ->assertStatus(409)->assertJsonPath('code', 'BUDGET_EXISTS');
    }

    public function test_every_change_waits_and_only_the_head_can_update_or_cancel_it(): void
    {
        $id = $this->allocate('1500000.00');
        $stamp = ['was_total' => '1500000.00', 'was_alert_pct' => 90];

        // even a small change is only a proposal now (the ₱250,000 sign-off amount is gone)
        $this->api('PATCH', "/officer/budgets/{$id}", ['total_budget' => '1500100', 'alert_threshold_pct' => 85, 'reason' => 'Laptop refresh'] + $stamp)
            ->assertStatus(202)->assertJsonPath('data.applied', false)->assertJsonPath('data.kind', 'change');
        $this->assertDatabaseHas('budget_allocations', ['id' => $id, 'total_budget' => '1500000.00', 'alert_threshold_pct' => '90.00']); // not applied
        $request = DB::table('budget_change_requests')->where('status', 'pending')->value('id');

        // only one waiting proposal at a time
        $this->api('PATCH', "/officer/budgets/{$id}", ['total_budget' => '1610000', 'alert_threshold_pct' => 85, 'reason' => 'Small fix'] + $stamp)
            ->assertStatus(409)->assertJsonPath('code', 'BUDGET_REQUEST_PENDING');

        // another member of IT sees it but can't update or cancel it: only the head (2026-11-29)
        $colleague = User::factory()->officer()->create(['first_name' => 'Rex', 'company_id' => $this->apex->id]);
        $colleague->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        $this->onTeam($colleague, $this->it);
        $this->api('PATCH', "/officer/budgets/requests/{$request}", ['total_budget' => '1600000', 'alert_threshold_pct' => 85, 'reason' => 'Plus the new printers',
            'was_requested' => '1500100.00', 'was_alert_pct' => 85], $colleague)->assertForbidden()->assertJsonPath('code', 'HEAD_ONLY');
        $this->api('DELETE', "/officer/budgets/requests/{$request}", [], $colleague)->assertForbidden()->assertJsonPath('code', 'HEAD_ONLY');

        // the head updates it (and a stale form is refused)
        $this->api('PATCH', "/officer/budgets/requests/{$request}", ['total_budget' => '1600000', 'alert_threshold_pct' => 85, 'reason' => 'Plus the new printers',
            'was_requested' => '1500100.00', 'was_alert_pct' => 85])->assertOk()->assertJsonPath('data.requested_budget', '1600000.00');
        $this->assertDatabaseHas('audit_logs', ['action' => 'budget_proposal_updated', 'user_id' => $this->officer->id]);
        $this->api('PATCH', "/officer/budgets/requests/{$request}", ['total_budget' => '1700000', 'alert_threshold_pct' => 85, 'reason' => 'Even more',
            'was_requested' => '1500100.00', 'was_alert_pct' => 85])->assertStatus(409)->assertJsonPath('code', 'PROPOSAL_CHANGED');

        // an officer who isn't on the IT team can't see, change or cancel it
        $stranger = User::factory()->officer()->create(['company_id' => $this->apex->id]);
        $stranger->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        $this->api('DELETE', "/officer/budgets/requests/{$request}", [], $stranger)->assertNotFound();
        $this->api('PATCH', "/officer/budgets/requests/{$request}", ['total_budget' => '1', 'alert_threshold_pct' => 85, 'reason' => 'Not mine',
            'was_requested' => '1600000.00', 'was_alert_pct' => 85], $stranger)->assertNotFound();
        $this->api('PATCH', "/officer/budgets/{$id}", ['total_budget' => '1', 'alert_threshold_pct' => 85, 'reason' => 'Not mine'] + $stamp, $stranger)->assertNotFound();

        // the head cancels it
        $this->api('DELETE', "/officer/budgets/requests/{$request}")->assertOk();
        $this->api('DELETE', "/officer/budgets/requests/{$request}")->assertStatus(409)->assertJsonPath('code', 'REQUEST_ALREADY_DECIDED');
        $this->assertDatabaseHas('budget_change_requests', ['id' => $request, 'status' => 'cancelled']);
        $this->assertDatabaseHas('budget_allocations', ['id' => $id, 'total_budget' => '1500000.00']);
    }

    public function test_members_who_are_not_the_head_only_see_the_budget(): void
    {
        $id = $this->allocate('1000000.00');
        $rex = User::factory()->officer()->create(['first_name' => 'Rex', 'last_name' => 'Cruz', 'company_id' => $this->apex->id]);
        $rex->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        $this->onTeam($rex, $this->it);

        // Rex sees the budget and the monthly spend, without the buttons, and is told who can change it
        $this->api('GET', '/officer/budgets', [], $rex)->assertOk()
            ->assertJsonPath('data.rows.0.budget.total', '1000000.00')
            ->assertJsonPath('data.rows.0.can_propose', false)
            ->assertJsonPath('data.rows.0.head', 'Maria Santos')
            ->assertJsonPath('data.rows.0.propose_note', 'Only the department head (Maria Santos) can propose or change this budget.')
            ->assertJsonPath('data.heads_count', 0);
        $this->api('GET', "/officer/budgets/departments/{$this->it->id}", [], $rex)->assertOk()
            ->assertJsonPath('data.can_propose', false)->assertJsonCount(12, 'data.monthly');
        $this->api('GET', '/officer/budgets')->assertJsonPath('data.rows.0.can_propose', true)->assertJsonPath('data.rows.0.propose_note', null)
            ->assertJsonPath('data.heads_count', 1);

        // ... and can't propose a change or set the alert %
        $this->api('PATCH', "/officer/budgets/{$id}", ['total_budget' => '1000000', 'alert_threshold_pct' => 70, 'reason' => 'Earlier warning',
            'was_total' => '1000000.00', 'was_alert_pct' => 90], $rex)
            ->assertForbidden()->assertJsonPath('message', 'Only the head of IT & Systems (Maria Santos) can propose or change its budget. You can still see it.');

        // a department with no head: nobody proposes
        $hr = Department::factory()->for($this->apex)->create(['name' => 'HR', 'head_user_id' => null]);
        $this->onTeam($rex, $hr);
        $this->api('POST', '/officer/budgets', ['department_id' => $hr->id, 'fiscal_year' => now()->year, 'total_budget' => '100000', 'alert_threshold_pct' => 80,
            'reason' => 'Plan for the year'], $rex)->assertForbidden()->assertJsonPath('code', 'NO_DEPARTMENT_HEAD');
        $this->api('GET', "/officer/budgets/departments/{$hr->id}", [], $rex)
            ->assertJsonPath('data.propose_note', 'This department has no head yet, so nobody can propose its budget. Ask your Admin to choose one.');

        // the Admin makes Rex the head of IT: now he can (Maria can't any more)
        $this->it->update(['head_user_id' => $rex->id]);
        $this->api('PATCH', "/officer/budgets/{$id}", ['total_budget' => '1000000', 'alert_threshold_pct' => 70, 'reason' => 'Earlier warning',
            'was_total' => '1000000.00', 'was_alert_pct' => 90], $rex)->assertStatus(202);
    }

    public function test_officers_see_and_propose_only_for_their_departments(): void
    {
        $hr = Department::factory()->for($this->apex)->create(['name' => 'HR']);

        $this->api('GET', '/officer/budgets')->assertOk()->assertJsonCount(1, 'data.rows')->assertJsonPath('data.rows.0.department.name', 'IT & Systems')
            ->assertJsonPath('data.my_departments', 1);
        $this->api('GET', "/officer/budgets/departments/{$hr->id}")->assertNotFound();
        $this->api('POST', '/officer/budgets', ['department_id' => $hr->id, 'fiscal_year' => now()->year, 'total_budget' => '1000', 'alert_threshold_pct' => 80, 'reason' => 'Not my team'])
            ->assertNotFound();

        // the Supervisor sees every department, but proposes nothing
        $this->api('GET', '/supervisor/budgets', [], $this->supervisor)->assertJsonCount(2, 'data.rows')
            ->assertJsonPath('data.rows.0.can_propose', false)->assertJsonPath('data.my_departments', null);
    }

    public function test_edit_needs_a_reason_and_a_change(): void
    {
        $id = $this->allocate('1000000.00', 90);
        $stamp = ['was_total' => '1000000.00', 'was_alert_pct' => 90];

        $this->api('PATCH', "/officer/budgets/{$id}", ['total_budget' => '1000000', 'alert_threshold_pct' => 90] + $stamp)
            ->assertStatus(422)->assertJsonValidationErrors(['reason']);
        $this->api('PATCH', "/officer/budgets/{$id}", ['total_budget' => '1000000', 'alert_threshold_pct' => 90, 'reason' => 'No change'] + $stamp)
            ->assertStatus(409)->assertJsonPath('code', 'NOTHING_CHANGED');
    }

    public function test_final_approval_uses_the_budget_and_alerts_once(): void
    {
        $id = $this->allocate('100000.00', 80);
        $first = $this->submitted('45000.00');
        $second = $this->submitted('40000.00');

        $this->api('POST', "/officer/vouchers/{$first}/approve")->assertOk();
        $this->api('POST', "/supervisor/vouchers/{$first}/approve", [], $this->supervisor)->assertOk(); // the final approval (every voucher, 2026-11-28)
        $this->assertDatabaseHas('budget_allocations', ['id' => $id, 'used_amount' => '45000.00', 'alert_sent_at' => null]);

        $this->api('POST', "/officer/vouchers/{$second}/approve")->assertOk();
        $this->api('POST', "/supervisor/vouchers/{$second}/approve", [], $this->supervisor)->assertOk(); // the final approval (every voucher, 2026-11-28) // 85% ≥ 80%
        $this->assertDatabaseHas('budget_allocations', ['id' => $id, 'used_amount' => '85000.00']);
        $this->assertNotNull(BudgetAllocation::find($id)->alert_sent_at);
        $this->assertSame(1, DB::table('notifications')->where('recipient_id', $this->officer->id)->where('type', 'budget_alert')->count());
        // the head is an officer on the team now (2026-11-29): one alert each, and none for the clerk
        $this->assertSame(0, DB::table('notifications')->where('recipient_id', $this->clerk->id)->where('type', 'budget_alert')->count());

        $this->api('GET', '/officer/summary')->assertOk()->assertJsonPath('data.budget_alerts', 1);
        $this->api('GET', "/officer/budgets/departments/{$this->it->id}")->assertOk()
            ->assertJsonPath('data.budget.over_alert', true)
            ->assertJsonPath('data.categories.0.name', 'IT equipment');

        // raising the budget (proposed, then approved) brings it under the alert again
        $this->changeApproved($id, '150000', 80, '100000.00', 80);
        $this->assertNull(BudgetAllocation::find($id)->alert_sent_at);
    }

    public function test_step2_voucher_does_not_use_the_budget_yet(): void
    {
        $id = $this->allocate('1000000.00');
        $big = $this->submitted('60000.00'); // ≥ ₱50,000 → Supervisor

        $this->api('POST', "/officer/vouchers/{$big}/approve")->assertOk();
        $this->assertDatabaseHas('budget_allocations', ['id' => $id, 'used_amount' => '0.00']);
    }

    public function test_a_new_budget_counts_what_was_already_approved(): void
    {
        $v = $this->submitted('20000.00');
        $this->api('POST', "/officer/vouchers/{$v}/approve")->assertOk();
        $this->api('POST', "/supervisor/vouchers/{$v}/approve", [], $this->supervisor)->assertOk(); // the final approval (every voucher, 2026-11-28)

        $id = $this->allocate('100000.00');
        $this->assertDatabaseHas('budget_allocations', ['id' => $id, 'used_amount' => '20000.00']);
    }

    public function test_tenancy_and_roles(): void
    {
        $this->getJson('/api/v1/officer/budgets')->assertUnauthorized();
        $id = $this->allocate();
        $northDept = Department::factory()->for($this->north)->create();

        $this->api('GET', '/officer/budgets', [], $this->clerk)->assertForbidden();
        $this->api('GET', "/officer/budgets/departments/{$northDept->id}")->assertNotFound();
        $this->api('POST', '/officer/budgets', ['department_id' => $northDept->id, 'fiscal_year' => now()->year, 'total_budget' => '1000', 'alert_threshold_pct' => 80, 'reason' => 'Other company'])
            ->assertStatus(422)->assertJsonValidationErrors(['department_id']);

        $outsider = User::factory()->officer()->create(['company_id' => $this->north->id]);
        $outsider->accessibleCompanies()->attach($this->north->id, ['granted_status' => 'accepted']);
        $this->api('PATCH', "/officer/budgets/{$id}", ['total_budget' => '1', 'alert_threshold_pct' => 80, 'reason' => 'Hacking', 'was_total' => '1', 'was_alert_pct' => 80], $outsider, $this->north->id)
            ->assertNotFound();
    }

    /** Framer adI8wBXHd + KHqkVA77a: the Supervisor approves (or declines) the departments' budget changes. */
    public function test_supervisor_signs_off_budget_changes(): void
    {
        $this->getJson('/api/v1/supervisor/budgets')->assertUnauthorized(); // before anyone signs in
        $id = $this->allocate('1000000.00', 90);
        $ask = fn (string $total, string $was) => $this->api('PATCH', "/officer/budgets/{$id}",
            ['total_budget' => $total, 'alert_threshold_pct' => 90, 'reason' => 'Year-end laptop refresh', 'was_total' => $was, 'was_alert_pct' => 90])
            ->assertStatus(202);
        $ask('1400000', '1000000.00');
        $request = DB::table('budget_change_requests')->where('status', 'pending')->value('id');

        $this->api('GET', '/supervisor/budgets', [], $this->officer)->assertForbidden();
        $this->api('GET', '/supervisor/summary', [], $this->supervisor)->assertOk()->assertJsonPath('data.budget_requests', 1);
        $this->api('GET', '/supervisor/dashboard', [], $this->supervisor)->assertOk()->assertJsonPath('data.signoffs.budget_top_ups', '400000.00');
        $this->api('GET', '/supervisor/budgets', [], $this->supervisor)->assertOk()
            ->assertJsonPath('data.summary.total_allocated', '1000000.00')
            ->assertJsonPath('data.requests.0.id', $request)
            ->assertJsonPath('data.requests.0.change', '400000.00')
            ->assertJsonPath('data.requests.0.requested_by', 'Maria Santos')
            ->assertJsonPath('data.requests_up_total', '400000.00');

        // more than asked, or not more than now: 422
        $this->api('POST', "/supervisor/budgets/requests/{$request}/approve", ['approved_budget' => '1500000'], $this->supervisor)
            ->assertStatus(422)->assertJsonValidationErrors(['approved_budget']);
        $this->api('POST', "/supervisor/budgets/requests/{$request}/approve", ['approved_budget' => '1000000'], $this->supervisor)
            ->assertStatus(422);
        // a smaller top-up is fine
        $this->api('POST', "/supervisor/budgets/requests/{$request}/approve", ['approved_budget' => '1,300,000.00', 'note' => 'From contingency. Revisit in January.'], $this->supervisor)
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertDatabaseHas('budget_allocations', ['id' => $id, 'total_budget' => '1300000.00', 'updated_by' => $this->supervisor->id]);
        $this->assertDatabaseHas('budget_change_requests', ['id' => $request, 'status' => 'approved', 'decided_by' => $this->supervisor->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'budget_change_approved', 'record_id' => $id]);
        $this->assertDatabaseHas('notifications', ['recipient_id' => $this->officer->id, 'type' => 'budget_change', 'title' => 'Budget change approved (a smaller amount): IT & Systems']);
        $this->assertDatabaseMissing('notifications', ['recipient_id' => $this->clerk->id, 'type' => 'budget_change']); // the team, not the head clerk
        $this->api('POST', "/supervisor/budgets/requests/{$request}/decline", ['note' => 'Too late'], $this->supervisor)
            ->assertStatus(409)->assertJsonPath('code', 'REQUEST_ALREADY_DECIDED');

        // decline needs a note; the budget stays
        $ask('1800000', '1300000.00');
        $second = DB::table('budget_change_requests')->where('status', 'pending')->value('id');
        $this->api('POST', "/supervisor/budgets/requests/{$second}/decline", [], $this->supervisor)->assertStatus(422)->assertJsonValidationErrors(['note']);
        $this->api('POST', "/supervisor/budgets/requests/{$second}/decline", ['note' => 'No approved plan on file.'], $this->supervisor)->assertOk();
        $this->assertDatabaseHas('budget_allocations', ['id' => $id, 'total_budget' => '1300000.00']);
        $this->assertDatabaseHas('budget_change_requests', ['id' => $second, 'status' => 'declined', 'decision_note' => 'No approved plan on file.']);

        // another company's Supervisor: 404
        $ask('1700000', '1300000.00');
        $third = DB::table('budget_change_requests')->where('status', 'pending')->value('id');
        $outsider = User::factory()->supervisor()->create(['company_id' => $this->north->id]);
        $outsider->accessibleCompanies()->attach($this->north->id, ['granted_status' => 'accepted']);
        $this->api('POST', "/supervisor/budgets/requests/{$third}/approve", [], $outsider, $this->north->id)->assertNotFound();
        // the budget moved since the request was made: 409
        DB::table('budget_allocations')->where('id', $id)->update(['total_budget' => '1350000.00']);
        $this->api('POST', "/supervisor/budgets/requests/{$third}/approve", [], $this->supervisor)->assertStatus(409)->assertJsonPath('code', 'BUDGET_CHANGED');
    }
}
