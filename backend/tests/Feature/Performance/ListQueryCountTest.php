<?php

namespace Tests\Feature\Performance;

use App\Domain\Audit\AuditTrail;
use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use App\Models\VoucherCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 7 Step 2 (2026-11-30): the N+1 guard for list pages. An "N+1" = a page that runs one extra query per
 * row: fine with 3 rows, slow with 3,000. Each page is opened with a few rows and then with many more; the
 * number of database queries must stay the same (a few extra are allowed for things like "page 2 exists").
 * Every role's main lists are covered. Add new list pages to PAGES.
 *
 * Run:  php artisan test --filter=ListQueryCountTest
 */
class ListQueryCountTest extends TestCase
{
    use RefreshDatabase;

    /** The same page may run at most this many more queries with 4× the rows (never one per row). */
    private const SLACK = 2;

    /** [role, address] */
    private const PAGES = [
        ['clerk', '/vouchers'],
        ['clerk', '/vouchers?filter[view]=returned'],
        ['clerk', '/clerk/dashboard'],
        ['clerk', '/payees'],
        ['clerk', '/notifications'],
        ['clerk', '/cheques'],
        ['officer', '/officer/queue'],
        ['officer', '/officer/flagged'],
        ['officer', '/officer/reviews'],
        ['officer', '/officer/dashboard'],
        ['officer', '/officer/summary'],
        ['officer', '/officer/budgets'],
        ['officer', '/officer/reports'],
        ['supervisor', '/supervisor/queue'],
        ['supervisor', '/supervisor/flagged'],
        ['supervisor', '/supervisor/reviews'],
        ['supervisor', '/supervisor/dashboard'],
        ['supervisor', '/supervisor/audit'],
        ['supervisor', '/supervisor/budgets'],
        ['supervisor', '/supervisor/cheques/to-issue'],
        ['admin', '/admin/users'],
        ['admin', '/admin/departments'],
        ['admin', '/admin/company-access'],
        ['admin', '/admin/audit-logs'],
        ['admin', '/admin/dashboard'],
        ['admin', '/admin/catalog'],
        ['super', '/superadmin/admins'],
        ['super', '/superadmin/companies'],
        ['super', '/superadmin/audit-logs'],
        ['super', '/superadmin/dashboard'],
    ];

    private Company $apex;

    private Department $finance;

    /** @var array<string, User> */
    private array $as = [];

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->apex = Company::factory()->create(['name' => 'Apex']);
        $this->finance = Department::factory()->for($this->apex)->create(['name' => 'Finance']);
        $member = fn (User $u) => tap($u, fn ($u) => $u->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']));
        $this->as = [
            'clerk' => $member(User::factory()->create(['company_id' => $this->apex->id])),
            'officer' => $member(User::factory()->officer()->create(['company_id' => $this->apex->id])),
            'supervisor' => $member(User::factory()->supervisor()->create(['company_id' => $this->apex->id])),
            'admin' => User::factory()->admin()->create(['company_id' => $this->apex->id]),
            'super' => User::factory()->superAdmin()->create(),
        ];
        $this->onTeam($this->as['officer'], $this->finance);
        DB::table('departments')->where('id', $this->finance->id)->update(['head_user_id' => $this->as['officer']->id]);
    }

