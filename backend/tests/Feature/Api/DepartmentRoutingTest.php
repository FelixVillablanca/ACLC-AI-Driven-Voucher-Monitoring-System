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
 * Step 2 of "departments are officer teams" (user decisions 2026-11-29): a submitted voucher goes ONLY to its
 * department's officers. Only they see it in the queue / Flagged, get the notices, and may open, approve, return or
 * reject it (anyone else: 404, like another company's). One officer may be on several teams. The Supervisor still
 * sees the whole company. Old vouchers with no department stay visible to every officer.
 *
 * Run:  php artisan test --filter=DepartmentRoutingTest
 */
class DepartmentRoutingTest extends TestCase
{
    use RefreshDatabase;

    private Company $apex;

    private User $clerk;

    private User $itOfficer;

    private User $hrOfficer;

    private User $supervisor;

    private Department $it;

    private Department $hr;

    private int $category;

    private int $payeeType;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->apex = Company::factory()->create(['name' => 'Apex Holdings Inc.']);
        $this->it = Department::factory()->for($this->apex)->create(['name' => 'IT']);
        $this->hr = Department::factory()->for($this->apex)->create(['name' => 'HR']);
        $this->clerk = User::factory()->create(['first_name' => 'Juan', 'company_id' => $this->apex->id]);
        $this->itOfficer = User::factory()->officer()->create(['first_name' => 'Ivy', 'company_id' => $this->apex->id]);
        $this->hrOfficer = User::factory()->officer()->create(['first_name' => 'Hugo', 'company_id' => $this->apex->id]);
        $this->supervisor = User::factory()->supervisor()->create(['company_id' => $this->apex->id]);
        foreach ([$this->clerk, $this->itOfficer, $this->hrOfficer, $this->supervisor] as $u) {
            $u->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        }
        $this->onTeam($this->itOfficer, $this->it);
        $this->onTeam($this->hrOfficer, $this->hr);
        $this->category = VoucherCategory::create(['company_id' => $this->apex->id, 'name' => 'Supplies'])->id;
        $this->payeeType = PayeeType::create(['company_id' => $this->apex->id, 'name' => 'Supplier'])->id;
    }

    private function api(string $method, string $uri, array $data = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->itOfficer)->json($method, '/api/v1'.$uri, $data, ['X-Company-ID' => (string) $this->apex->id]);
    }

    private function submitted(Department $department, string $amount = '1500.00'): int
    {
        $id = $this->api('POST', '/vouchers', [
            'category_id' => $this->category, 'payment_method' => 'cash', 'payee_name' => 'Office Warehouse',
            'payee_type_id' => $this->payeeType, 'department_id' => $department->id, 'description' => 'Supplies',
            'line_items' => [['description' => 'Paper', 'quantity' => '1', 'unit_price' => $amount]],
        ], $this->clerk)->assertCreated()->json('data.id');
        $this->api('POST', "/vouchers/{$id}/submit", [], $this->clerk)->assertOk();

        return $id;
    }

    public function test_a_voucher_goes_only_to_its_departments_officers(): void
    {
        $itVoucher = $this->submitted($this->it);
        $hrVoucher = $this->submitted($this->hr);

        $this->assertDatabaseHas('notifications', ['recipient_id' => $this->itOfficer->id, 'voucher_id' => $itVoucher, 'type' => 'voucher_pending']);
        $this->assertDatabaseMissing('notifications', ['recipient_id' => $this->itOfficer->id, 'voucher_id' => $hrVoucher]);
        $this->assertDatabaseHas('notifications', ['recipient_id' => $this->hrOfficer->id, 'voucher_id' => $hrVoucher]);

        $this->api('GET', '/officer/queue')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $itVoucher)
            ->assertJsonPath('meta.counts.all', 1);
        $this->api('GET', '/officer/summary')->assertJsonPath('data.queue.total', 1)->assertJsonPath('data.departments', ['IT']);
        $this->api('GET', '/officer/review-options')->assertJsonCount(1, 'data.departments')->assertJsonPath('data.departments.0.name', 'IT');
        $this->api('GET', '/officer/queue', [], $this->hrOfficer)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $hrVoucher);
        // the dashboard counts the officer's departments only (step 4)
        $this->api('GET', '/officer/dashboard')->assertOk()->assertJsonPath('data.queue.total', 1)->assertJsonPath('data.queue.total_amount', '1500.00')
            ->assertJsonCount(1, 'data.top');

        // the Supervisor still works for the whole company
        $this->api('POST', "/officer/vouchers/{$itVoucher}/approve", [], $this->itOfficer)->assertOk();
        $this->api('POST', "/officer/vouchers/{$hrVoucher}/approve", [], $this->hrOfficer)->assertOk();
        $this->api('GET', '/supervisor/queue', [], $this->supervisor)->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_another_departments_voucher_is_404_for_every_officer_action(): void
    {
        $hrVoucher = $this->submitted($this->hr);

        $this->api('GET', "/officer/vouchers/{$hrVoucher}")->assertNotFound();
        $this->api('GET', "/officer/vouchers/{$hrVoucher}/pdf")->assertNotFound();
        $this->api('GET', "/officer/vouchers/{$hrVoucher}/investigation")->assertNotFound();
        $this->api('POST', "/officer/vouchers/{$hrVoucher}/approve")->assertNotFound();
        $this->api('POST', "/officer/vouchers/{$hrVoucher}/return", ['needs_changes' => ['payee'], 'remarks' => 'Wrong payee'])->assertNotFound();
        $this->api('POST', "/officer/vouchers/{$hrVoucher}/reject", ['reason' => 'duplicate', 'remarks' => 'Duplicate'])->assertNotFound();
        $this->api('POST', "/officer/vouchers/{$hrVoucher}/normal")->assertNotFound();
        $this->api('POST', '/officer/vouchers/bulk-approve', ['ids' => [$hrVoucher]])->assertStatus(409)->assertJsonPath('code', 'BULK_NOT_ALLOWED');

        $this->assertDatabaseHas('vouchers', ['id' => $hrVoucher, 'status' => 'pending']);
        $this->assertDatabaseCount('voucher_approvals', 0);
    }

    public function test_an_officer_on_two_teams_reviews_both_and_leaving_a_team_takes_its_vouchers_away(): void
    {
        $this->onTeam($this->itOfficer, $this->hr);
        $itVoucher = $this->submitted($this->it);
        $hrVoucher = $this->submitted($this->hr);

        $this->api('GET', '/officer/queue')->assertJsonCount(2, 'data');
        $this->api('GET', '/officer/summary')->assertJsonPath('data.queue.total', 2);

        // the Admin takes Ivy off HR: the HR voucher leaves her queue straight away (cached counts cleared too)
        $admin = User::factory()->admin()->create(['company_id' => $this->apex->id]);
        $this->actingAs($admin)->deleteJson("/api/v1/admin/departments/{$this->hr->id}/people/{$this->itOfficer->id}")->assertOk();

        $this->api('GET', '/officer/queue')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $itVoucher);
        $this->api('GET', '/officer/summary')->assertJsonPath('data.queue.total', 1);
        $this->api('GET', "/officer/vouchers/{$hrVoucher}")->assertNotFound();
    }

    public function test_submit_is_refused_while_the_department_has_no_active_officer(): void
    {
        $legal = Department::factory()->for($this->apex)->create(['name' => 'Legal']);
        $inactive = User::factory()->officer()->inactive()->create(['company_id' => $this->apex->id]);
        $inactive->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        $this->onTeam($inactive, $legal); // a deactivated officer can't review

        $id = $this->api('POST', '/vouchers', [
            'category_id' => $this->category, 'payment_method' => 'cash', 'payee_name' => 'Law Firm', 'payee_type_id' => $this->payeeType,
            'department_id' => $legal->id, 'description' => 'Retainer', 'line_items' => [['description' => 'Fee', 'quantity' => '1', 'unit_price' => '900.00']],
        ], $this->clerk)->json('data.id');

        $this->api('POST', "/vouchers/{$id}/submit", [], $this->clerk)
            ->assertUnprocessable()->assertJsonValidationErrors(['department_id']);
        $this->assertDatabaseHas('vouchers', ['id' => $id, 'status' => 'draft']);
        $this->assertDatabaseCount('notifications', 0);

        // the Admin sees it on the dashboard and in the Departments view
        $admin = User::factory()->admin()->create(['company_id' => $this->apex->id]);
        $this->actingAs($admin)->getJson('/api/v1/admin/dashboard')
            ->assertJsonFragment(['type' => 'departments_without_officers', 'count' => 1, 'names' => ['Legal']]);
        $this->actingAs($admin)->getJson('/api/v1/admin/departments?filter[view]=no_officers')
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Legal');
    }

    public function test_flagged_list_and_notice_are_for_the_department_only(): void
    {
        $hrVoucher = $this->submitted($this->hr);
        DB::table('vouchers')->where('id', $hrVoucher)->update(['ai_anomaly_flag' => 1, 'ai_anomaly_score' => 0.8, 'ai_checked_at' => now()]);

        $this->api('GET', '/officer/flagged')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.stats.waiting', 0);
        $this->api('GET', '/officer/flagged', [], $this->hrOfficer)->assertJsonCount(1, 'data')->assertJsonPath('meta.stats.waiting', 1);
    }

    public function test_an_old_voucher_without_a_department_stays_visible_to_every_officer(): void
    {
        $id = $this->submitted($this->it);
        DB::table('vouchers')->where('id', $id)->update(['department_id' => null]); // submitted before a department was required

        $this->api('GET', '/officer/queue', [], $this->hrOfficer)->assertJsonCount(1, 'data');
        $this->api('GET', "/officer/vouchers/{$id}", [], $this->hrOfficer)->assertOk();
    }
}
