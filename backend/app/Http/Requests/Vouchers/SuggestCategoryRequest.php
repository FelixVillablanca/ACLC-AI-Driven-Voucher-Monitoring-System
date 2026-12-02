<?php

namespace App\Http\Requests\Vouchers;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/vouchers/suggest-category: the words typed so far on the voucher form (all optional).
 * No amounts: the category model only reads words (Domain/AI/Classification/VoucherText).
 */
class SuggestCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // role:accounting_clerk + company middleware
    }

    public function rules(): array
    {
        return [
            'payee_name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'purpose' => ['nullable', 'string', 'max:2000'],
            'line_items' => ['nullable', 'array', 'max:'.SaveVoucherRequest::MAX_LINES],
            'line_items.*.description' => ['nullable', 'string', 'max:500'],
        ];
    }
}
