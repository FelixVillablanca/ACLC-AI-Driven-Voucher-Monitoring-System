<?php

namespace App\Domain\AI\Classification;

use App\Domain\AI\Ml\MlClient;
use App\Domain\AI\Ml\MlServiceException;
use App\Domain\Platform\SystemSettings;
use Illuminate\Support\Facades\DB;

/**
 * Automatic Classification (Phase 5, 2026-11-30): "which category is this voucher?" asked of the company's model.
 * Advisory only: the clerk always picks (or confirms) the category; nothing is changed automatically.
 *
 * Answer `status`:
 *   suggested       confident enough (>= the Super Admin's "Show category suggestions from" %): `category` set
 *   low_confidence  the model's best guess is below that %: `category` set, the form shows nothing
 *   no_match        none of the words were seen in past vouchers (the answer would only be "the most common one")
 *   not_trained     the company doesn't have enough past vouchers yet (or training hasn't run)
 *   unavailable     the ML service is down or slow (the form just works without suggestions)
 *   not_configured  no ML service in .env
 */
class SuggestCategory
{
    /** Fewer letters than this = nothing to read yet (the form doesn't even ask). */
    public const MIN_TEXT = 8;

    public function __construct(private MlClient $ml) {}

    /** @return array{status: string, category: ?array, confidence: ?int, min_confidence: int, alternatives: list<array>} */
    public function forText(int $companyId, string $text): array
    {
        $min = (int) app(SystemSettings::class)->value(SystemSettings::CATEGORY_MIN_CONFIDENCE);
        $answer = fn (string $status, ?array $category = null, ?int $confidence = null, array $alternatives = []) => [
            'status' => $status, 'category' => $category, 'confidence' => $confidence,
            'min_confidence' => $min, 'alternatives' => $alternatives,
        ];

        if (mb_strlen(trim($text)) < self::MIN_TEXT) {
            return $answer('no_match');
        }

        try {
            $result = $this->ml->post('/classify/predict', ['model_key' => MlClient::modelKey($companyId), 'text' => $text], timeout: 2);
        } catch (MlServiceException $e) {
            return $answer(match ($e->reason) {
                'not_configured' => 'not_configured',
                'not_trained' => 'not_trained',
                default => 'unavailable',
            });
        }

        if ((int) ($result['known_words'] ?? 0) === 0) {
            return $answer('no_match');
        }

        // labels are category ids; keep only categories this company can still pick
        $ranked = array_merge([['label' => $result['label'] ?? null, 'confidence' => $result['confidence'] ?? 0]], $result['alternatives'] ?? []);
        $categories = $this->categories($companyId, array_column($ranked, 'label'));

        $options = [];
        foreach ($ranked as $r) {
            if ($category = $categories[(int) $r['label']] ?? null) {
                $options[] = ['category' => $category, 'confidence' => (int) round((float) $r['confidence'] * 100)];
            }
        }
        if ($options === []) {
            return $answer('no_match');
        }

        $best = array_shift($options);

        return $answer($best['confidence'] >= $min ? 'suggested' : 'low_confidence', $best['category'], $best['confidence'], $options);
    }

    /** @return array<int, array{id: int, name: string, code: ?string}> */
    private function categories(int $companyId, array $ids): array
    {
        return DB::table('voucher_categories')->whereIn('id', array_filter(array_map('intval', $ids)))
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'))
            ->get(['id', 'name', 'code'])
            ->mapWithKeys(fn ($c) => [(int) $c->id => ['id' => (int) $c->id, 'name' => $c->name, 'code' => $c->code]])
            ->all();
    }
}
