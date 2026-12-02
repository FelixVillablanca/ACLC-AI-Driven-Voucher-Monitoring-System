<?php

namespace App\Domain\Tenancy\Support;

use App\Models\Department;
use App\Models\User;
use App\Support\LiveCounts;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Departments are officer TEAMS (user decisions 2026-11-29). The one place that answers "who is on this team":
 *  - members = ACTIVE Accounting Officers in department_members; one officer may be in several departments
 *  - the head is always one of the members (Admin side: ManageDepartmentPeople)
 *  - a team's members receive and review that department's vouchers, propose its budget and read its activity
 *    (steps 2–5 of the change use these methods)
 */
class DepartmentTeam
{
    public const MEMBER_ROLE = 'accounting_officer';

    /** The department ids this officer is a member of (empty for every other role). */
    public static function departmentIdsOf(User $user): array
    {
        if ($user->role !== self::MEMBER_ROLE) {
            return [];
        }

        return DB::table('department_members')->where('user_id', $user->id)
            ->pluck('department_id')->map(fn ($id) => (int) $id)->all();
    }

    public static function isMember(User $user, int $departmentId): bool
    {
        return $user->role === self::MEMBER_ROLE
            && DB::table('department_members')->where('user_id', $user->id)->where('department_id', $departmentId)->exists();
    }

    /**
     * Is the user this department's head? (user decision 2026-11-29: only the head proposes the budget and sets its
     * alert %; the other members only see it). The head is always a member (ManageDepartmentPeople::placeHeadInto).
     */
    public static function isHead(User $user, int $departmentId): bool
    {
        return self::isMember($user, $departmentId)
            && (int) DB::table('departments')->where('id', $departmentId)->value('head_user_id') === (int) $user->id;
    }

    /** The active officers who would receive this department's vouchers. */
    public static function activeMembers(int $departmentId): Collection
    {
        return User::query()
            ->where('role', self::MEMBER_ROLE)->where('is_active', true)
            ->whereIn('id', DB::table('department_members')->where('department_id', $departmentId)->select('user_id'))
            ->get();
    }

    public static function hasActiveMembers(int $departmentId): bool
    {
        return self::activeMembers($departmentId)->isNotEmpty();
    }

    /**
     * THE voucher filter for an officer (step 2, 2026-11-29): only vouchers of the departments they're a member of.
     * A voucher with NO department (only ones submitted before a department was required) stays visible to every
     * officer of the company, so none gets stuck with nobody able to open it.
     */
    public static function scopeVouchers(EloquentBuilder|QueryBuilder $query, User $officer, string $column = 'vouchers.department_id'): EloquentBuilder|QueryBuilder
    {
        $ids = self::departmentIdsOf($officer);

        return $query->where(fn ($w) => $w->whereIn($column, $ids === [] ? [0] : $ids)->orWhereNull($column));
    }

    /** May this officer open / decide on this voucher? (the same rule as scopeVouchers) */
    public static function canReview(User $officer, ?int $departmentId): bool
    {
        return $departmentId === null || self::isMember($officer, $departmentId);
    }

    /**
     * Who is told about a voucher of this department (submitted, flagged, budget alert): its active officer members
     * who can work in the company. No department (old vouchers only): every active officer of the company.
     *
     * @return list<int>
     */
    public static function recipientIds(int $companyId, ?int $departmentId): array
    {
        return User::query()->where('role', self::MEMBER_ROLE)->where('is_active', true)
            ->whereHas('accessibleCompanies', fn ($q) => $q->where('companies.id', $companyId)->where('user_company_access.granted_status', 'accepted'))
            ->when($departmentId, fn ($q) => $q->whereIn('id', DB::table('department_members')->where('department_id', $departmentId)->select('user_id')))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** Active departments of a company with no active officer member (Admin dashboard reminder). */
    public static function withoutOfficers(int $companyId): Collection
    {
        return Department::query()->where('company_id', $companyId)->where('is_active', true)
            ->whereNotExists(fn ($q) => $q->from('department_members')
                ->join('users', 'users.id', '=', 'department_members.user_id')
                ->whereColumn('department_members.department_id', 'departments.id')
                ->where('users.role', self::MEMBER_ROLE)->where('users.is_active', true))
            ->orderBy('name')->get(['id', 'name']);
    }

    /**
     * Someone stops being an officer (role change): they leave every team and stop heading any department.
     * Call inside the caller's transaction. Returns the names of the departments they left.
     */
    public static function removeFromAll(User $user): array
    {
        return self::removeFrom($user, null);
    }

    /** Their access to one company was removed: they leave that company's teams only. */
    public static function removeFromCompany(User $user, int $companyId): array
    {
        return self::removeFrom($user, $companyId);
    }

    private static function removeFrom(User $user, ?int $companyId): array
    {
        $departments = Department::query()
            ->whereIn('id', DB::table('department_members')->where('user_id', $user->id)->select('department_id'))
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->lockForUpdate()->get();
        if ($departments->isEmpty()) {
            return [];
        }

        $departments->pluck('company_id')->unique()->each(fn ($id) => LiveCounts::companyChanged((int) $id));
        Department::whereKey($departments->modelKeys())->where('head_user_id', $user->id)->update(['head_user_id' => null]);
        DB::table('department_members')->where('user_id', $user->id)->whereIn('department_id', $departments->modelKeys())->delete();

        return $departments->pluck('name')->all();
    }
}
