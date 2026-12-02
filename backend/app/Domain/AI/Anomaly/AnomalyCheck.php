<?php

namespace App\Domain\AI\Anomaly;

use App\Domain\AI\Ml\MlClient;
use App\Domain\AI\Ml\MlServiceException;
use App\Models\Voucher;
use Illuminate\Support\Facades\DB;

/**
 * AI Anomaly Detection (Phase 5, 2026-11-30): the check that runs after every Submit.
 *
 *  1. The plain rules always run (RuleBasedAnomalyCheck): they explain duplicates, odd categories and budget.
 *  2. When the company has a trained model, the ML service's Isolation Forest scores the voucher against all
 *     its past vouchers: "more unusual than 97% of them" (percentile p). That becomes one more signal, `model`,
 *     with weight = clamp(5.6 × (p − 0.856), 0, 0.85), so the model alone flags about the most unusual
 *     1% (relaxed, 0.70) · 3% (balanced, 0.60) · 6% (strict, 0.45) of vouchers. The rules' own "amount vs history"
 *     and "new payee" signals then count 0 (still shown): the model already judges amounts and payees, more finely.
 *  3. score = 1 − Π(1 − weight) as before; flagged at the Super Admin's sensitivity. source = 'model' or 'rules'.
 *
 * No model (too little history, not set up): rules only, as before. Service down: MlServiceException
 * ('unavailable') so the job can retry, unless $fallbackWhenDown (the last try), then rules only.
 */
class AnomalyCheck
{
    /** The rules the model replaces (kept on screen with weight 0). */
    private const COVERED_BY_MODEL = ['amount', 'payee'];

    public function __construct(private RuleBasedAnomalyCheck $rules, private MlClient $ml) {}

    /** @return array{score: float, flagged: bool, reason: ?string, signals: list<array<string, mixed>>, source: string} */
    public function check(Voucher $v, bool $fallbackWhenDown = true): array
    {
        $result = $this->rules->check($v);
        $model = $this->model($v, $fallbackWhenDown);

        if ($model === null) {
            return $result + ['source' => 'rules'];
        }

        $signals = array_map(fn ($s) => in_array($s['key'], self::COVERED_BY_MODEL, true)
            ? ['weight' => 0, 'covered_by_model' => true] + $s : $s, $result['signals']);
        array_unshift($signals, $model);

        $keep = 1.0;
        foreach ($signals as $s) {
            $keep *= 1 - $s['weight'];
        }
        $score = round(min(0.99, 1 - $keep), 2);
        $top = collect($signals)->where('weight', '>', 0)->sortByDesc('weight')->first();

        return [
            'score' => $score,
            'flagged' => $score >= $this->rules->threshold(),
            'reason' => $top['reason'] ?? null,
            'signals' => $signals,
            'source' => 'model',
        ];
    }

    /** Model weight for a percentile (see the class comment). */
    public static function weight(float $percentile): float
    {
        return round(max(0.0, min(0.85, 5.6 * ($percentile - 0.856))), 2);
    }

    /** The `model` signal, or null when there's no model to ask. */
    private function model(Voucher $v, bool $fallbackWhenDown): ?array
    {
        if (! $this->ml->configured()) {
            return null;
        }
        $features = AnomalyFeatures::forVoucher($v);

        try {
            $answer = $this->ml->post('/anomaly/score', ['model_key' => MlClient::modelKey((int) $v->company_id), 'rows' => [$features]])[0] ?? null;
        } catch (MlServiceException $e) {
            if ($e->reason === 'not_trained' || $fallbackWhenDown) {
                return null;
            }
            throw $e;
        }
        if (! $answer) {
            return null;
        }

        $p = (float) $answer['percentile'];
        $pct = (int) floor($p * 100);
        $weight = self::weight($p);
        $drivers = array_values(array_filter(array_map(fn ($d) => $this->explain($d['feature'] ?? '', $features, $v), $answer['drivers'] ?? [])));
        $impact = $p >= 0.97 ? 'high' : ($p >= 0.90 ? 'medium' : 'low');

        return [
            'key' => 'model',
            'label' => 'AI model: compared with past vouchers',
            'value' => "More unusual than {$pct}%",
            'normal' => 'Most under 90%',
            'impact' => $impact,
            'weight' => $weight,
            'reason' => $weight > 0
                ? "The AI model rates it more unusual than {$pct}% of this company's past vouchers".($drivers ? ': '.$drivers[0].'.' : '.')
                : null,
            'percentile' => round($p, 4),
            'drivers' => $drivers,
        ];
    }

    /** A driver (feature name) in plain words, with the real numbers. */
    private function explain(string $feature, array $f, Voucher $v): ?string
    {
        $times = fn (float $log2) => rtrim(rtrim(number_format(2 ** $log2, 1), '0'), '.').'×';
        $category = fn () => DB::table('voucher_categories')->where('id', $v->category_id)->value('name') ?? 'its category';
        $department = fn () => $v->department_id
            ? (DB::table('departments')->where('id', $v->department_id)->value('name') ?? 'this department')
            : 'vouchers without a department';

        return match ($feature) {
            'amount_log' => 'one of the largest amounts this company has paid',
            'vs_category' => 'the amount is '.$times($f['vs_category']).' the usual for '.$category(),
            'vs_dept_category' => 'the amount is '.$times($f['vs_dept_category']).' the usual for '.$category().' in '.$department(),
            'vs_payee' => 'the amount is '.$times($f['vs_payee']).' what this payee is usually paid',
            'payee_seen' => 'a payee this company has rarely or never paid',
            'payee_category_share' => 'a category this payee is rarely paid under',
            'lines' => 'many more line items than usual',
            'near_duplicates' => 'a similar amount went to the same payee in the last 45 days',
            default => null,
        };
    }
}