    /** $k more of everything the lists show. */
    private function grow(int $k): void
    {
        $clerk = $this->as['clerk'];
        for ($i = 0; $i < $k; $i++) {
            $this->n++;
            $n = $this->n;
            $category = VoucherCategory::create(['company_id' => $this->apex->id, 'name' => "Cat {$n}", 'code' => "C{$n}"])->id;
            $department = Department::factory()->for($this->apex)->create(['name' => "Dept {$n}", 'code' => "D{$n}"]);
            $payee = DB::table('payees')->insertGetId(['company_id' => $this->apex->id, 'name' => "Payee {$n}", 'created_at' => now(), 'updated_at' => now()]);
            $person = User::factory()->create(['company_id' => $this->apex->id, 'department_id' => $department->id]);
            $person->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
            $other = Company::factory()->create(['name' => "Other {$n}"]);
            User::factory()->admin()->create(['company_id' => $other->id]);

            foreach (['pending', 'under_review', 'approved', 'returned', 'draft'] as $j => $status) {
                $id = DB::table('vouchers')->insertGetId([
                    'voucher_number' => "APX-{$n}-{$j}", 'payment_method' => $status === 'approved' ? 'cheque' : 'cash', 'category_id' => $category,
                    'company_id' => $this->apex->id, 'department_id' => $this->finance->id, 'created_by' => $clerk->id,
                    'payee_id' => $payee, 'payee_name' => "Payee {$n}", 'amount' => '1500.00', 'status' => $status,
                    'submitted_at' => $status === 'draft' ? null : now()->subHours($n), 'approved_at' => $status === 'approved' ? now() : null,
                    'ai_anomaly_flag' => $j < 2, 'ai_anomaly_score' => $j < 2 ? 0.8 : 0.1, 'ai_checked_at' => now(), 'ai_check_source' => 'rules',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('voucher_line_items')->insert([
                    ['voucher_id' => $id, 'description' => 'Item A', 'quantity' => 1, 'unit_price' => '500.00', 'total_price' => '500.00', 'sort_order' => 0],
                    ['voucher_id' => $id, 'description' => 'Item B', 'quantity' => 2, 'unit_price' => '500.00', 'total_price' => '1000.00', 'sort_order' => 1],
                ]);
                if (in_array($status, ['under_review', 'approved', 'returned'], true)) {
                    DB::table('voucher_approvals')->insert(['voucher_id' => $id, 'approver_id' => $this->as['officer']->id, 'role_at_time' => 'accounting_officer',
                        'step' => 1, 'action' => $status === 'returned' ? 'returned' : 'approved', 'remarks' => 'ok', 'created_at' => now(), 'updated_at' => now()]);
                }
                if ($status === 'approved') {
                    DB::table('voucher_approvals')->insert(['voucher_id' => $id, 'approver_id' => $this->as['supervisor']->id, 'role_at_time' => 'supervisor_manager',
                        'step' => 2, 'action' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
                }
                AuditTrail::record(['user_id' => $clerk->id, 'company_id' => $this->apex->id, 'action' => 'voucher_submitted',
                    'table_name' => 'vouchers', 'record_id' => $id, 'new_values' => ['voucher_number' => "APX-{$n}-{$j}"]]);
            }
            AuditTrail::record(['user_id' => $this->as['admin']->id, 'company_id' => $this->apex->id, 'action' => 'updated',
                'table_name' => 'users', 'record_id' => $person->id, 'new_values' => ['first_name' => 'X']]);
            foreach ($this->as as $user) {
                DB::table('notifications')->insert(['recipient_id' => $user->id, 'type' => 'voucher_pending', 'title' => "N {$n}", 'message' => 'm',
                    'is_read' => false, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    /** @return array<string, int> page => queries */
    private function measure(): array
    {
        $counts = [];
        foreach (self::PAGES as [$role, $uri]) {
            Cache::flush(); // the 30 s LiveCounts cache would hide the queries
            $this->app['auth']->forgetGuards();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $res = $this->actingAs($this->as[$role])->getJson('/api/v1'.$uri, ['X-Company-ID' => (string) $this->apex->id]);
            $counts["{$role} {$uri}"] = count(DB::getQueryLog());
            DB::disableQueryLog();
            $res->assertOk();
        }

        return $counts;
    }

    public function test_list_pages_dont_run_a_query_per_row(): void
    {
        $this->grow(3);
        $few = $this->measure();
        $this->grow(9); // 4× the rows
        $many = $this->measure();

        $grew = [];
        foreach ($few as $page => $count) {
            if ($many[$page] > $count + self::SLACK) {
                $grew[] = "{$page}: {$count} → {$many[$page]} queries";
            }
        }
        $this->assertSame([], $grew, "These pages run more queries as rows are added (an N+1):\n".implode("\n", $grew));
    }
}
