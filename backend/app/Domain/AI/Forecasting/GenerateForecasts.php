<?php

namespace App\Domain\AI\Forecasting;

use App\Domain\AI\Ml\MlClient;
use App\Domain\AI\Ml\MlServiceException;
use App\Domain\Vouchers\VoucherStatus as S;
use App\Models\Company;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Works out and STORES the spending forecasts of one company (2026-11-27; Framer GWmqqOmd7 / sjtX1kKqt).
 * For the whole company and for every department with approved spending:
 *   1. history = approved spending per month (by approved_at), from its first month with spending, at most
 *      24 months, ending with LAST month (the current month isn't finished, so it isn't history yet)
 *   2. a Linear Regression line through it (needs 3+ months, else no forecast: "not enough history"), fitted by
 *      the ML service (scikit-learn, Phase 5, 2026-11-30: method `model`), or by LinearTrend here, with the same
 *      formulas, when the ML service is off or not set up (method `linear_trend`). All series of a company go in ONE call.
 *   3. the line gives THIS month + the next 3 → rows in ai_forecasts
 * Rows for this month and later are replaced in one transaction (the company row is locked, so two runs
 * can't both write); rows for past months stay, so the page can show how accurate earlier forecasts were.
 * Runs on the 1st of every month (forecasts:generate), when a page finds this month's forecast missing,
 * and on "Recalculate".
 */
class GenerateForecasts
{
    public const HORIZON = 3; // months after the current one

    public const HISTORY = 24;

    public const MODEL_VERSION = 'linear-trend-v1';

    public const ML_MODEL_VERSION = 'sklearn-linreg-v1';

    public function __construct(private MlClient $ml) {}

    /** @return int how many forecast rows were written */
    public function forCompany(Company $company): int
    {
        $thisMonth = Carbon::now()->startOfMonth();
        $targets = DB::table('vouchers')->where('company_id', $company->id)->where('status', S::Approved->value)
            ->whereNotNull('department_id')->distinct()->pluck('department_id')->map(fn ($id) => (int) $id)->all();
        $series = [];
        foreach ([null, ...$targets] as $departmentId) {
            $series[$departmentId === null ? 'company' : 'd'.$departmentId] = array_values(self::history($company, $departmentId, $thisMonth));
        }
        // the slow part (an HTTP call) happens BEFORE the transaction, so the lock is held only while writing
        [$fits, $method] = $this->fit($series);

        return DB::transaction(function () use ($company, $thisMonth, $fits, $method) {
            Company::query()->whereKey($company->id)->lockForUpdate()->first();
            DB::table('ai_forecasts')->where('company_id', $company->id)->where('forecast_for_month', '>=', $thisMonth->toDateString())->delete();

            $rows = [];
            foreach ($fits as $key => $fit) {
                array_push($rows, ...$this->rowsFor($company, $key === 'company' ? null : (int) substr($key, 1), $thisMonth, $fit, $method));
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('ai_forecasts')->insert($chunk);
            }

            return count($rows);
        });
    }

    /**
     * Approved spending per month, oldest first: ['2026-01' => '120000.00', …] for complete months only.
     * $departmentId null = the whole company (incl. vouchers without a department).
     *
     * @return array<string, string>
     */
    public static function history(Company $company, ?int $departmentId, ?Carbon $before = null): array
    {
        $before ??= Carbon::now()->startOfMonth();
        $base = DB::table('vouchers')->where('company_id', $company->id)->where('status', S::Approved->value)
            ->whereNotNull('approved_at')->where('approved_at', '<', $before)
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId));
        $first = (clone $base)->min('approved_at');
        if (! $first) {
            return [];
        }
        $start = Carbon::parse($first)->startOfMonth()->max($before->copy()->subMonthsNoOverflow(self::HISTORY));
        $sums = (clone $base)->where('approved_at', '>=', $start)
            ->selectRaw("DATE_FORMAT(approved_at, '%Y-%m') as ym, SUM(amount) as total")->groupBy('ym')->pluck('total', 'ym');

        $months = [];
        for ($m = $start->copy(); $m->lt($before); $m->addMonthNoOverflow()) {
            $months[$m->format('Y-m')] = (string) ($sums[$m->format('Y-m')] ?? '0.00');
        }

        return $months;
    }

    /**
     * The fitted line of every series: [key => {r_squared, months_used, points: [{value, lower, upper, confidence}]}|null],
     * and which method made it. Asks the ML service first; falls back to LinearTrend (same math) if it can't.
     *
     * @param  array<string, list<string>>  $series
     * @return array{0: array<string, ?array>, 1: string}
     */
    private function fit(array $series): array
    {
        if ($this->ml->configured()) {
            try {
                $answers = $this->ml->post('/forecast', [
                    'horizon' => self::HORIZON,
                    'series' => collect($series)->map(fn ($values, $key) => ['key' => (string) $key, 'values' => array_map('floatval', $values)])->values()->all(),
                ], timeout: 10);

                return [collect($answers)->mapWithKeys(fn ($a) => [$a['key'] => $a['forecast']])->all(), 'model'];
            } catch (MlServiceException $e) {
                if ($e->reason !== 'not_configured') {
                    report($e); // shows up in the logs; the forecast still gets made below
                }
            }
        }

        $fits = [];
        foreach ($series as $key => $values) {
            $trend = LinearTrend::fit($values);
            $fits[$key] = $trend ? [
                'r_squared' => $trend->rSquared,
                'months_used' => $trend->n,
                'points' => array_map(fn ($k) => $trend->predict($trend->n + $k), range(0, self::HORIZON)), // x = n is this month
            ] : null;
        }

        return [$fits, 'linear_trend'];
    }

    private function rowsFor(Company $company, ?int $departmentId, Carbon $thisMonth, ?array $fit, string $method): array
    {
        if (! $fit) {
            return [];
        }
        $now = now();
        $money = fn ($v) => number_format((float) $v, 2, '.', '');
        $rows = [];
        foreach (array_values($fit['points']) as $k => $p) {
            $rows[] = [
                'company_id' => $company->id,
                'department_id' => $departmentId,
                'forecast_for_month' => $thisMonth->copy()->addMonthsNoOverflow($k)->toDateString(),
                'predicted_spend' => $money($p['value']),
                'lower_bound' => $money($p['lower']),
                'upper_bound' => $money($p['upper']),
                'confidence_score' => round((float) $p['confidence'], 4),
                'r_squared' => round((float) $fit['r_squared'], 4),
                'months_used' => (int) $fit['months_used'],
                'method' => $method,
                'model_version' => $method === 'model' ? self::ML_MODEL_VERSION : self::MODEL_VERSION,
                'generated_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $rows;
    }
}
