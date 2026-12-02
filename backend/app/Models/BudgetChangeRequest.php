<?php

namespace App\Models;

use App\Support\ClearsLiveCounts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * BudgetChangeRequest <-> `budget_change_requests`: a department's budget PROPOSAL waiting for a Supervisor.
 * Since 2026-11-29 (departments = officer teams) EVERY budget goes through here, proposed by one of the
 * department's officers:
 *   kind 'allocate'  a new yearly budget (no allocation yet: budget_allocation_id / current_* are NULL);
 *                    approving it creates the allocation
 *   kind 'change'    a new amount and/or alert % for an existing allocation
 * department_id + fiscal_year say which budget it is. At most one pending proposal per department + year.
 */
class BudgetChangeRequest extends Model
{
    use ClearsLiveCounts; // changes renew the cached sidebar / dashboard numbers (LiveCounts)

    protected $fillable = [
        'company_id', 'kind', 'department_id', 'fiscal_year', 'budget_allocation_id', 'current_budget', 'requested_budget', 'current_alert_pct',
        'requested_alert_pct', 'reason', 'status', 'requested_by', 'decided_by', 'decided_at', 'decision_note',
    ];

    protected function casts(): array
    {
        return [
            'current_budget' => 'decimal:2',
            'requested_budget' => 'decimal:2',
            'current_alert_pct' => 'decimal:2',
            'requested_alert_pct' => 'decimal:2',
            'decided_at' => 'datetime',
            'fiscal_year' => 'integer',
        ];
    }

    /** A proposal for a NEW budget (approving it creates the allocation). */
    public function isNew(): bool
    {
        return $this->kind === 'allocate';
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<BudgetAllocation, $this> */
    public function allocation(): BelongsTo
    {
        return $this->belongsTo(BudgetAllocation::class, 'budget_allocation_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
