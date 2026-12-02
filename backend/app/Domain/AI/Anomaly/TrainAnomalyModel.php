<?php

namespace App\Domain\AI\Anomaly;

use App\Domain\AI\Ml\MlClient;
use App\Domain\AI\Ml\MlServiceException;
use App\Domain\Audit\AuditTrail;
use App\Models\Company;
use Illuminate\Support\Facades\Cache;

/**
 * Teaches the ML service what one company's normal vouchers look like (AI Anomaly Detection, Phase 5).
 * Isolation Forest, unsupervised: it learns from the past vouchers themselves, no labels needed.
 * Nightly with the category model (ai:train). Status in the cache (status()); audit `ai_model_trained` by System.
 */
class TrainAnomalyModel
{
    public const STATUS_KEY = 'ml:anomaly:';

    /** Same as the ML service (ml-service/app/anomaly.py): fewer past vouchers = no idea yet what "normal" is. */
    public const MIN_SAMPLES = 30;

    public function __construct(private MlClient $ml) {}

    /** @return array<string, mixed> */
    public function forCompany(Company $company): array
    {
        $rows = AnomalyFeatures::trainingRows($company->id);

        if (count($rows) < self::MIN_SAMPLES) {
            return $this->remember($company->id, ['status' => 'not_enough_data', 'usable' => count($rows), 'needed' => self::MIN_SAMPLES]);
        }

        try {
            $meta = $this->ml->post('/anomaly/train', ['model_key' => MlClient::modelKey($company->id), 'rows' => $rows], timeout: 120);
        } catch (MlServiceException $e) {
            $this->remember($company->id, ['status' => 'failed', 'usable' => count($rows), 'needed' => self::MIN_SAMPLES, 'message' => $e->getMessage()]);
            throw $e;
        }

        $status = $this->remember($company->id, ['status' => 'trained', 'samples' => (int) ($meta['samples'] ?? count($rows))]);

        AuditTrail::record([
            'user_id' => null, 'company_id' => $company->id, 'action' => 'ai_model_trained',
            'table_name' => 'vouchers', 'record_id' => null,
            'new_values' => ['model' => 'anomaly_isolation_forest', 'samples' => $status['samples']],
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
