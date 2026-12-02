<?php

namespace Tests\Feature\Api;

use App\Domain\AI\AiOverview;
use App\Domain\AI\Anomaly\TrainAnomalyModel;
use App\Domain\AI\Classification\TrainCategoryModel;
use App\Jobs\TrainAiModels;
use App\Models\Company;
use App\Models\User;
use App\Models\VoucherCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Phase 5 (2026-11-30): the Super Admin's AI panel in Global settings. Counts only (no money), the exact
 * "Test on last 30 days" per sensitivity, model status per company, and "Retrain now".
 *
 * Run:  php artisan test --filter=SuperAdminAiTest
 */
class SuperAdminAiTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Company $apex;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ml.url' => 'http://ml.test']);
        Http::fake(['ml.test/health' => Http::response(['status' => 'ok'])]);
        $this->owner = User::factory()->superAdmin()->create();
        $this->apex = Company::factory()->create(['name' => 'Apex']);
    }

    private function checked(float $score, bool $flagged, string $source = 'model', ?string $checkedAt = null): void
    {
        $this->n++;
        $clerk = User::factory()->create(['company_id' => $this->apex->id]);
        DB::table('vouchers')->insert([
            'voucher_number' => 'APX-'.$this->n, 'payment_method' => 'cash',
            'category_id' => VoucherCategory::create(['company_id' => $this->apex->id, 'name' => 'C'.$this->n])->id,
            'company_id' => $this->apex->id, 'created_by' => $clerk->id, 'payee_name' => 'P', 'amount' => '999999.00',
            'status' => 'pending', 'submitted_at' => now()->subHour(), 'ai_checked_at' => $checkedAt ?? now()->subHour(),
            'ai_anomaly_score' => $score, 'ai_anomaly_flag' => $flagged, 'ai_check_source' => $source,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_overview_counts_the_last_30_days_and_tests_each_sensitivity_exactly(): void
    {
        $this->checked(0.80, true);
        $this->checked(0.65, true);
        $this->checked(0.50, false, 'rules');
        $this->checked(0.10, false);
        $this->checked(0.99, true, 'model', now()->subDays(40)->toDateTimeString()); // too old

        $res = $this->actingAs($this->owner)->getJson('/api/v1/superadmin/ai')->assertOk();

        $res->assertJsonPath('data.service.status', 'ok')
            ->assertJsonPath('data.checks.total', 4)
            ->assertJsonPath('data.checks.flagged', 2)
            ->assertJsonPath('data.checks.by_model', 3)
            ->assertJsonPath('data.sensitivity.relaxed.would_flag', 1)   // ≥ 0.70
            ->assertJsonPath('data.sensitivity.balanced.would_flag', 2)  // ≥ 0.60
            ->assertJsonPath('data.sensitivity.strict.would_flag', 3)    // ≥ 0.45
            ->assertJsonPath('data.sensitivity.strict.pct', 75)
            ->assertJsonPath('data.models.companies', 1)
            ->assertJsonPath('data.models.by_company.0.name', 'Apex')
            ->assertJsonPath('data.retrain.running', false);
        $this->assertStringNotContainsString('999999', $res->getContent()); // no money for the Super Admin
    }

    public function test_retrain_runs_in_the_background_one_at_a_time(): void
    {
        Queue::fake();

        $this->actingAs($this->owner)->postJson('/api/v1/superadmin/ai/retrain')
            ->assertStatus(202)->assertJsonPath('data.retrain.running', true);
        Queue::assertPushed(TrainAiModels::class, fn ($job) => $job->requestedBy === $this->owner->id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ai_retrain_requested', 'user_id' => $this->owner->id]);

        $this->actingAs($this->owner)->postJson('/api/v1/superadmin/ai/retrain')
            ->assertStatus(409)->assertJsonPath('code', 'RETRAIN_IN_PROGRESS');
    }

    public function test_the_job_trains_every_company_and_tells_who_asked(): void
    {
        Cache::add(AiOverview::RETRAIN_LOCK, true, 60);
        Http::fake(); // no company has enough vouchers: nothing is sent

        (new TrainAiModels($this->owner->id))->handle(app(TrainCategoryModel::class), app(TrainAnomalyModel::class));

        $this->assertFalse(Cache::has(AiOverview::RETRAIN_LOCK));
        $this->assertSame(['trained' => 0, 'not_enough_data' => 2, 'failed' => 0], Cache::get(AiOverview::RETRAIN_KEY)['result']);
        $this->assertDatabaseHas('notifications', ['recipient_id' => $this->owner->id, 'type' => 'system_alert', 'title' => 'AI models retrained']);
    }

    public function test_no_ml_service_and_other_roles_are_refused(): void
    {
        config(['services.ml.url' => null]);
        $this->actingAs($this->owner)->postJson('/api/v1/superadmin/ai/retrain')->assertStatus(409)->assertJsonPath('code', 'ML_NOT_CONFIGURED');
        $this->actingAs($this->owner)->getJson('/api/v1/superadmin/ai')->assertOk()->assertJsonPath('data.service.status', 'not_configured');

        $this->actingAs(User::factory()->admin()->create(['company_id' => $this->apex->id]))->getJson('/api/v1/superadmin/ai')->assertForbidden();
        $this->app['auth']->forgetGuards(); // signed out
        $this->getJson('/api/v1/superadmin/ai')->assertUnauthorized();
    }
}
