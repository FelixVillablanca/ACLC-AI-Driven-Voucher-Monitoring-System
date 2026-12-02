<?php

namespace Tests\Feature\Api;

use App\Domain\AI\Classification\CategoryTrainingSet;
use App\Domain\AI\Classification\TrainCategoryModel;
use App\Domain\Platform\SystemSettings;
use App\Jobs\ClassifyVoucher;
use App\Models\Company;
use App\Models\Department;
use App\Models\PayeeType;
use App\Models\User;
use App\Models\VoucherCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Phase 5, Automatic Classification: the clerk's form asks the ML service for a category; the nightly
 * training sends only confirmed vouchers of ONE company; after Submit the reviewers see the model's category.
 * The ML service itself is faked (Http::fake); its own tests are in ml-service/tests.
 *
 * Run:  php artisan test --filter=CategorySuggestionTest
 */
class CategorySuggestionTest extends TestCase
{
    use RefreshDatabase;

    private Company $apex;

    private Company $north;

    private User $clerk;

    private int $supplies;

    private int $travel;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ml.url' => 'http://ml.test', 'services.ml.token' => 'secret']);
        $this->apex = Company::factory()->create(['name' => 'Apex']);
        $this->north = Company::factory()->create(['name' => 'North']);
        $this->clerk = User::factory()->create(['company_id' => $this->apex->id]);
        $this->clerk->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        $this->supplies = VoucherCategory::create(['company_id' => $this->apex->id, 'name' => 'Office supplies', 'code' => 'SUP'])->id;
        $this->travel = VoucherCategory::create(['company_id' => $this->apex->id, 'name' => 'Travel', 'code' => 'TRV'])->id;
    }

    private function suggest(array $body, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->clerk)
            ->postJson('/api/v1/vouchers/suggest-category', $body, ['X-Company-ID' => (string) $this->apex->id]);
    }

    private function fakePredict(string $label, float $confidence, int $knownWords = 3, array $alternatives = []): void
    {
        Http::fake(['ml.test/classify/predict' => Http::response(['data' => [
            'label' => $label, 'confidence' => $confidence, 'alternatives' => $alternatives,
            'known_words' => $knownWords, 'trained_at' => '2026-11-30T02:30:00+00:00',
        ]])]);
    }

    private function voucher(array $row): int
    {
        $this->n++;

        return DB::table('vouchers')->insertGetId([
            'voucher_number' => 'APX-'.$this->n, 'payment_method' => 'cash', 'category_id' => $this->supplies,
            'company_id' => $this->apex->id, 'created_by' => $this->clerk->id, 'payee_name' => "Payee {$this->n}",
            'description' => 'Bond paper and toner', 'amount' => '100.00', 'status' => 'approved',
            'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(), ...$row,
        ]);
    }

    public function test_a_confident_answer_is_a_suggestion_with_the_category(): void
    {
        $this->fakePredict((string) $this->supplies, 0.874, alternatives: [['label' => (string) $this->travel, 'confidence' => 0.1]]);

        $this->suggest(['description' => 'Bond paper and toner', 'line_items' => [['description' => 'A4 ream']]])
            ->assertOk()
            ->assertJsonPath('data.status', 'suggested')
            ->assertJsonPath('data.category.id', $this->supplies)
            ->assertJsonPath('data.category.name', 'Office supplies')
            ->assertJsonPath('data.confidence', 87)
            ->assertJsonPath('data.min_confidence', 70)
            ->assertJsonPath('data.alternatives.0.category.name', 'Travel');

        // the company's own model, the secret, and only words (no amounts)
        Http::assertSent(fn (Request $r) => $r['model_key'] === 'company-'.$this->apex->id
            && $r->hasHeader('X-ML-Token', 'secret')
            && str_contains($r['text'], 'Bond paper and toner . A4 ream'));
    }

    public function test_below_the_super_admins_minimum_is_low_confidence(): void
    {
        DB::table('system_settings')->insert(['key' => SystemSettings::CATEGORY_MIN_CONFIDENCE, 'value' => '90', 'group' => 'ai']);
        $this->fakePredict((string) $this->supplies, 0.874);

        $this->suggest(['description' => 'Bond paper and toner'])
            ->assertOk()->assertJsonPath('data.status', 'low_confidence')->assertJsonPath('data.min_confidence', 90);
    }

    public function test_no_known_words_or_another_companys_category_is_no_match(): void
    {
        $this->fakePredict((string) $this->supplies, 0.9, knownWords: 0);
        $this->suggest(['description' => 'qwerty asdfgh'])->assertJsonPath('data.status', 'no_match');

        $northOnly = VoucherCategory::create(['company_id' => $this->north->id, 'name' => 'North only'])->id;
        $this->fakePredict((string) $northOnly, 0.9);
        $this->suggest(['description' => 'Bond paper and toner'])->assertJsonPath('data.status', 'no_match');
    }

    public function test_too_little_text_does_not_call_the_service(): void
    {
        Http::fake();
        $this->suggest(['description' => 'pen'])->assertOk()->assertJsonPath('data.status', 'no_match');
        Http::assertNothingSent();
    }

    public function test_service_down_untrained_or_not_set_up_are_plain_statuses(): void
    {
        Http::fake(['ml.test/*' => Http::sequence()
            ->push(['detail' => ['code' => 'MODEL_NOT_TRAINED', 'message' => 'x']], 404)
            ->push('boom', 500)]);
        $this->suggest(['description' => 'Bond paper and toner'])->assertOk()->assertJsonPath('data.status', 'not_trained');

        $this->suggest(['description' => 'Bond paper and toner'])->assertOk()->assertJsonPath('data.status', 'unavailable');

        config(['services.ml.url' => null]);
        $this->suggest(['description' => 'Bond paper and toner'])->assertOk()->assertJsonPath('data.status', 'not_configured');
    }

    public function test_only_clerks_with_the_company_may_ask(): void
    {
        $this->postJson('/api/v1/vouchers/suggest-category', ['description' => 'x'])->assertUnauthorized();

        $officer = User::factory()->officer()->create(['company_id' => $this->apex->id]);
        $officer->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        $this->suggest(['description' => 'Bond paper'], $officer)->assertForbidden();

        $this->actingAs($this->clerk)->postJson('/api/v1/vouchers/suggest-category', ['description' => 'Bond paper'],
            ['X-Company-ID' => (string) $this->north->id])->assertForbidden();

        $this->suggest(['description' => str_repeat('a', 2001)])->assertUnprocessable()->assertJsonValidationErrors('description');
    }

    public function test_training_uses_only_this_companys_confirmed_vouchers(): void
    {
        foreach (range(1, 12) as $i) {
            $this->voucher(['description' => "Bond paper toner {$i}"]);
            $this->voucher(['description' => "Bus fare to client {$i}", 'category_id' => $this->travel, 'status' => 'pending']);
        }
        $this->voucher(['description' => 'Draft words', 'status' => 'draft']);
        $this->voucher(['description' => 'Rejected words', 'status' => 'rejected']);
        $this->voucher(['description' => 'North words', 'company_id' => $this->north->id]);

        Http::fake(['ml.test/classify/train' => Http::response(['data' => [
            'samples' => 24, 'labels' => [(string) $this->supplies => 12, (string) $this->travel => 12], 'accuracy' => 0.9583,
        ]])]);

        $status = app(TrainCategoryModel::class)->forCompany($this->apex);

        $this->assertSame('trained', $status['status']);
        $this->assertSame(95.8, $status['accuracy']);
        Http::assertSent(function (Request $r) {
            $texts = implode('|', array_column($r['samples'], 'text'));

            return count($r['samples']) === 24 && ! str_contains($texts, 'Draft') && ! str_contains($texts, 'Rejected')
                && ! str_contains($texts, 'North');
        });
        $this->assertDatabaseHas('audit_logs', ['action' => 'ai_model_trained', 'company_id' => $this->apex->id, 'user_id' => null]);
        $this->assertSame('trained', TrainCategoryModel::status($this->apex->id)['status']);
    }

    public function test_too_few_vouchers_is_not_sent_for_training(): void
    {
        Http::fake();
        foreach (range(1, CategoryTrainingSet::MIN_SAMPLES - 1) as $i) {
            $this->voucher(['category_id' => $i % 2 ? $this->supplies : $this->travel]);
        }

        $this->artisan('ai:train', ['--company' => $this->apex->id])->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame('not_enough_data', TrainCategoryModel::status($this->apex->id)['status']);
    }

    public function test_after_submit_the_reviewers_see_the_models_category(): void
    {
        $department = Department::factory()->for($this->apex)->create();
        $officer = User::factory()->officer()->create(['company_id' => $this->apex->id]);
        $officer->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        $this->onTeam($officer, $department);
        $this->fakePredict((string) $this->travel, 0.82);

        $id = $this->actingAs($this->clerk)->postJson('/api/v1/vouchers', [
            'category_id' => $this->supplies, 'department_id' => $department->id, 'payment_method' => 'cash',
            'payee_name' => 'Juan', 'payee_type_id' => PayeeType::create(['company_id' => $this->apex->id, 'name' => 'Person'])->id, 'description' => 'Bus fare to the client site',
            'line_items' => [['description' => 'Fare', 'quantity' => '1', 'unit_price' => '150.00']],
        ], ['X-Company-ID' => (string) $this->apex->id])->assertCreated()->json('data.id');
        $this->actingAs($this->clerk)->postJson("/api/v1/vouchers/{$id}/submit", [], ['X-Company-ID' => (string) $this->apex->id])->assertOk();

        // the queue is "sync" in tests: ClassifyVoucher already ran
        $this->assertDatabaseHas('vouchers', ['id' => $id, 'ai_category_suggestion' => 'Travel', 'ai_category_confidence' => 82]);
        $this->actingAs($officer)->getJson("/api/v1/officer/vouchers/{$id}", ['X-Company-ID' => (string) $this->apex->id])
            ->assertOk()
            ->assertJsonPath('data.ai_category.name', 'Travel')
            ->assertJsonPath('data.ai_category.confidence', 82)
            ->assertJsonPath('data.ai_category.matches', false);
    }

    public function test_the_job_leaves_vouchers_alone_when_nothing_is_known(): void
    {
        $id = $this->voucher(['status' => 'pending']);
        Http::fake(['ml.test/*' => Http::response(['detail' => ['code' => 'MODEL_NOT_TRAINED']], 404)]);

        ClassifyVoucher::dispatchSync($id);

        $this->assertDatabaseHas('vouchers', ['id' => $id, 'ai_category_suggestion' => null]);
    }
}
