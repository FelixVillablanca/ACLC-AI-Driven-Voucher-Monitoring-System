<?php

namespace App\Domain\AI\Anomaly;

use App\Domain\Vouchers\VoucherStatus as S;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The numbers the anomaly model reads about a voucher (Phase 5, 2026-11-30). "Feature engineering":
 * the model only sees numbers, so each voucher is described by 8 of them, each worked out ONLY from the
 * company's vouchers submitted BEFORE it (a voucher can't be compared with the future):
 *
 *   amount_log            log10(1 + amount)                                  very large amounts
 *   vs_category           log2(amount / usual for its category)              "3× the usual for Office supplies"
 *   vs_dept_category      the same within its department
 *   vs_payee              log2(amount / usual paid to this payee)
 *   payee_seen            ln(1 + times this payee was paid before)           new payees
 *   payee_category_share  share of the payee's past vouchers in this category (1 for a new payee)
 *   lines                 ln(1 + line items)
 *   near_duplicates       same payee, amount within 10%, last 45 days (0–3)
 *
 * "Usual" = the median (the middle amount, not pulled up by one big voucher) of the last 365 days, once there are
 * 3+ vouchers (2+ for a payee); otherwise 0 ("nothing to compare with"). The SAME code builds the rows for
 * training and for checking a new voucher. Amounts are floats here on purpose: these are model inputs, never money
 * that is stored or added up.
 */
class AnomalyFeatures
{
    /** The past vouchers that describe "normal": submitted, not cancelled / rejected / sent back. */
    public const STATUSES = [S::Pending->value, S::UnderReview->value, S::Approved->value];

    public const MAX_HISTORY = 5000;

    private const WINDOW_DAYS = 365;

    private const DUPLICATE_DAYS = 45;

    /** @var array<string, list<array{t: int, a: float, c: int}>> */
    private array $byCategory = [];

    private array $byDeptCategory = [];

    private array $byPayee = [];

    /**
     * The company's past vouchers, oldest first (at most MAX_HISTORY, the newest ones).
     * $before / $except: for checking one voucher, only what came before it.
     */
    public static function history(int $companyId, ?Carbon $before = null, ?int $except = null): Collection
    {
        $rows = DB::table('vouchers as v')
            ->where('v.company_id', $companyId)
            ->whereIn('v.status', self::STATUSES)
            ->whereNotNull('v.submitted_at')
            ->when($before, fn ($q) => $q->where('v.submitted_at', '<', $before))
            ->when($except, fn ($q) => $q->where('v.id', '!=', $except))
            ->orderByDesc('v.submitted_at')->orderByDesc('v.id')
            ->limit(self::MAX_HISTORY)
            ->get(['v.id', 'v.amount', 'v.category_id', 'v.department_id', 'v.payee_id', 'v.payee_name', 'v.submitted_at',
                DB::raw('(SELECT COUNT(*) FROM voucher_line_items l WHERE l.voucher_id = v.id) as line_count')]);

        return $rows->reverse()->values();
    }

    /** Training rows: every past voucher described against the ones before it. @return list<array<string, float>> */
    public static function trainingRows(int $companyId): array
    {
        $features = new self;
        $rows = [];
        foreach (self::history($companyId) as $v) {
            $rows[] = $features->describe($v);
            $features->remember($v);
        }

        return $rows;
    }

    /** One voucher (being checked) against everything before it. @return array<string, float> */
    public static function forVoucher(object $voucher): array
    {
        $submitted = Carbon::parse($voucher->submitted_at ?? now());
        $features = new self;
        foreach (self::history((int) $voucher->company_id, $submitted, (int) $voucher->id) as $past) {
            $features->remember($past);
        }

        $lines = isset($voucher->line_count) ? (int) $voucher->line_count
            : DB::table('voucher_line_items')->where('voucher_id', $voucher->id)->count();

        return $features->describe((object) [
            'amount' => $voucher->amount, 'category_id' => $voucher->category_id, 'department_id' => $voucher->department_id,
            'payee_id' => $voucher->payee_id, 'payee_name' => $voucher->payee_name, 'submitted_at' => $submitted, 'line_count' => $lines,
        ]);
    }

    /** @return array<string, float> */
    public function describe(object $v): array
    {
        $amount = max(0.0, (float) $v->amount);
        $t = Carbon::parse($v->submitted_at)->getTimestamp();
        $since = $t - self::WINDOW_DAYS * 86400;
        $payee = $this->payeeKey($v);
        $payeePast = $payee ? ($this->byPayee[$payee] ?? []) : [];

        $categoryUsual = $this->median($this->byCategory[(string) $v->category_id] ?? [], $since, 3);
        $deptUsual = $this->median($this->byDeptCategory[$this->deptKey($v)] ?? [], $since, 3);
        $payeeUsual = $this->median($payeePast, 0, 2);

        $sameCategory = count(array_filter($payeePast, fn ($p) => $p['c'] === (int) $v->category_id));
        $dupSince = $t - self::DUPLICATE_DAYS * 86400;
        $nearDuplicates = count(array_filter($payeePast, fn ($p) => $p['t'] >= $dupSince && $amount > 0
            && abs($p['a'] - $amount) <= 0.10 * $amount));

        return [
            'amount_log' => round(log10(1 + $amount), 4),
            'vs_category' => $this->ratio($amount, $categoryUsual),
            'vs_dept_category' => $this->ratio($amount, $deptUsual),
            'vs_payee' => $this->ratio($amount, $payeeUsual),
            'payee_seen' => round(log(1 + count($payeePast)), 4),
            'payee_category_share' => $payeePast ? round($sameCategory / count($payeePast), 4) : 1.0,
            'lines' => round(log(1 + (int) ($v->line_count ?? 0)), 4),
            'near_duplicates' => (float) min(3, $nearDuplicates),
        ];
    }

    public function remember(object $v): void
    {
        $entry = ['t' => Carbon::parse($v->submitted_at)->getTimestamp(), 'a' => (float) $v->amount, 'c' => (int) $v->category_id];
        $this->byCategory[(string) $v->category_id][] = $entry;
        $this->byDeptCategory[$this->deptKey($v)][] = $entry;
        if ($payee = $this->payeeKey($v)) {
            $this->byPayee[$payee][] = $entry;
        }
    }

    private function median(array $past, int $since, int $atLeast): ?float
    {
        $amounts = array_column(array_filter($past, fn ($p) => $p['t'] >= $since), 'a');
        if (count($amounts) < $atLeast) {
            return null;
        }
        sort($amounts);
        $mid = intdiv(count($amounts), 2);

        return count($amounts) % 2 ? $amounts[$mid] : ($amounts[$mid - 1] + $amounts[$mid]) / 2;
    }

    private function ratio(float $amount, ?float $usual): float
    {
        return $usual === null ? 0.0 : round(log(($amount + 1) / ($usual + 1), 2), 4);
    }

    private function deptKey(object $v): string
    {
        return ($v->department_id ?? 'none').'|'.$v->category_id;
    }

    /** The same payee: a saved payee, or the same name typed (letter case ignored). */
    private function payeeKey(object $v): ?string
    {
        $name = mb_strtolower(trim((string) ($v->payee_name ?? '')));

        return $name !== '' ? 'n:'.$name : ($v->payee_id ? 'p:'.$v->payee_id : null);
    }
}
