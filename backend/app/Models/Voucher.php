<?php

namespace App\Models;

use App\Support\ClearsLiveCounts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Voucher <-> `vouchers`. Read-only use for now (the clerk dashboard); creating, editing and moving
 * vouchers between statuses comes with Phase 3. Money is DECIMAL, never float ('decimal:2').
 *
 * @property string $status one of VoucherStatus (incl. 'returned', added by a raw-SQL migration static analysis can't read)
 */
class Voucher extends Model
{
    use ClearsLiveCounts; // changes renew the cached sidebar / dashboard numbers (LiveCounts)

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'ai_anomaly_flag' => 'boolean',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'ai_check_signals' => 'array',
            'ai_checked_at' => 'datetime',
            'ai_reviewed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<VoucherCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(VoucherCategory::class, 'category_id');
    }

    /** @return BelongsTo<Payee, $this> */
    public function payee(): BelongsTo
    {
        return $this->belongsTo(Payee::class);
    }

    /** @return HasMany<VoucherApproval, $this> */
    public function approvals(): HasMany
    {
        return $this->hasMany(VoucherApproval::class);
    }

    /**
     * The reviewer's most recent "send it back" (Returned to me: who, which step, the note, when).
     *
     * @return HasOne<VoucherApproval, $this>
     */
    public function latestReturn(): HasOne
    {
        return $this->hasOne(VoucherApproval::class)->ofMany(['id' => 'max'], fn ($q) => $q->where('action', 'returned'));
    }
}
