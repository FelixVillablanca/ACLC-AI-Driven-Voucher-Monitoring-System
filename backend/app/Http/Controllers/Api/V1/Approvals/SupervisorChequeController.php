<?php

namespace App\Http\Controllers\Api\V1\Approvals;

use App\Domain\Vouchers\Cheques\ChequesToIssue;
use App\Domain\Vouchers\Cheques\ManageCheques;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vouchers\RecordChequeRequest;
use App\Http\Resources\Vouchers\ChequeResource;
use App\Models\Cheque;
use App\Models\Voucher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The Supervisor's "Cheques to issue" (user decision 2026-11-29): the Supervisor holds the chequebook, so they enter the
 * cheque number for an approved cheque voucher and the clerk who made it is told (no more walking over to ask).
 * Company = X-Company-ID (role:supervisor_manager + company); another company's voucher = 404.
 *   GET  /supervisor/cheques/to-issue?search=&page=    approved cheque vouchers without a live cheque, oldest first
 *   POST /supervisor/vouchers/{id}/cheque               { cheque_number, cheque_date, bank_name } → 201 (issued)
 */
class SupervisorChequeController extends Controller
{
    public function toIssue(Request $request): JsonResponse
    {
        $search = is_string($s = $request->query('search')) ? mb_substr(trim($s), 0, 100) : null;

        return response()->json((new ChequesToIssue($request->attributes->get('company')))->list($search ?: null, (int) $request->query('page', 1)));
    }

    public function store(RecordChequeRequest $request, int $voucher, ManageCheques $cheques): JsonResponse
    {
        $v = Voucher::query()->where('company_id', $request->attributes->get('company')->id)->findOrFail($voucher);
        $cheque = $cheques->record($v, $request->user(), $request->validated(), $request->ip());

        return ChequeResource::make(Cheque::query()->with(['voucher:id,voucher_number,created_by', 'creator:id,first_name,last_name'])
            ->findOrFail($cheque->id))->response()->setStatusCode(201);
    }
}
