<?php

namespace App\Http\Controllers\Api\V1\Approvals;

use App\Domain\Tenancy\Support\DepartmentTeam;
use App\Http\Requests\Approvals\ListDepartmentActivityRequest;
use App\Support\Exports\TabularExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * A department's ACTIVITY (departments = officer teams, user decisions 2026-11-29): its own audit log, read-only, for
 * the officers on its team. The same search, catalog, presenter (money shown: a finance role) and tamper check as the
 * Supervisor's Audit trail, limited to one department (ListDepartmentActivityRequest checks membership: else 404).
 *   GET /officer/departments                                my departments (the page's picker)
 *   GET /officer/departments/{department}/activity          one page (25) + cards + filter options
 *   GET /officer/departments/{department}/activity/{id}     one entry
 *   GET /officer/departments/{department}/activity/export   CSV (max 5,000; audit `audit_exported`)
 */
class DepartmentActivityController extends SupervisorAuditController
{
    public function departments(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $user = $request->user();

        return response()->json(['data' => DB::table('departments as d')
            ->leftJoin('users as h', 'h.id', '=', 'd.head_user_id')
            ->where('d.company_id', $company->id)->whereIn('d.id', DepartmentTeam::departmentIdsOf($user) ?: [0])
            ->orderBy('d.name')->get(['d.id', 'd.name', 'd.code', 'd.is_active', 'd.head_user_id', 'h.first_name', 'h.last_name'])
            ->map(fn ($d) => [
                'id' => (int) $d->id, 'name' => $d->name, 'code' => $d->code, 'is_active' => (bool) $d->is_active,
                'head' => $d->first_name ? trim("{$d->first_name} {$d->last_name}") : null,
                'is_head' => (int) $d->head_user_id === (int) $user->id,
                'members' => DepartmentTeam::activeMembers((int) $d->id)->map(fn ($u) => $u->full_name)->values()->all(),
            ])->all()]);
    }

    public function activity(ListDepartmentActivityRequest $request): JsonResponse
    {
        return $this->index($request);
    }

    public function entry(ListDepartmentActivityRequest $request, int $department, int $id): JsonResponse
    {
        return $this->show($request, $id);
    }

    public function exportActivity(ListDepartmentActivityRequest $request, TabularExport $export): Response
    {
        return $this->export($request, $export);
    }
}
