<?php

namespace App\Jobs;

use App\Domain\AI\AiOverview;
use App\Domain\AI\Anomaly\TrainAnomalyModel;
use App\Domain\AI\Classification\TrainCategoryModel;
use App\Models\Company;
use App\Models\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * "Retrain now" (Super Admin, Phase 5, 2026-11-30): both AI models of every active company, in the background.
 * Same work as the nightly `ai:train`. One at a time (AiOverview::RETRAIN_LOCK, taken by the controller).
 * When done, the Super Admin who asked gets a bell notice with how it went.
 */
class TrainAiModels implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public ?int $requestedBy = null) {}

    public function handle(TrainCategoryModel $classifier, TrainAnomalyModel $anomaly): void
    {
        $counts = ['trained' => 0, 'not_enough_data' => 0, 'failed' => 0];
        try {
            foreach (Company::query()->where('is_active', true)->get() as $company) {
                foreach ([$classifier, $anomaly] as $model) {
                    try {
                        $status = $model->forCompany($company)['status'];
                        $counts[$status === 'trained' ? 'trained' : 'not_enough_data']++;
                    } catch (Throwable $e) {
                        report($e);
                        $counts['failed']++;
                    }
                }
            }
        } finally {
            Cache::forget(AiOverview::RETRAIN_LOCK);
        }

        Cache::forever(AiOverview::RETRAIN_KEY, array_merge(Cache::get(AiOverview::RETRAIN_KEY) ?? [], [
            'finished_at' => now()->toIso8601String(), 'result' => $counts,
        ]));
        $this->tell($counts['failed'] ? 'AI retraining finished with problems' : 'AI models retrained',
            "{$counts['trained']} models trained, {$counts['not_enough_data']} waiting for more vouchers, {$counts['failed']} failed.");
    }

    public function failed(?Throwable $e): void
    {
        Cache::forget(AiOverview::RETRAIN_LOCK);
        $this->tell('AI retraining failed', 'The models could not be retrained. The previous models keep working; the nightly training tries again.');
    }

    private function tell(string $title, string $message): void
    {
        if ($this->requestedBy) {
            Notification::create(['recipient_id' => $this->requestedBy, 'type' => 'system_alert', 'title' => $title, 'message' => $message]);
        }
    }
}
