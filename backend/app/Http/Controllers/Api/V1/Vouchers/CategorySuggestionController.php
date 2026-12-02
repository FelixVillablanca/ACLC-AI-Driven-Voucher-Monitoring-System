<?php

namespace App\Http\Controllers\Api\V1\Vouchers;

use App\Domain\AI\Classification\SuggestCategory;
use App\Domain\AI\Classification\VoucherText;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vouchers\SuggestCategoryRequest;
use Illuminate\Http\JsonResponse;

/**
 * Automatic Classification on the voucher form (Phase 5, 2026-11-30).
 *   POST /vouchers/suggest-category { payee_name?, description?, purpose?, line_items[].description? }
 *     -> { data: { status, category: {id, name, code}|null, confidence (%), min_confidence, alternatives } }
 * Always 200: "no suggestion" is a normal answer (status says why), so the form never shows an error for it.
 */
class CategorySuggestionController extends Controller
{
    public function __invoke(SuggestCategoryRequest $request, SuggestCategory $suggest): JsonResponse
    {
        $text = VoucherText::of(
            $request->validated('payee_name'),
            $request->validated('description'),
            $request->validated('purpose'),
            array_column($request->validated('line_items') ?? [], 'description'),
        );

        return response()->json(['data' => $suggest->forText($request->attributes->get('company')->id, $text)]);
    }
}
