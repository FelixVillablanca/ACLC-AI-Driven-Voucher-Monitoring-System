<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CompanyBank;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/banks  the company's bank list (X-Company-ID), for every bank dropdown (2026-11-29):
 * clerks (voucher, payee, cheque), officers and supervisors (cheque numbers). Kept by the Admin
 * (Configuration → Categories → Banks); read-only here.
 */
class BankController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => self::listFor((int) $request->attributes->get('company')->id)]);
    }

    /** @return list<array{id: int, name: string, code: ?string}> */
    public static function listFor(int $companyId): array
    {
        return CompanyBank::query()->where('company_id', $companyId)->orderBy('name')->get(['id', 'name', 'code'])
            ->map(fn (CompanyBank $b) => ['id' => $b->id, 'name' => $b->name, 'code' => $b->code])->all();
    }
}
