<?php

namespace App\Domain\AI;

use App\Domain\AI\Anomaly\RuleBasedAnomalyCheck;
use App\Domain\AI\Anomaly\TrainAnomalyModel;
use App\Domain\AI\Classification\TrainCategoryModel;
use App\Domain\Platform\SystemHealth;
use App\Domain\Vouchers\VoucherStatus as S;
use App\Models\Company;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The Super Admin's view of the AI (Phase 5, 2026-11-30; Framer BfnusLHkd tiles + "Test on last 30 days").
 * Counts only, never money or voucher details (the Super Admin has no voucher access). Real data only:
 *   service      the ML service: ok / danger / not_configured + answer time
 *   models       per active company: the category model and the anomaly model (trained, not enough data, failed)
 *   checks       the automatic checks of the last 30 days: how many, how many flagged, how many with the AI model
 *   sensitivity  "Test on last 30 days": how many of those vouchers each sensitivity WOULD flag. The stored score
 *                doesn't depend on the sensitivity (only the cut-off does), so this is exact, not an estimate.
 *   pending      submitted vouchers still waiting for their check (more than 5 minutes)
 *   retrain      the last "Retrain now" (who, when, still running)
 */
class AiOverview
{
    public const DAYS = 30;

    public const RETRAIN_KEY = 'ml:retrain:last';

    public const RETRAIN_LOCK = 'ml:retrain:running';

    public function __construct(private SystemHealth $health) {}

    public function get(): array
    {
        $since = now()->subDays(self::DAYS);
        $checked = DB::table('vouchers')->whereNotNull('ai_checked_at')->where('ai_checked_at', '>=', $since);

        $scores = (clone $checked)->whereNotNull('ai_anomaly_score')->pluck('ai_anomaly_score')->map(fn ($s) => (float) $s);
        $total = (clone $checked)->count();
        $sensitivity = [];
        foreach (RuleBasedAnomalyCheck::THRESHOLDS as $level => $cutoff) {
            $n = $scores->filter(fn ($s) => $s >= $cutoff)->count();
            $sensitivity[$level] = ['threshold' => $cutoff, 'would_flag' => $n, 'pct' => $total ? round($n / $total * 100, 1) : null];
        }

        $companies = Company::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
            ->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'classifier' => TrainCategoryModel::status($c->id),
                'anomaly' => TrainAnomalyModel::status($c->id),
            ]);
        $trainedAt = $companies->flatMap(fn ($c) => [$c['classifier'], $c['anomaly']])
            ->filter(fn ($s) => ($s['status'] ?? null) === 'trained')->pluck('at')->sort()->last();

        return [
            'service' => $this->health->mlService(),
            'models' => [
                'companies' => $companies->count(),
                'classifier_trained' => $companies->filter(fn ($c) => ($c['classifier']['status'] ?? null) === 'trained')->count(),
                'anomaly_trained' => $companies->filter(fn ($c) => ($c['anomaly']['status'] ?? null) === 'trained')->count(),
                'last_trained_at' => $trainedAt,
                'by_company' => $companies->values()->all(),
                'schedule' => 'Every night at 02:30',
            ],
            'checks' => [
                'days' => self::DAYS,
                'total' => $total,
                'flagged' => (clone $checked)->where('ai_anomaly_flag', true)->count(),
                'by_model' => (clone $checked)->where('ai_check_source', 'model')->count(),
            ],
            'sensitivity' => $sensitivity,
            'pending' => DB::table('vouchers')->where('status', S::Pending->value)->whereNull('ai_checked_at')
                ->where('submitted_at', '<', now()->subMinutes(5))->count(),
            'retrain' => (Cache::get(self::RETRAIN_KEY) ?? []) + ['running' => Cache::has(self::RETRAIN_LOCK)],
        ];
    }
}
