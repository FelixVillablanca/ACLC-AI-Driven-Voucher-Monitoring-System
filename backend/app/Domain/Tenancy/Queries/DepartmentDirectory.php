<?php

namespace App\Domain\Tenancy\Queries;

use App\Domain\Tenancy\Actions\ManageDepartmentPeople;
use App\Models\Department;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The Admin's Departments page (Organization → Departments, code-first 2026-11-22).
 * Always ONE company: the Admin's own. Another company's department is never listed, and
 * opening one by id gives 404 (DepartmentDirectory::find).
 *
 * People "in" a department = its officer members (department_members, 2026-11-29; see DepartmentTeam).
 */
class DepartmentDirectory
{
    public const VIEWS = ['active', 'inactive', 'no_head', 'no_officers'];

    public const SORTS = ['name', 'name_desc', 'people', 'newest'];

    public function __construct(private int $companyId) {}

    /** The company's departments, matching the search (name, code or the head's name). */
    public function base(?string $search = null): Builder
    {
        $query = Department::query()->where('departments.company_id', $this->companyId);

        if ($search) {
            $like = '%'.addcslashes($search, '\\%_').'%';
            $query->where(fn (Builder $q) => $q
                ->where('departments.name', 'like', $like)
                ->orWhere('departments.code', 'like', $like)
                ->orWhereHas('head', fn (Builder $h) => $h
                    ->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", [$like])));
        }

        return $query;
    }

    public function view(Builder $query, ?string $view): Builder
    {
        return match ($view) {
            'active' => $query->where('departments.is_active', true),
            'inactive' => $query->where('departments.is_active', false),
            'no_head' => $query->where('departments.is_active', true)->whereNull('departments.head_user_id'),
            // nobody can review its vouchers, so they can't be submitted (DepartmentTeam, 2026-11-29)
            'no_officers' => $query->where('departments.is_active', true)->whereNotExists(fn ($q) => $q->from('department_members')
                ->join('users', 'users.id', '=', 'department_members.user_id')
                ->whereColumn('department_members.department_id', 'departments.id')
                ->where('users.role', 'accounting_officer')->where('users.is_active', true)),
            default => $query,
        };
    }

    /** Adds people_count and the head's name to each row. */
    public function withRowData(Builder $query): Builder
    {
        return $query
            ->with(['head:id,first_name,last_name,is_active'])
            ->withCount(['members as people_count']);
    }

    public function sort(Builder $query, ?string $sort): Builder
    {
        return match ($sort) {
            'name_desc' => $query->orderByDesc('departments.name'),
            'people' => $query->orderByDesc('people_count')->orderBy('departments.name'),
            'newest' => $query->orderByDesc('departments.created_at')->orderByDesc('departments.id'),
            default => $query->orderBy('departments.name'),
        };
    }

    /** The numbers on the view tabs (they follow the search). */
    public function viewCounts(?string $search): array
    {
        return [
            'all' => $this->base($search)->count(),
            'active' => $this->view($this->base($search), 'active')->count(),
            'inactive' => $this->view($this->base($search), 'inactive')->count(),
            'no_head' => $this->view($this->base($search), 'no_head')->count(),
            'no_officers' => $this->view($this->base($search), 'no_officers')->count(),
        ];
    }

    /** The 4 cards at the top of the page. */
    public function summary(): array
    {
        $all = Department::where('company_id', $this->companyId);

        return [
            'total' => (clone $all)->count(),
            'active' => (clone $all)->where('is_active', true)->count(),
            'without_head' => (clone $all)->where('is_active', true)->whereNull('head_user_id')->count(),
            // officers who can work here but aren't in any of this company's departments (they receive no vouchers)
            'people_without_department' => ManageDepartmentPeople::eligibleQuery($this->companyId)
                ->whereNotIn('id', DB::table('department_members')
                    ->join('departments', 'departments.id', '=', 'department_members.department_id')
                    ->where('departments.company_id', $this->companyId)->select('department_members.user_id'))
                ->count(),
        ];
    }

    /** One department of THIS company, or 404 (also for another company's id). */
    /** One department with the same data as a list row (people count, head): the side panel. */
    public function detail(int $id): Department
    {
        return $this->withRowData($this->base()->whereKey($this->find($id)->id))->firstOrFail();
    }

    public function find(int $id): Department
    {
        return Department::where('company_id', $this->companyId)->findOrFail($id);
    }

    /**
     * "Add people" picker: active officers who can work in this company (ManageDepartmentPeople::eligibleQuery) and
     * aren't in this department yet, A–Z, at most 50, with the company's departments they're already in.
     */
    public function candidates(Department $department, ?string $search = null)
    {
        $like = $search ? '%'.addcslashes($search, '\\%_').'%' : null;

        return ManageDepartmentPeople::eligibleQuery($this->companyId)
            ->whereNotIn('id', DB::table('department_members')->where('department_id', $department->id)->select('user_id'))
            ->when($like, fn ($q) => $q->where(fn ($q) => $q->whereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", [$like])
                ->orWhere('email', 'like', $like)->orWhere('employee_id', 'like', $like)))
            ->with(['departments' => fn ($q) => $q->where('departments.company_id', $this->companyId)
                ->select('departments.id', 'departments.name', 'departments.head_user_id')->orderBy('departments.name')])
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->limit(50)
            ->get();
    }

    /** How many active officers can work here (none = a department can't get members or a head). */
    public function activeUsersCount(): int
    {
        return ManageDepartmentPeople::eligibleQuery($this->companyId)->count();
    }

    /** The people in one department, A–Z, 20 a page (the side panel). */
    public function members(Department $department, int $perPage = 20)
    {
        return $department->members()
            ->orderBy('users.first_name')->orderBy('users.last_name')
            ->paginate($perPage);
    }
}
