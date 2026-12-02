<?php

namespace Tests\Feature\Api;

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
 * Step 5 of "departments are officer teams" (2026-11-29): each department's own audit log (Activity page), read-only,
 * for the officers on its team. It shows everything about that department (vouchers, approvals, budget proposals, the
 * Admin's team changes) and nothing about other departments; anyone not on the team gets 404.
 *
 * Run:  php artisan test --filter=DepartmentActivityTest
 */
class DepartmentActivityTest extends TestCase
{
    use RefreshDatabase;

    private Company $apex;

    private User $admin;

    private User $clerk;

    private User $ivy;

    private User $hugo;

    private Department $it;

    private Department $hr;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->apex = Company::factory()->create(['name' => 'Apex Holdings Inc.']);
        $this->admin = User::factory()->admin()->create(['company_id' => $this->apex->id]);
        $this->it = Department::factory()->for($this->apex)->create(['name' => 'IT']);
        $this->hr = Department::factory()->for($this->apex)->create(['name' => 'HR']);
        $this->clerk = User::factory()->create(['company_id' => $this->apex->id]);
        $this->ivy = User::factory()->officer()->create(['first_name' => 'Ivy', 'company_id' => $this->apex->id]);
        $this->hugo = User::factory()->officer()->create(['first_name' => 'Hugo', 'company_id' => $this->apex->id]);
        foreach ([$this->clerk, $this->ivy, $this->hugo] as $u) {
            $u->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        }
        $this->onTeam($this->hugo, $this->hr);
    }

    private function api(string $method, string $uri, array $data = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->ivy)->json($method, '/api/v1'.$uri, $data, ['X-Company-ID' => (string) $this->apex->id]);
    }

    private function submitted(Department $department): int
    {
        $id = $this->api('POST', '/vouchers', [
            'category_id' => VoucherCategory::create(['company_id' => $this->apex->id, 'name' => 'Cat '.uniqid()])->id,
            'payment_method' => 'cash', 'payee_name' => 'Office Warehouse',
            'payee_type_id' => PayeeType::create(['company_id' => $this->apex->id, 'name' => 'Type '.uniqid()])->id,
            'department_id' => $department->id, 'description' => 'Supplies',
            'line_items' => [['description' => 'Paper', 'quantity' => '1', 'unit_price' => '1500.00']],
        ], $this->clerk)->assertCreated()->json('data.id');
        $this->api('POST', "/vouchers/{$id}/submit", [], $this->clerk)->assertOk();

        return $id;
    }

    public function test_members_see_everything_about_their_department_and_nothing_else(): void
    {
        // the Admin puts Ivy on the IT team: that's IT activity too
        $this->actingAs($this->admin)->postJson("/api/v1/admin/departments/{$this->it->id}/people", ['user_ids' => [$this->ivy->id]])->assertOk();
        $this->it->update(['head_user_id' => $this->ivy->id]); // only the head proposes the budget (2026-11-29)
        $it = $this->submitted($this->it);
        $this->submitted($this->hr);
        $this->api('POST', "/officer/vouchers/{$it}/approve")->assertOk();
        $this->api('POST', '/officer/budgets', ['department_id' => $this->it->id, 'fiscal_year' => now()->year, 'total_budget' => '50000',
            'alert_threshold_pct' => 80, 'reason' => 'Plan for the year'])->assertStatus(202);

        $this->api('GET', '/officer/departments')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'IT')->assertJsonPath('data.0.members', ['Ivy '.$this->ivy->last_name]);

        $res = $this->api('GET', "/officer/departments/{$this->it->id}/activity")->assertOk();
        $actions = collect($res->json('data'))->pluck('action.key')->all();
        $this->assertContains('department_members_added', $actions);
        $this->assertContains('voucher_submitted', $actions);
        $this->assertContains('voucher_approved', $actions);
        $this->assertContains('budget_proposed', $actions);
        $this->assertContains('voucher_created', $actions);
        $this->assertCount(5, $actions); // nothing from HR
        $res->assertJsonPath('meta.summary.decisions', 1);

        // one entry, with its tamper check; an HR entry isn't reachable through IT
        $entry = collect($res->json('data'))->firstWhere('action.key', 'voucher_approved')['id'];
        $this->api('GET', "/officer/departments/{$this->it->id}/activity/{$entry}")->assertOk()
            ->assertJsonPath('data.integrity', 'intact')->assertJsonPath('data.link.kind', 'voucher');
        $hrEntry = (int) DB::table('audit_logs')->where('department_id', $this->hr->id)->value('id');
        $this->api('GET', "/officer/departments/{$this->it->id}/activity/{$hrEntry}")->assertNotFound();

        $this->api('GET', "/officer/departments/{$this->it->id}/activity/export")->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    }

    public function test_only_the_departments_own_officers_can_open_it(): void
    {
        $this->submitted($this->hr);

        // Ivy isn't on HR; Hugo is
        $this->api('GET', "/officer/departments/{$this->hr->id}/activity")->assertNotFound();
        $this->api('GET', "/officer/departments/{$this->hr->id}/activity/export")->assertNotFound();
        $this->api('GET', "/officer/departments/{$this->hr->id}/activity", [], $this->hugo)->assertOk()->assertJsonPath('meta.total', 2); // created + submitted

        // another company's department, and other roles
        $theirs = Department::factory()->for(Company::factory()->create())->create();
        $this->api('GET', "/officer/departments/{$theirs->id}/activity", [], $this->hugo)->assertNotFound();
        $this->api('GET', "/officer/departments/{$this->hr->id}/activity", [], $this->clerk)->assertForbidden();
        $this->api('GET', '/officer/departments', [])->assertOk()->assertJsonCount(0, 'data');
    }
}
