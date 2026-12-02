<?php

namespace App\Http\Requests\Approvals;

use App\Domain\Audit\AuditCatalog;
use App\Domain\Tenancy\Support\DepartmentTeam;
use App\Exceptions\ApiException;
use App\Models\Department;

/**
 * GET /api/v1/officer/departments/{department}/activity[/{id}|/export]  (a department's Activity page, 2026-11-29)
 * Same filters as the Supervisor's Audit trail (range / from-to, search, user, action, table, page), but the scope is
 * ONE department: every audit entry about it (audit_logs.department_id: its vouchers, approvals, cheques, budgets and
 * proposals, reports, forecasts, and the Admin's changes to the team). Only the department's own officers may open
 * it; another department or company answers 404.
 */
class ListDepartmentActivityRequest extends ListSupervisorAuditRequest
{
    public function authorize(): bool
    {
        $id = (int) $this->route('department');
        $ok = Department::query()->where('company_id', $this->attributes->get('company')->id)->whereKey($id)->exists()
            && DepartmentTeam::isMember($this->user(), $id);
        if (! $ok) {
            throw new ApiException('We could not find what you are looking for.', 'NOT_FOUND', 404);
        }

        return true; // role:accounting_officer + company middleware, and a member of this team
    }

    /** The finance actions + the Admin's changes to the department and its team. */
    public static function actions(): array
    {
        return [...AuditCatalog::actionsIn('vouchers'), 'department_created', 'department_updated', 'department_deactivated',
            'department_reactivated', 'department_members_added', 'department_member_removed', 'department_head_changed'];
    }

    public function scope(): array
    {
        return ['company_only' => $this->attributes->get('company')->id, 'department_only' => (int) $this->route('department')];
    }
}
