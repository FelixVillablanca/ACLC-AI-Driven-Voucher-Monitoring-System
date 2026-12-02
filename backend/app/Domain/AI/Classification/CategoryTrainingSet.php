<?php

namespace App\Domain\AI\Classification;

use App\Domain\Vouchers\VoucherStatus as S;
use Illuminate\Support\Facades\DB;

/**
 * What the category model may learn from: one company's submitted vouchers whose category people have
 * confirmed: waiting for Accounting, with the Supervisor, or approved. Drafts (not checked by anyone),
 * cancelled, rejected and returned vouchers (maybe the wrong category) are left out.
 * Only active categories the company can still pick. Newest first, at most MAX_SAMPLES.
 */
class CategoryTrainingSet
{
    /** Same limits as the ML service (ml-service/app/classifier.py): below them it would only guess. */
    public const MIN_SAMPLES = 20;

    public const MIN_PER_CATEGORY = 5;

    public const MIN_CATEGORIES = 2;

    public const MAX_SAMPLES = 20000;

    public const STATUSES = [S::Pending->value, S::UnderReview->value, S::Approved->value];

    /**
     * @return array{samples: list<array{text: string, label: string}>, per_category: array<int, int>, usable: int, ready: bool}
     */
    public static function for(int $companyId): array
    {
        $vouchers = DB::table('vouchers as v')
            ->join('voucher_categories as c', 'c.id', '=', 'v.category_id')
            ->where('v.company_id', $companyId)
            ->whereIn('v.status', self::STATUSES)
            ->where('c.is_active', true)
            ->where(fn ($q) => $q->where('c.company_id', $companyId)->orWhereNull('c.company_id'))
            ->orderByDesc('v.submitted_at')->orderByDesc('v.id')
            ->limit(self::MAX_SAMPLES)
            ->get(['v.id', 'v.category_id', 'v.payee_name', 'v.description', 'v.purpose']);

        $lines = DB::table('voucher_line_items')->whereIn('voucher_id', $vouchers->pluck('id'))
            ->orderBy('sort_order')->get(['voucher_id', 'description'])->groupBy('voucher_id');

        $samples = [];
        foreach ($vouchers as $v) {
            $text = VoucherText::of($v->payee_name, $v->description, $v->purpose, $lines->get($v->id, collect())->pluck('description'));
            if ($text !== '') {
                $samples[] = ['text' => $text, 'label' => (string) $v->category_id];
            }
        }

        $perCategory = array_count_values(array_map('intval', array_column($samples, 'label')));
        $enough = array_filter($perCategory, fn ($n) => $n >= self::MIN_PER_CATEGORY);
        $usable = array_sum($enough);

        return [
            'samples' => $samples,
            'per_category' => $perCategory,
            'usable' => $usable,
            'ready' => $usable >= self::MIN_SAMPLES && count($enough) >= self::MIN_CATEGORIES,
        ];
    }
}
