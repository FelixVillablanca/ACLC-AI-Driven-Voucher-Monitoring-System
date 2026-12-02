<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * CompanyBank <-> `company_banks` (2026-11-29): a bank the company works with (e.g. "BDO Unibank", code "BDO"), kept by
 * the company's Admin. Every bank field (voucher Bank transfer, saved payee, cheque) is chosen from this list, but the
 * NAME is copied onto the record, so deleting or renaming a bank here never changes old vouchers, payees or cheques.
 */
class CompanyBank extends Model
{
    protected $fillable = ['company_id', 'name', 'code', 'created_by'];

    /** @return list<string> the company's bank names, A–Z (what the dropdowns offer and the server accepts) */
    public static function namesFor(int $companyId): array
    {
        return static::query()->where('company_id', $companyId)->orderBy('name')->pluck('name')->all();
    }
}
