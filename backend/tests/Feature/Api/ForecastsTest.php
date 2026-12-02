<?php

namespace Tests\Feature\Api;

use App\Domain\AI\Forecasting\LinearTrend;
use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use App\Models\VoucherCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Forecasts (2026-11-27; Framer GWmqqOmd7 overview, sjtX1kKqt department): a straight-line trend through
 * each department's approved spending per month, stored in ai_forecasts, compared with the budget left.
 * Run:  php artisan test --filter=ForecastsTest
 */
class ForecastsTest extends TestCase
{
    use RefreshDatabase;

    private Company $apex;

    private Company $north;

    private User $officer;

    private User $clerk;

    private Department $it;

    private int $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 11, 15)->setTime(10, 0));
        $this->apex = Company::factory()->create(['name' => 'Apex Holdings Inc.', 'fiscal_year_start' => null]);
        $this->north = Company::factory()->create(['name' => 'Northfield']);
        $this->officer = User::factory()->officer()->create(['company_id' => $this->apex->id]);
        $this->clerk = User::factory()->create(['company_id' => $this->apex->id]);
        foreach ([$this->officer, $this->clerk] as $u) {
            $u->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        }
        $this->it = Department::factory()->for($this->apex)->create(['name' => 'IT & Systems']);
        $this->category = VoucherCategory::create(['company_id' => $this->apex->id, 'name' => 'IT equipment'])->id;
        $this->onTeam($this->officer, $this->it); // officers see only their departments' forecasts (2026-11-29)
    }

    private function api(string $method, string $uri, array $data = [], ?User $as = null, ?int $company = null)
    {
        return $this->actingAs($as ?? $this->officer)->json($method, '/api/v1'.$uri, $data, ['X-Company-ID' => (string) ($company ?? $this->apex->id)]);
    }

    /** An approved voucher of IT on $date. */
    private function approved(string $amount, string $date, ?int $department = null): void
    {
        static $n = 0;
        $n++;
        DB::table('vouchers')->insert([
            'voucher_number' => "AH-2026-{$n}", 'company_id' => $this->apex->id, 'department_id' => $department ?? $this->it->id,
            'created_by' => $this->clerk->id, 'category_id' => $this->category, 'payee_name' => 'Dell', 'payment_method' => 'cash', 'amount' => $amount,
            'status' => 'approved', 'submitted_at' => $date, 'approved_at' => $date, 'created_at' => $date, 'updated_at' => $date,
        ]);
    }

    public function test_linear_trend_math(): void
    {
        $t = LinearTrend::fit([100, 200, 300, 400]); // a perfect line: +100 a month
        $this->assertEqualsWithDelta(100.0, $t->slope, 0.0001);
        $this->assertEqualsWithDelta(1.0, $t->rSquared, 0.0001);
        $p = $t->predict(4);
        $this->assertSame('500.00', $p['value']);
        $this->assertSame('500.00', $p['lower']); // no scatter → no range
        $this->assertNull(LinearTrend::fit([100, 200])); // needs 3 months
    }

    public function test_overview_forecasts_and_risk(): void
    {
        foreach (['2026-07-10' => '100000', '2026-08-10' => '110000', '2026-09-10' => '120000', '2026-10-10' => '130000'] as $d => $a) {
            $this->approved($a, $d);
        }
        DB::table('budget_allocations')->insert([
            'company_id' => $this->apex->id, 'department_id' => $this->it->id, 'fiscal_year' => 2026, 'total_budget' => '600000.00',
            'used_amount' => '460000.00', 'alert_threshold_pct' => 90, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // officers: only their departments, never the company-wide forecast (2026-11-29)
        $this->api('GET', '/officer/forecasts?months=1')->assertOk()
            ->assertJsonPath('data.scope', 'my_departments')
            ->assertJsonPath('data.next_month', null)
            ->assertJsonPath('data.chart', [])
            ->assertJsonCount(1, 'data.rows')
            ->assertJsonPath('data.rows.0.department.name', 'IT & Systems')
            ->assertJsonPath('data.rows.0.forecast.predicted', '150000.00')
            ->assertJsonPath('data.rows.0.risk.level', 'over') // Nov 140k + Dec 150k = 290k > 140k left
            ->assertJsonPath('data.rows.0.risk.shortfall', '150000.00');

        $this->assertSame(8, DB::table('ai_forecasts')->where('company_id', $this->apex->id)->count()); // company + IT, Nov–Feb
        $this->assertDatabaseHas('ai_forecasts', ['department_id' => $this->it->id, 'forecast_for_month' => '2026-12-01', 'method' => 'linear_trend', 'months_used' => 4]);

        $this->api('GET', "/officer/forecasts/departments/{$this->it->id}?months=1")->assertOk()
            ->assertJsonPath('data.recommendation.top_up', '150000.00')
            ->assertJsonPath('data.budget.total', '600000.00')
            ->assertJsonPath('data.drivers.0.kind', 'trend')
            ->assertJsonPath('data.chart.6.kind', 'current'); // 6 past months, then this month

        // the company-wide line is still there for the Supervisor
        $supervisor = User::factory()->supervisor()->create(['company_id' => $this->apex->id]);
        $supervisor->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        $this->api('GET', '/supervisor/forecasts', [], $supervisor)->assertOk()
            ->assertJsonPath('data.months_used', 4)->assertJsonPath('data.next_month.predicted', '150000.00');

        // another department's forecast: 404 for an officer who isn't on its team
        $hr = Department::factory()->for($this->apex)->create(['name' => 'HR']);
        $this->api('GET', "/officer/forecasts/departments/{$hr->id}")->assertNotFound();
    }

    public function test_not_enough_history_and_recalculate(): void
    {
        $this->approved('5000', '2026-10-05');

        $this->api('GET', '/officer/forecasts')->assertOk()
            ->assertJsonPath('data.next_month', null)
            ->assertJsonPath('data.rows.0.risk.level', 'no_forecast')
            ->assertJsonPath('data.rows.0.months_used', 1)
            ->assertJsonPath('data.min_months', 3);

        $this->approved('6000', '2026-08-05');
        $this->api('POST', '/officer/forecasts/recalculate')->assertOk();
        $this->assertSame(4, DB::table('ai_forecasts')->where('company_id', $this->apex->id)->whereNull('department_id')->count());
    }

    public function test_export_and_command(): void
    {
        foreach (['2026-08-10' => '1000', '2026-09-10' => '2000', '2026-10-10' => '3000'] as $d => $a) {
            $this->approved($a, $d);
        }
        $this->api('GET', '/officer/forecasts/export?format=csv')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertDatabaseHas('audit_logs', ['action' => 'forecasts_exported']);

        $this->artisan('forecasts:generate', ['--company' => $this->apex->id])->assertSuccessful();
    }

    public function test_tenancy_and_roles(): void
    {
        $this->getJson('/api/v1/officer/forecasts')->assertUnauthorized();
        $this->api('GET', '/officer/forecasts', [], $this->clerk)->assertForbidden();
        $northDept = Department::factory()->for($this->north)->create();
        $this->api('GET', "/officer/forecasts/departments/{$northDept->id}")->assertNotFound();
        $this->api('GET', '/officer/forecasts/export?format=pdf')->assertStatus(422);
    }

    /** Framer wY0BB3HcK (2026-11-27): the Supervisor's read-only forecasts + the year-end projection. */
    public function test_supervisor_forecasts_and_year_end(): void
    {
        $this->getJson('/api/v1/supervisor/forecasts')->assertUnauthorized();
        $supervisor = User::factory()->supervisor()->create(['company_id' => $this->apex->id]);
        $supervisor->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        foreach (['2026-07-10' => '100000', '2026-08-10' => '110000', '2026-09-10' => '120000', '2026-10-10' => '130000'] as $d => $a) {
            $this->approved($a, $d);
        }
        DB::table('budget_allocations')->insert([
            'company_id' => $this->apex->id, 'department_id' => $this->it->id, 'fiscal_year' => 2026, 'total_budget' => '600000.00',
            'used_amount' => '460000.00', 'alert_threshold_pct' => 90, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // FY 2026 = Jan–Dec: 460k approved + Nov 140k + Dec 150k forecast = 750k, 150k over the 600k plan
        $this->api('GET', '/supervisor/forecasts', [], $supervisor)->assertOk()
            ->assertJsonPath('data.view', 'company')
            ->assertJsonPath('data.next_month.predicted', '150000.00')
            ->assertJsonPath('data.rows.0.next_month.predicted', '150000.00')
            ->assertJsonPath('data.year_end.approved', '460000.00')
            ->assertJsonPath('data.year_end.projection', '750000.00')
            ->assertJsonPath('data.year_end.through', 'December 2026')
            ->assertJsonPath('data.year_end.complete', true)
            ->assertJsonPath('data.year_end.diff', '150000.00')
            ->assertJsonPath('data.departments.0.name', 'IT & Systems')
            ->assertJsonPath('data.pending_requests.count', 0);
        $this->api('GET', "/supervisor/forecasts?department={$this->it->id}", [], $supervisor)->assertOk()
            ->assertJsonPath('data.view', 'department')
            ->assertJsonPath('data.department.name', 'IT & Systems')
            ->assertJsonPath('data.year_end.plan', '600000.00');

        $northDept = Department::factory()->for($this->north)->create();
        $this->api('GET', "/supervisor/forecasts?department={$northDept->id}", [], $supervisor)->assertNotFound();
        $this->api('GET', '/supervisor/forecasts')->assertForbidden(); // the officer
    }

    /** Phase 5 (2026-11-30): the ML service fits the line (method "model"); all series in one call. */
    public function test_the_ml_service_makes_the_forecast_when_it_is_on(): void
    {
        foreach (['2026-08-10', '2026-09-10', '2026-10-10'] as $i => $date) {
            $this->approved((string) (100000 + 10000 * $i), $date);
        }
        config(['services.ml.url' => 'http://ml.test', 'services.ml.token' => 'secret']);
        $point = ['value' => 130000, 'lower' => 120000, 'upper' => 140000, 'confidence' => 0.92];
        $fit = ['slope' => 10000, 'intercept' => 100000, 'r_squared' => 1.0, 'months_used' => 3, 'points' => array_fill(0, 4, $point)];
        Http::fake(['ml.test/forecast' => Http::response(['data' => [
            ['key' => 'company', 'forecast' => $fit], ['key' => 'd'.$this->it->id, 'forecast' => $fit],
        ]])]);

        $this->artisan('forecasts:generate', ['--company' => $this->apex->id])->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r['horizon'] === 3 && count($r['series']) === 2
            && $r['series'][0]['values'] === [100000.0, 110000.0, 120000.0] && $r->hasHeader('X-ML-Token', 'secret'));
        $this->assertDatabaseHas('ai_forecasts', ['company_id' => $this->apex->id, 'department_id' => $this->it->id,
            'forecast_for_month' => '2026-11-01', 'predicted_spend' => '130000.00', 'method' => 'model', 'model_version' => 'sklearn-linreg-v1']);
        $this->assertSame(8, DB::table('ai_forecasts')->where('company_id', $this->apex->id)->where('method', 'model')->count());
    }

    public function test_service_down_falls_back_to_the_same_math_here(): void
    {
        foreach (['2026-08-10', '2026-09-10', '2026-10-10'] as $i => $date) {
            $this->approved((string) (100000 + 10000 * $i), $date);
        }
        config(['services.ml.url' => 'http://ml.test']);
        Http::fake(['ml.test/*' => Http::response('down', 503)]);

        $this->artisan('forecasts:generate', ['--company' => $this->apex->id])->assertSuccessful();

        $this->assertDatabaseHas('ai_forecasts', ['company_id' => $this->apex->id, 'forecast_for_month' => '2026-11-01',
            'predicted_spend' => '130000.00', 'method' => 'linear_trend']);
    }
}
