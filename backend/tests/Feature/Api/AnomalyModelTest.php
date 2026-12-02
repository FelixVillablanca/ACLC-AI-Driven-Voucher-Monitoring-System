<?php

namespace Tests\Feature\Api;

use App\Domain\AI\Anomaly\AnomalyCheck;
use App\Domain\AI\Anomaly\AnomalyFeatures;
use App\Domain\AI\Anomaly\TrainAnomalyModel;
use App\Domain\AI\Ml\MlServiceException;
use App\Models\Company;
use App\Models\Department;
use App\Models\PayeeType;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Phase 5, AI Anomaly Detection: the 8 numbers per voucher (worked out from EARLIER vouchers only), the nightly
 * Isolation Forest training per company, and the check after Submit (rules + the model's percentile).
 * The ML service is faked (Http::fake); the model itself is tested in ml-service/tests/test_anomaly.py.
 *
 * Run:  php artisan test --filter=AnomalyModelTest
 */
class AnomalyModelTest extends TestCase
{
    use RefreshDatabase;

    private Company $apex;

    private Company $north;

    private User $clerk;

    private User $officer;

    private Department $finance;

    private int $supplies;

    private int $travel;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ml.url' => 'http://ml.test', 'services.ml.token' => 'secret']);
        $this->apex = Company::factory()->create(['name' => 'Apex']);
        $this->north = Company::factory()->create(['name' => 'North']);
        $this->finance = Department::factory()->for($this->apex)->create(['name' => 'Finance']);
        $this->clerk = User::factory()->create(['company_id' => $this->apex->id]);
        $this->clerk->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        $this->officer = User::factory()->officer()->create(['company_id' => $this->apex->id]);
        $this->officer->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        $this->onTeam($this->officer, $this->finance);
        $this->supplies = VoucherCategory::create(['company_id' => $this->apex->id, 'name' => 'Office supplies'])->id;
        $this->travel = VoucherCategory::create(['company_id' => $this->apex->id, 'name' => 'Travel'])->id;
    }

    private function voucher(array $row): int
    {
        $this->n++;

        return DB::table('vouchers')->insertGetId([
            'voucher_number' => 'APX-'.$this->n, 'payment_method' => 'cash', 'category_id' => $this->supplies,
            'company_id' => $this->apex->id, 'department_id' => $this->finance->id, 'created_by' => $this->clerk->id,
            'payee_name' => 'Office Depot', 'amount' => '1000.00', 'status' => 'approved',
            'submitted_at' => now()->subDays(100 - $this->n), 'created_at' => now(), 'updated_at' => now(), ...$row,
        ]);
    }

    /** The ML service: category model not trained; anomaly score as given. */
    private function fakeMl(?float $percentile, array $drivers = []): void
    {
        Http::fake([
            'ml.test/classify/*' => Http::response(['detail' => ['code' => 'MODEL_NOT_TRAINED']], 404),
            'ml.test/anomaly/score' => $percentile === null
                ? Http::response(['detail' => ['code' => 'MODEL_NOT_TRAINED']], 404)
                : Http::response(['data' => [['percentile' => $percentile, 'raw' => 0.7, 'drivers' => $drivers]]]),
        ]);
    }

    private function submitNew(string $amount = '1000.00'): int
    {
        $headers = ['X-Company-ID' => (string) $this->apex->id];
        $id = $this->actingAs($this->clerk)->postJson('/api/v1/vouchers', [
            'category_id' => $this->supplies, 'department_id' => $this->finance->id, 'payment_method' => 'cash',
            'payee_name' => 'Office Depot', 'payee_type_id' => PayeeType::create(['company_id' => $this->apex->id, 'name' => 'Supplier'.$this->n++])->id,
            'description' => 'Bond paper', 'line_items' => [['description' => 'Paper', 'quantity' => '1', 'unit_price' => $amount]],
        ], $headers)->assertCreated()->json('data.id');
        $this->actingAs($this->clerk)->postJson("/api/v1/vouchers/{$id}/submit", [], $headers)->assertOk();

        return $id;
    }

    public function test_features_compare_a_voucher_only_with_earlier_ones(): void
    {
        foreach ([1000, 1200, 800, 1000] as $amount) {
            $this->voucher(['amount' => $amount]);
        }
        $this->voucher(['amount' => '99999.00', 'submitted_at' => now()->addDay()]); // later: must not count
        $id = $this->voucher(['amount' => '4000.00', 'submitted_at' => now()]);

        $f = AnomalyFeatures::forVoucher(Voucher::find($id));

        // usual (median of 800, 1000, 1000, 1200) = 1000 → log2(4001 / 1001) ≈ 2.0 ("4× the usual")
        $this->assertEqualsWithDelta(2.0, $f['vs_category'], 0.01);
        $this->assertEqualsWithDelta(2.0, $f['vs_payee'], 0.01);
        $this->assertEqualsWithDelta(log(5), $f['payee_seen'], 0.001);
        $this->assertSame(1.0, $f['payee_category_share']);
        $this->assertSame(0.0, $f['near_duplicates']);
    }

    public function test_a_close_amount_to_the_same_payee_recently_counts_as_a_near_duplicate(): void
    {
        $this->voucher(['amount' => '5000.00', 'submitted_at' => now()->subDays(10)]);
        $this->voucher(['amount' => '5000.00', 'submitted_at' => now()->subDays(60)]); // too long ago
        $id = $this->voucher(['amount' => '5200.00', 'submitted_at' => now()]);

        $this->assertSame(1.0, AnomalyFeatures::forVoucher(Voucher::find($id))['near_duplicates']);
    }

    public function test_training_sends_this_companys_past_vouchers_only(): void
    {
        foreach (range(1, 35) as $i) {
            $this->voucher(['amount' => 1000 + $i]);
        }
        $this->voucher(['status' => 'draft']);
        $this->voucher(['status' => 'rejected']);
        $this->voucher(['company_id' => $this->north->id]);
        Http::fake(['ml.test/anomaly/train' => Http::response(['data' => ['samples' => 35, 'algorithm' => 'isolation_forest']])]);

        $status = app(TrainAnomalyModel::class)->forCompany($this->apex);

        $this->assertSame('trained', $status['status']);
        Http::assertSent(fn (Request $r) => $r['model_key'] === 'company-'.$this->apex->id && count($r['rows']) === 35
            && array_keys($r['rows'][0]) === ['amount_log', 'vs_category', 'vs_dept_category', 'vs_payee', 'payee_seen',
                'payee_category_share', 'lines', 'near_duplicates']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ai_model_trained', 'company_id' => $this->apex->id]);
    }

    public function test_too_few_past_vouchers_trains_nothing(): void
    {
        Http::fake();
        foreach (range(1, TrainAnomalyModel::MIN_SAMPLES - 1) as $i) {
            $this->voucher([]);
        }

        $this->artisan('ai:train', ['--company' => $this->apex->id, '--only' => 'anomaly'])->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame('not_enough_data', TrainAnomalyModel::status($this->apex->id)['status']);
    }

    public function test_the_model_percentile_maps_onto_the_sensitivity_thresholds(): void
    {
        // relaxed 0.70 ≈ top 1% · balanced 0.60 ≈ top 3% · strict 0.45 ≈ top 6%
        $this->assertGreaterThanOrEqual(0.70, AnomalyCheck::weight(0.99));
        $this->assertGreaterThanOrEqual(0.60, AnomalyCheck::weight(0.97));
        $this->assertLessThan(0.70, AnomalyCheck::weight(0.97));
        $this->assertGreaterThanOrEqual(0.45, AnomalyCheck::weight(0.94));
        $this->assertLessThan(0.60, AnomalyCheck::weight(0.94));
        $this->assertSame(0.0, AnomalyCheck::weight(0.80));
        $this->assertSame(0.81, AnomalyCheck::weight(1.0)); // the most unusual voucher of all: one strong signal
    }

    public function test_a_very_unusual_voucher_is_flagged_by_the_ai_model_with_its_reasons(): void
    {
        $this->fakeMl(0.995, [['feature' => 'vs_payee', 'z' => 4.2]]);

        $id = $this->submitNew('25000.00');

        $v = Voucher::find($id);
        $this->assertTrue($v->ai_anomaly_flag);
        $this->assertSame('model', $v->ai_check_source);
        $this->assertStringContainsString('more unusual than 99%', $v->ai_anomaly_reason);
        $this->assertSame('model', $v->ai_check_signals[0]['key']);
        $this->assertArrayNotHasKey('weight', $v->ai_check_signals[0]); // weights stay on the server
        $this->assertDatabaseHas('audit_logs', ['action' => 'voucher_flagged', 'record_id' => $id]);
        $this->assertDatabaseHas('notifications', ['recipient_id' => $this->officer->id, 'type' => 'anomaly_flagged', 'voucher_id' => $id]);
        $this->assertStringStartsWith('AI check', DB::table('notifications')->where('voucher_id', $id)->where('type', 'anomaly_flagged')->value('message'));

        $this->actingAs($this->officer)->getJson("/api/v1/officer/vouchers/{$id}/investigation", ['X-Company-ID' => (string) $this->apex->id])
            ->assertOk()
            ->assertJsonPath('data.source', 'model')
            ->assertJsonFragment(['label' => 'AI: unusual pattern', 'impact' => 'high']);
    }

    public function test_an_ordinary_voucher_scored_by_the_model_is_not_flagged(): void
    {
        $this->fakeMl(0.42);

        $id = $this->submitNew();

        $v = Voucher::find($id);
        $this->assertFalse($v->ai_anomaly_flag);
        $this->assertSame('model', $v->ai_check_source);
        $this->assertSame('low', $v->ai_check_signals[0]['impact']);
    }

    public function test_without_a_trained_model_the_rules_check_alone(): void
    {
        $this->fakeMl(null);

        $id = $this->submitNew();

        $this->assertSame('rules', Voucher::find($id)->ai_check_source);
    }

    public function test_service_down_asks_to_retry_until_the_last_try_then_uses_the_rules(): void
    {
        $id = $this->voucher(['status' => 'pending', 'submitted_at' => now()]);
        Http::fake(['ml.test/*' => Http::response('down', 503)]);
        $check = app(AnomalyCheck::class);

        try {
            $check->check(Voucher::find($id), fallbackWhenDown: false);
            $this->fail('Expected the check to ask for a retry.');
        } catch (MlServiceException $e) {
            $this->assertSame('unavailable', $e->reason);
        }

        $this->assertSame('rules', $check->check(Voucher::find($id), fallbackWhenDown: true)['source']);
    }
}
