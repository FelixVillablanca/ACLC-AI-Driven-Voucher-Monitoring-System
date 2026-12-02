<?php

namespace App\Domain\Tenancy\Actions;

use App\Domain\Audit\AuditTrail;
use App\Domain\Tenancy\Support\AdminCompany;
use App\Domain\Tenancy\Support\DepartmentTeam;
use App\Exceptions\ApiException;
use App\Models\Company;
use App\Models\Department;
use App\Models\Notification;
use App\Models\User;
use App\Support\LiveCounts;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The officers in a department (Departments page side panel). Rules since 2026-11-29 (departments = officer teams):
 *  - only ACTIVE Accounting Officers can be members: of the Admin's company, or of another company with accepted
 *    access to it (they work here too). Clerks and Supervisors are never members.
 *  - an officer may be in SEVERAL departments (department_members); adding never moves anyone
 *  - a department has at most ONE head (departments.head_user_id) and the head is always one of its members:
 *    making someone head also adds them; removing the head from the department clears that slot
 *  - replacing an existing head must be confirmed (replace_head), else 409 DEPARTMENT_HAS_HEAD
 *  - an inactive department takes no new people (409 DEPARTMENT_INACTIVE)
 * Every change is locked (department row + the members), audited, and the company's other Admins get a bell notice;
 * the officers added or removed get one too (it changes which vouchers they receive).
 */
class ManageDepartmentPeople
{
    /**
     * Add officers as members, optionally making one of them the head.
     *
     * @param  list<int>  $userIds
     * @return array{added: int, head: ?User}
     */
    public function add(Department $department, array $userIds, ?int $headId, bool $replaceHead, User $admin, ?string $ip): array
    {
        $company = AdminCompany::activeFor($admin, 'department changes');

        return DB::transaction(function () use ($department, $userIds, $headId, $replaceHead, $admin, $ip, $company) {
            $department = $this->lockOpen($department);
            $ids = array_values(array_unique(array_map('intval', $headId ? [...$userIds, $headId] : $userIds)));
            $people = $this->eligible($company, $ids);

            $added = $people->filter(fn (User $p) => $this->join($department, $p, $admin))->values();
            $head = $headId ? $this->makeHead($department, $people->firstWhere('id', $headId), $replaceHead, $admin, $ip) : null;

            if ($added->isNotEmpty()) {
                $this->audit($admin, $department, 'department_members_added', null, [
                    'name' => $department->name,
                    'people' => $added->map(fn ($p) => $p->full_name)->all(),
                ], $ip);
                $this->tellOtherAdmins($admin, $company, 'Officers added to a department',
                    "{$admin->full_name} added ".($added->count() === 1 ? $added->first()->full_name : "{$added->count()} officers")." to {$department->name}.");
                $this->tellPeople($added, $department, 'You joined a department',
                    "{$admin->full_name} added you to {$department->name}. You'll now receive its vouchers to review.");
            }

            return ['added' => $added->count(), 'head' => $head];
        });
    }

    /** Make an officer the head (they join first if they aren't a member yet). */
    public function setHead(Department $department, int $userId, bool $replaceHead, User $admin, ?string $ip): User
    {
        $company = AdminCompany::activeFor($admin, 'department changes');

        return DB::transaction(function () use ($department, $userId, $replaceHead, $admin, $ip, $company) {
            $department = $this->lockOpen($department);
            $person = $this->eligible($company, [$userId])->first();
            if ($this->join($department, $person, $admin)) {
                $this->audit($admin, $department, 'department_members_added', null, ['name' => $department->name, 'people' => [$person->full_name]], $ip);
            }

            return $this->makeHead($department, $person, $replaceHead, $admin, $ip);
        });
    }

    /** "Remove as head": the department has no head; the officer stays a member. */
    public function clearHead(Department $department, User $admin, ?string $ip): void
    {
        AdminCompany::activeFor($admin, 'department changes');

        DB::transaction(function () use ($department, $admin, $ip) {
            $department = Department::whereKey($department->id)->lockForUpdate()->firstOrFail();
            if ($department->head_user_id === null) {
                throw new ApiException("{$department->name} has no head right now.", 'DEPARTMENT_HAS_NO_HEAD', 409);
            }
            $old = $department->head_user_id;
            $department->forceFill(['head_user_id' => null])->save();
            $this->audit($admin, $department, 'department_head_changed', ['head_user_id' => $old], ['name' => $department->name, 'head_user_id' => null], $ip);
        });
    }

    /** "Remove from department": they leave THIS team only (and stop being its head). Inactive people can be removed too. */
    public function remove(Department $department, int $userId, User $admin, ?string $ip): void
    {
        $company = AdminCompany::activeFor($admin, 'department changes');

        DB::transaction(function () use ($department, $userId, $admin, $ip, $company) {
            $department = Department::whereKey($department->id)->lockForUpdate()->firstOrFail();
            $person = User::whereKey($userId)->lockForUpdate()->first();
            $row = DB::table('department_members')->where('department_id', $department->id)->where('user_id', $userId);
            if (! $person || ! $row->exists()) {
                throw new ApiException('This officer isn’t in this department any more.', 'NOT_A_MEMBER', 409);
            }

            $row->delete();
            $wasHead = $department->head_user_id === $person->id;
            if ($wasHead) {
                $department->forceFill(['head_user_id' => null])->save();
            }

            $this->audit($admin, $department, 'department_member_removed', ['department_id' => $department->id],
                ['name' => $department->name, 'person' => $person->full_name, 'was_head' => $wasHead], $ip);
            $this->tellOtherAdmins($admin, $company, 'Officer removed from a department',
                "{$admin->full_name} removed {$person->full_name} from {$department->name}.");
            $this->tellPeople(collect([$person]), $department, 'You left a department',
                "{$admin->full_name} removed you from {$department->name}. Its vouchers no longer come to you.");
        });
    }

