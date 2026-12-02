<?php

namespace App\Rules;

use App\Models\CompanyBank;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A bank must come from the company's own bank list (Admin → Categories → Banks, user decision 2026-11-29).
 * Used for the voucher's Bank transfer bank, the saved payee's bank and the cheque's bank.
 *
 * $keep = the value the record already has: an old voucher / payee whose bank was typed by hand before the list
 * existed (or whose bank the Admin deleted since) can still be saved unchanged. Only a CHANGED bank must be listed.
 * Letter case is ignored ("bdo unibank" = "BDO Unibank").
 */
class CompanyBankName implements ValidationRule
{
    public function __construct(private int $companyId, private ?string $keep = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }
        $same = fn (?string $a) => $a !== null && mb_strtolower(trim($a)) === mb_strtolower(trim((string) $value));
        if ($same($this->keep)) {
            return;
        }
        foreach (CompanyBank::namesFor($this->companyId) as $name) {
            if ($same($name)) {
                return;
            }
        }

        $fail(CompanyBank::query()->where('company_id', $this->companyId)->exists()
            ? 'Choose a bank from your company’s list. If it’s missing, ask your Admin to add it.'
            : 'Your Admin hasn’t added any banks yet. Ask them to add your banks first.');
    }
}
