<?php

namespace App\Domain\Vouchers\Cheques;

use App\Domain\Vouchers\VoucherStatus as S;
use App\Models\Cheque;
use App\Models\Company;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The Supervisor's "Cheques to issue" (user decision 2026-11-29): APPROVED cheque vouchers of the company that have
 * no live cheque (none yet, or the last one was cancelled / went stale). The Supervisor holds the chequebook, writes
 * the cheque and enters its number here; the clerk who made the voucher is told (ManageCheques::record).
 * Oldest approval first, so nothing waits forever.
 */
class ChequesToIssue
{
    public function __construct(private Company $company) {}

    public function base(): Builder
    {
        return DB::table('vouchers')
            ->where('vouchers.company_id', $this->company->id)
            ->where('vouchers.status', S::Approved->value)
            ->where('vouchers.payment_method', 'cheque')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('cheques')
                ->whereColumn('cheques.voucher_id', 'vouchers.id')->whereIn('cheques.status', ChequeRules::LIVE));
    }

    public function count(): int
    {
        return $this->base()->count();
    }

    /** @return array{data: list<array<string, mixed>>, meta: array<string, mixed>} */
    public function list(?string $search, int $page): array
    {
        $q = $this->base()
            ->leftJoin('departments', 'departments.id', '=', 'vouchers.department_id')
            ->leftJoin('users as clerk', 'clerk.id', '=', 'vouchers.created_by')
            ->when($search, fn ($q, $s) => $q->where(fn ($w) => $w->where('vouchers.voucher_number', 'like', "%{$s}%")
                ->orWhere('vouchers.payee_name', 'like', "%{$s}%")))
            ->orderBy('vouchers.approved_at')->orderBy('vouchers.id')
            ->select(['vouchers.id', 'vouchers.voucher_number', 'vouchers.payee_name', 'vouchers.amount', 'vouchers.approved_at',
                'vouchers.description', 'departments.name as department', 'clerk.first_name', 'clerk.last_name']);

        $paged = $q->paginate(20, ['*'], 'page', max(1, $page));
        // the cheque it replaces (cancelled / stale), so the Supervisor knows why it's back
        $previous = Cheque::query()->whereIn('voucher_id', collect($paged->items())->pluck('id'))
            ->whereIn('status', ['cancelled', 'stale'])->orderByDesc('id')->get(['voucher_id', 'cheque_number', 'bank_name', 'status', 'cancel_reason'])
            ->unique('voucher_id')->keyBy('voucher_id');

        return [
            'data' => collect($paged->items())->map(fn ($v) => [
                'id' => (int) $v->id,
                'number' => $v->voucher_number,
                'payee_name' => $v->payee_name,
                'amount' => (string) $v->amount,
                'description' => $v->description,
                'department' => $v->department,
                'clerk' => trim("{$v->first_name} {$v->last_name}") ?: null,
                'approved_at' => $v->approved_at ? Carbon::parse($v->approved_at)->toIso8601String() : null,
                'replaces' => ($p = $previous->get($v->id)) ? [
                    'cheque_number' => $p->cheque_number, 'bank_name' => $p->bank_name, 'status' => $p->status, 'reason' => $p->cancel_reason,
                ] : null,
            ])->all(),
            'meta' => [
                'current_page' => $paged->currentPage(), 'last_page' => $paged->lastPage(), 'total' => $paged->total(),
                'total_amount' => (string) $this->base()->selectRaw('COALESCE(SUM(amount), 0) as t')->value('t'),
            ],
        ];
    }
}
