<?php

namespace App\Console\Commands;

use App\Domain\AI\Anomaly\TrainAnomalyModel;
use App\Domain\AI\Classification\TrainCategoryModel;
use App\Models\Company;
use Illuminate\Console\Command;
use Throwable;

/**
 * php artisan ai:train [--company=ID] [--only=classifier|anomaly]
 * Teaches the ML service each active company's patterns from its past vouchers (Phase 5):
 *   classifier  Automatic Classification: TF-IDF + Naive Bayes on the words → category suggestions
 *   anomaly     AI Anomaly Detection: Isolation Forest on 8 numbers per voucher → "how unusual"
 * Scheduled every night (routes/console.php). One company or model failing doesn't stop the others.
 */
class TrainModelsCommand extends Command
{
    protected $signature = 'ai:train {--company= : Only this company id} {--only= : classifier or anomaly}';

    protected $description = 'Train the AI models (category suggestions + anomaly detection) for each company';

    public function handle(TrainCategoryModel $classifier, TrainAnomalyModel $anomaly): int
    {
        $only = $this->option('only');
        if ($only && ! in_array($only, ['classifier', 'anomaly'], true)) {
            $this->error('--only must be "classifier" or "anomaly".');

            return self::INVALID;
        }

        $companies = Company::query()->where('is_active', true)
            ->when($this->option('company'), fn ($q, $id) => $q->whereKey($id))->get();
        $failed = 0;

        foreach ($companies as $company) {
            if (! $only || $only === 'classifier') {
                $failed += $this->trainOne("{$company->name} · categories", fn () => $classifier->forCompany($company), fn ($s) => $s['status'] === 'trained'
                    ? "trained on {$s['samples']} vouchers, {$s['categories']} categories, {$s['accuracy']}% right in testing"
                    : "not enough reviewed vouchers yet ({$s['usable']} of {$s['needed']})");
            }
            if (! $only || $only === 'anomaly') {
                $failed += $this->trainOne("{$company->name} · anomaly", fn () => $anomaly->forCompany($company), fn ($s) => $s['status'] === 'trained'
                    ? "trained on {$s['samples']} vouchers"
                    : "not enough past vouchers yet ({$s['usable']} of {$s['needed']}); the plain rules keep checking");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return int 1 = failed */
    private function trainOne(string $what, callable $train, callable $describe): int
    {
        try {
            $this->line("{$what}: ".$describe($train()));

            return 0;
        } catch (Throwable $e) {
            report($e);
            $this->error("{$what}: failed ({$e->getMessage()})");

            return 1;
        }
    }
}
