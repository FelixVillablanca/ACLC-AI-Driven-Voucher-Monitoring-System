<?php

namespace App\Models;

use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A MODEL is PHP's "window" into one table. Company <-> `companies` table.
 * It lets you write Company::create([...]) or $company->departments
 * instead of writing SQL by hand.
 */
class Company extends Model
{
    /** @use HasFactory<CompanyFactory> */
    use HasFactory;

    protected $fillable = [
        'name', 'type', 'address', 'latitude', 'longitude', 'place_id', 'contact_email', 'contact_phone',
        'logo', 'fiscal_year_start', 'tin_number', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'latitude' => 'decimal:7', // map pin (strings, so no float rounding)
            'longitude' => 'decimal:7',
            'fiscal_year_start' => 'date',
            'suspended_at' => 'datetime', // set when a Super Admin suspends the company
        ];
    }

    /**
     * One company HAS MANY departments
     *
     * @return HasMany<Department, $this>
     */
    public function departments(): HasMany
    {
        return $this->hasMany(Department::class);
    }

    /**
     * People whose HOME company this is (users.company_id), e.g. the company's Admin
     *
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Users who were given access to this company (through user_company_access)
     *
     * @return BelongsToMany<User, $this>
     */
    public function usersWithAccess(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_company_access')
            ->withPivot(['granted_status', 'granted_by', 'granted_at'])
            ->withTimestamps();
    }

    /**
     * The Admin(s) in charge: since 2026-11-20 each Admin runs exactly ONE company (users.company_id).
     *
     * @return HasMany<User, $this>
     */
    public function admins(): HasMany
    {
        return $this->hasMany(User::class)->where('role', 'admin')->orderBy('created_at')->orderBy('id');
    }

    /**
     * The Super Admin who suspended it (null when active, or when that account was removed).
     *
     * @return BelongsTo<User, $this>
     */
    public function suspendedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'suspended_by');
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }
}