    /**
     * The shared head rule for "Add department" / "Edit department" too: the head must be an eligible officer and
     * becomes a member. Call inside a transaction (after the department row exists).
     */
    public function placeHeadInto(Department $department, ?int $headId, User $admin, ?string $ip): void
    {
        if (! $headId) {
            return;
        }
        $company = AdminCompany::activeFor($admin, 'department changes');
        $person = $this->eligible($company, [$headId], 'head_user_id')->first();
        if ($this->join($department, $person, $admin)) {
            $this->audit($admin, $department, 'department_members_added', null, ['name' => $department->name, 'people' => [$person->full_name]], $ip);
        }
    }

    /**
     * Who may be added to the Admin's departments: active officers of the company, or of another company with
     * accepted access to it. The query the picker, the form validation and this class share.
     */
    public static function eligibleQuery(int $companyId)
    {
        return User::query()
            ->where('role', DepartmentTeam::MEMBER_ROLE)
            ->where('is_active', true)->where('access_status', '!=', 'rejected')
            ->where(fn ($q) => $q->where('company_id', $companyId)
                ->orWhereIn('id', DB::table('user_company_access')->where('company_id', $companyId)
                    ->where('granted_status', 'accepted')->select('user_id')));
    }

    // ------------------------------------------------------------------ the rules

    private function lockOpen(Department $department): Department
    {
        $department = Department::whereKey($department->id)->lockForUpdate()->firstOrFail();
        if (! $department->is_active) {
            throw new ApiException("{$department->name} is deactivated. Reactivate it before adding officers.", 'DEPARTMENT_INACTIVE', 409);
        }

        return $department;
    }

    /** Eligible officers, locked; 422 naming the field when someone isn't (any more). */
    private function eligible(Company $company, array $ids, string $field = 'user_ids'): Collection
    {
        $people = self::eligibleQuery($company->id)->whereKey($ids)->lockForUpdate()->get();

        if ($people->count() !== count($ids)) {
            $message = 'Only active Accounting Officers of your company can be in a department. Refresh the list and try again.';
            throw new ApiException($message, 'VALIDATION_FAILED', 422, [$field => [$message]]);
        }

        return $people;
    }

    /** Adds the membership; false if they were already a member. */
    private function join(Department $department, User $person, User $admin): bool
    {
        return DB::table('department_members')->insertOrIgnore([
            'department_id' => $department->id,
            'user_id' => $person->id,
            'added_by' => $admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]) > 0;
    }

    private function makeHead(Department $department, User $person, bool $replaceHead, User $admin, ?string $ip): User
    {
        if ($department->head_user_id === $person->id) {
            return $person;
        }
        if ($department->head_user_id !== null && ! $replaceHead) {
            $current = User::find($department->head_user_id);
            throw new ApiException(
                ($current ? "{$current->full_name} is" : 'Someone else is')." already the head of {$department->name}. Confirm to replace them.",
                'DEPARTMENT_HAS_HEAD', 409);
        }

        $old = $department->head_user_id;
        $department->forceFill(['head_user_id' => $person->id])->save();
        $this->audit($admin, $department, 'department_head_changed', ['head_user_id' => $old],
            ['name' => $department->name, 'head_user_id' => $person->id, 'head' => $person->full_name], $ip);

        return $person;
    }

    private function audit(User $admin, Department $department, string $action, ?array $old, array $new, ?string $ip): void
    {
        // who is on a team decides whose queue a voucher is in: the officers' cached counts are out of date
        LiveCounts::companyChanged($department->company_id);
        AuditTrail::record([
            'user_id' => $admin->id,
            'company_id' => $department->company_id,
            'department_id' => $department->id,
            'action' => $action,
            'table_name' => 'departments',
            'record_id' => $department->id,
            'old_values' => $old,
            'new_values' => $new,
            'ip_address' => $ip,
        ]);
    }

    private function tellOtherAdmins(User $admin, Company $company, string $title, string $message): void
    {
        User::where('role', 'admin')->where('company_id', $company->id)->whereKeyNot($admin->id)->pluck('id')
            ->each(fn (int $id) => Notification::create([
                'recipient_id' => $id, 'type' => 'department_alert', 'title' => $title, 'message' => $message,
            ]));
    }

    private function tellPeople(Collection $people, Department $department, string $title, string $message): void
    {
        $people->each(fn (User $p) => Notification::create([
            'recipient_id' => $p->id, 'type' => 'department_alert', 'title' => $title, 'message' => $message,
        ]));
    }
}
