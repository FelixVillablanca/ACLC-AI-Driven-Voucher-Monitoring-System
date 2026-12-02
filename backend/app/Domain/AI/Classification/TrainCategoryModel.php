<?php

namespace App\Domain\AI\Classification;

use App\Domain\AI\Ml\MlClient;
use App\Domain\AI\Ml\MlServiceException;
use App\Domain\Audit\AuditTrail;
use App\Models\Company;
use Illuminate\Support\Facades\Cache;

/**
 * Teaches the ML service one company's categories (Automatic Classification, Phase 5).
 * Scheduled every night (ai:train) so new vouchers keep improving it. The outcome is kept in the
 * cache (status()) for the screens: trained (with the measured accuracy), not enough data yet, or failed.
 * A successful training writes an audit row `ai_model_trained` (by the system).
 */
class TrainCategoryModel
{
    public const STATUS_KEY = 'ml:classifier:';

    public function __construct(private MlClient $ml) {}

    /** @return array<string, mixed> the saved status */
    public function forCompany(Company $company): array
    {
        $set = CategoryTrainingSet::for($company->id);

        if (! $set['ready']) {
            return $this->remember($company->id, [
                'status' => 'not_enough_data',
                'usable' => $set['usable'],
                'needed' => CategoryTrainingSet::MIN_SAMPLES,
            ]);
        }

        try {
            $meta = $this->ml->post('/classify/train', [
                'model_key' => MlClient::modelKey($company->id),
                'samples' => $set['samples'],
            ], timeout: 120);
        } catch (MlServiceException $e) {
            $this->remember($company->id, ['status' => $e->reason === 'not_enough_data' ? 'not_enough_data' : 'failed',
                'usable' => $set['usable'], 'needed' => CategoryTrainingSet::MIN_SAMPLES, 'message' => $e->getMessage()]);
            if ($e->reason === 'not_enough_data') {
                return self::status($company->id);
            }
            throw $e;
        }

        $status = $this->remember($company->id, [
            'status' => 'trained',
            'samples' => (int) ($meta['samples'] ?? 0),
            'categories' => count($meta['labels'] ?? []),
            'accuracy' => isset($meta['accuracy']) ? round((float) $meta['accuracy'] * 100, 1) : null,
        ]);

        AuditTrail::record([
            'user_id' => null, 'company_id' => $company->id, 'action' => 'ai_model_trained',
            'table_name' => 'vouchers', 'record_id' => null,
            'new_values' => ['model' => 'category_classifier', 'samples' => $status['samples'],
                'categories' => $status['categories'], 'accuracy_pct' => $status['accuracy']],
        ]);

        return $status;
    }

    /** @return array<string, mixed>|null null = never tried */
    public static function status(int $companyId): ?array
    {
        return Cache::get(self::STATUS_KEY.$companyId);
    }

    private function remember(int $companyId, array $status): array
    {
        $status['at'] = now()->toIso8601String();
        Cache::forever(self::STATUS_KEY.$companyId, $status);

        return $status;
    }
}
