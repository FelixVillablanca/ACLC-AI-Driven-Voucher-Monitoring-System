<?php

namespace Tests\Feature\Api;

use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Officers in a department (departments = officer teams, user decisions 2026-11-29): only active Accounting Officers
 * who can work in the Admin's company, an officer may be in several departments (nobody is moved), one head per
 * department and the head is always a member, a role change or removed access takes them off the teams.
 *
 * Run:  php artisan test --filter=DepartmentPeopleTest
 */
class DepartmentPeopleTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/departments';

    private Company $apex;

    private User $admin;

    private Department $finance;

    private Department $hr;

    private User $maria;

    private User $jose;

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->apex = Company::factory()->create(['name' => 'Apex']);
        $this->admin = User::factory()->admin()->create(['company_id' => $this->apex->id]);
        $this->finance = Department::factory()->for($this->apex)->create(['name' => 'Finance', 'code' => 'FIN', 'head_user_id' => null]);
        $this->hr = Department::factory()->for($this->apex)->create(['name' => 'HR', 'code' => 'HR', 'head_user_id' => null]);
        $this->maria = User::factory()->officer()->create(['first_name' => 'Maria', 'last_name' => 'Lopez', 'company_id' => $this->apex->id]);
        $this->jose = User::factory()->officer()->create(['first_name' => 'Jose', 'last_name' => 'Ramos', 'company_id' => $this->apex->id]);
        $this->join($this->jose, $this->hr);
        $this->clerk = User::factory()->create(['first_name' => 'Carla', 'company_id' => $this->apex->id]); // a clerk
    }

    public function test_the_picker_lists_active_officers_not_in_the_department(): void
    {
        $other = Company::factory()->create();
        User::factory()->officer()->create(['first_name' => 'Nora', 'company_id' => $other->id]); // no access to Apex
        $guest = User::factory()->officer()->create(['first_name' => 'Gina', 'last_name' => 'Guest', 'company_id' => $other->id]);
        $guest->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']); // works at Apex too
        User::factory()->officer()->inactive()->create(['first_name' => 'Zed', 'company_id' => $this->apex->id]);
        $this->join(User::factory()->officer()->create(['first_name' => 'Ana', 'company_id' => $this->apex->id]), $this->finance);

        $res = $this->actingAs($this->admin)->getJson(self::URL."/{$this->finance->id}/candidates")->assertOk();

        // no clerk (Carla), no inactive, no outsider, nobody already in Finance; the officer with access is listed
        $this->assertSame(['Gina Guest', 'Jose Ramos', 'Maria Lopez'], collect($res->json('data'))->pluck('full_name')->all());
        $res->assertJsonPath('data.1.departments.0.name', 'HR')->assertJsonPath('meta.company_users', 4);
    }

    public function test_an_officer_can_be_in_several_departments_and_nobody_is_moved(): void
    {
        $this->hr->forceFill(['head_user_id' => $this->jose->id])->save();

        $this->actingAs($this->admin)
            ->postJson(self::URL."/{$this->finance->id}/people", ['user_ids' => [$this->maria->id, $this->jose->id], 'head_user_id' => $this->jose->id])
            ->assertOk()
            ->assertJsonPath('meta.added', 2)
            ->assertJsonPath('meta.head', 'Jose Ramos')
            ->assertJsonPath('data.people_count', 2);

        $this->assertEqualsCanonicalizing([$this->hr->id, $this->finance->id], $this->jose->departments()->pluck('departments.id')->all());
        $this->assertSame($this->jose->id, $this->finance->fresh()->head_user_id);
        $this->assertSame($this->jose->id, $this->hr->fresh()->head_user_id); // he still heads HR too
        $this->assertDatabaseHas('audit_logs', ['action' => 'department_members_added', 'record_id' => $this->finance->id, 'department_id' => $this->finance->id]);
        $this->assertDatabaseHas('notifications', ['recipient_id' => $this->maria->id, 'title' => 'You joined a department']);

        // adding someone who's already a member adds nobody
        $this->actingAs($this->admin)->postJson(self::URL."/{$this->finance->id}/people", ['user_ids' => [$this->maria->id]])
            ->assertOk()->assertJsonPath('meta.added', 0);
    }

    public function test_clerks_supervisors_and_admins_can_never_be_members_or_head(): void
    {
        $supervisor = User::factory()->supervisor()->create(['company_id' => $this->apex->id]);

        foreach ([$this->clerk, $supervisor, $this->admin] as $who) {
            $this->actingAs($this->admin)->postJson(self::URL."/{$this->finance->id}/people", ['user_ids' => [$who->id]])
                ->assertUnprocessable()->assertJsonValidationErrors(['user_ids']);
            $this->actingAs($this->admin)->postJson(self::URL."/{$this->finance->id}/head", ['user_id' => $who->id])->assertUnprocessable();
        }
        $this->actingAs($this->admin)->postJson(self::URL, ['name' => 'Legal', 'code' => 'LEG', 'head_user_id' => $this->clerk->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['head_user_id']);
        $this->assertDatabaseCount('department_members', 1); // only Jose in HR
    }

    public function test_one_head_only_replacing_needs_confirmation(): void
    {
        $this->actingAs($this->admin)->postJson(self::URL."/{$this->finance->id}/head", ['user_id' => $this->maria->id])->assertOk();
        $this->assertTrue($this->isMember($this->maria, $this->finance)); // the head is always a member

        $this->actingAs($this->admin)->postJson(self::URL."/{$this->finance->id}/head", ['user_id' => $this->jose->id])
            ->assertStatus(409)->assertJsonPath('code', 'DEPARTMENT_HAS_HEAD');
        $this->assertSame($this->maria->id, $this->finance->fresh()->head_user_id);

        $this->actingAs($this->admin)->postJson(self::URL."/{$this->finance->id}/head", ['user_id' => $this->jose->id, 'replace_head' => true])->assertOk();
        $this->assertSame($this->jose->id, $this->finance->fresh()->head_user_id);
        $this->assertTrue($this->isMember($this->maria, $this->finance)); // the old head stays a member
        $this->assertTrue($this->isMember($this->jose, $this->hr)); // and Jose is still in HR

        $this->actingAs($this->admin)->deleteJson(self::URL."/{$this->finance->id}/head")->assertOk();
        $this->assertNull($this->finance->fresh()->head_user_id);
        $this->actingAs($this->admin)->deleteJson(self::URL."/{$this->finance->id}/head")->assertStatus(409);
    }

    public function test_removing_an_officer_takes_them_off_this_team_only(): void
    {
        $this->join($this->jose, $this->finance);
        $this->actingAs($this->admin)->postJson(self::URL."/{$this->hr->id}/head", ['user_id' => $this->jose->id])->assertOk();

        $this->actingAs($this->admin)->deleteJson(self::URL."/{$this->hr->id}/people/{$this->jose->id}")->assertOk();

        $this->assertFalse($this->isMember($this->jose, $this->hr));
        $this->assertTrue($this->isMember($this->jose, $this->finance));
        $this->assertNull($this->hr->fresh()->head_user_id);
        $this->assertDatabaseHas('notifications', ['recipient_id' => $this->jose->id, 'title' => 'You left a department']);
        $this->actingAs($this->admin)->deleteJson(self::URL."/{$this->hr->id}/people/{$this->jose->id}")
            ->assertStatus(409)->assertJsonPath('code', 'NOT_A_MEMBER');
    }

    public function test_only_active_officers_and_open_departments(): void
    {
        $outsider = User::factory()->officer()->create(['company_id' => Company::factory()->create()->id]);
        $inactive = User::factory()->officer()->inactive()->create(['company_id' => $this->apex->id]);

        foreach ([$outsider, $inactive] as $who) {
            $this->actingAs($this->admin)->postJson(self::URL."/{$this->finance->id}/people", ['user_ids' => [$who->id]])
                ->assertUnprocessable()->assertJsonValidationErrors(['user_ids']);
        }
        $this->actingAs($this->admin)->postJson(self::URL."/{$this->finance->id}/people", ['user_ids' => []])->assertUnprocessable();

        $this->finance->forceFill(['is_active' => false])->save();
        $this->actingAs($this->admin)->postJson(self::URL."/{$this->finance->id}/people", ['user_ids' => [$this->maria->id]])
            ->assertStatus(409)->assertJsonPath('code', 'DEPARTMENT_INACTIVE');

        // another company's department is invisible
        $theirs = Department::factory()->for(Company::factory()->create())->create();
        $this->actingAs($this->admin)->postJson(self::URL."/{$theirs->id}/people", ['user_ids' => [$this->maria->id]])->assertNotFound();
        $this->assertFalse($this->isMember($this->maria, $theirs));
    }

    public function test_edit_department_head_joins_the_department_too(): void
    {
        $this->actingAs($this->admin)->patchJson(self::URL."/{$this->finance->id}", [
            'name' => 'Finance', 'code' => 'FIN', 'head_user_id' => $this->jose->id, 'updated_at' => $this->finance->updated_at->toIso8601String(),
        ])->assertOk();

        $this->assertTrue($this->isMember($this->jose, $this->finance));
        $this->assertTrue($this->isMember($this->jose, $this->hr)); // not moved
    }

    public function test_an_officer_who_changes_role_leaves_every_team(): void
    {
        $this->join($this->jose, $this->finance);
        $this->hr->forceFill(['head_user_id' => $this->jose->id])->save();

        $this->actingAs($this->admin)->patchJson("/api/v1/admin/users/{$this->jose->id}", [
            'first_name' => 'Jose', 'last_name' => 'Ramos', 'role' => 'supervisor_manager',
        ])->assertOk();

        $this->assertSame(0, $this->jose->departments()->count());
        $this->assertNull($this->hr->fresh()->head_user_id);
        $row = DB::table('audit_logs')->where('action', 'role_changed')->where('record_id', $this->jose->id)->first();
        $this->assertEqualsCanonicalizing(['Finance', 'HR'], json_decode($row->new_values, true)['left_departments']);
    }

    public function test_removing_company_access_takes_an_officer_off_that_companys_teams(): void
    {
        $guest = User::factory()->officer()->create(['company_id' => Company::factory()->create()->id]);
        $guest->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        $this->actingAs($this->admin)->postJson(self::URL."/{$this->finance->id}/people", ['user_ids' => [$guest->id]])->assertOk();

        $this->actingAs($this->admin)->postJson("/api/v1/admin/company-access/{$guest->id}/revoke")->assertOk();

        $this->assertFalse($this->isMember($guest, $this->finance));
    }

    public function test_a_new_officer_may_start_in_one_department_other_roles_may_not(): void
    {
        $base = ['first_name' => 'Rhea', 'last_name' => 'Valdez', 'password' => 'Str0ngPassw0rd!', 'department_id' => $this->finance->id];

        $this->actingAs($this->admin)->postJson('/api/v1/admin/users', [...$base, 'email_username' => 'rheaclerk', 'role' => 'accounting_clerk'])
            ->assertUnprocessable()->assertJsonValidationErrors(['department_id']);

        $res = $this->actingAs($this->admin)->postJson('/api/v1/admin/users', [...$base, 'email_username' => 'rhea', 'role' => 'accounting_officer'])
            ->assertCreated();
        $this->assertTrue($this->isMember(User::findOrFail($res->json('data.id')), $this->finance));
    }

    private function join(User $user, Department $department): void
    {
        DB::table('department_members')->insert(['department_id' => $department->id, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function isMember(User $user, Department $department): bool
    {
        return DB::table('department_members')->where('user_id', $user->id)->where('department_id', $department->id)->exists();
    }
}
