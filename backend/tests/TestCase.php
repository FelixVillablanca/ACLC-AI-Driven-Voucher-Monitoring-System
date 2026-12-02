<?php

namespace Tests;

use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Safety guard: tests wipe and refill the database (RefreshDatabase), so they
     * must NEVER run against the real one. This runs before any test trait, so
     * the check happens before anything is wiped. If the database name doesn't
     * end in "_testing" (e.g. because `php artisan config:cache` froze the real
     * DB settings), it stops immediately.
     */
    protected function setUpTraits()
    {
        $database = config('database.connections.'.config('database.default').'.database');

        if (! str_ends_with((string) $database, '_testing')) {
            throw new RuntimeException(
                "Refusing to run tests on database [{$database}]. Tests must use a *_testing database. ".
                'Run `php artisan config:clear` and check phpunit.xml.'
            );
        }

        return parent::setUpTraits();
    }

    /**
     * Every test request starts fresh, like a real one: "scoped" services (e.g. the SystemSettings read once per
     * request, Phase 7 N+1 fix) are forgotten, so a setting a test writes straight into the database is seen.
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app->forgetScopedInstances();

        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        // Endpoint coverage (Phase 7, 2026-11-30): `ROUTE_LOG=<file> php artisan test` writes the route each test
        // request reached, so you can list the API routes no test calls (235 of 235 on 2026-11-30). Off otherwise.
        if ($log = getenv('ROUTE_LOG')) {
            $route = $this->app['router']->current();
            file_put_contents($log, ($route ? implode('|', $route->methods()).' '.$route->uri() : 'NONE '.$uri)."\n", FILE_APPEND);
        }

        return $response;
    }

    /**
     * Puts an officer on department teams (department_members, 2026-11-29): only a department's officers receive
     * and review its vouchers, and a voucher can't be submitted to a department with none.
     */
    protected function onTeam(User $officer, int|Department ...$departments): User
    {
        foreach ($departments as $department) {
            DB::table('department_members')->insertOrIgnore([
                'department_id' => $department instanceof Department ? $department->id : $department,
                'user_id' => $officer->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $officer;
    }

    /**
     * Adds banks to a company's bank list (Admin → Categories → Banks, 2026-11-29): every bank field (voucher Bank
     * transfer, payee, cheque) must pick one of them.
     */
    protected function withBanks(int|Company $company, string ...$names): void
    {
        foreach ($names as $name) {
            DB::table('company_banks')->insertOrIgnore([
                'company_id' => is_int($company) ? $company : $company->id, 'name' => $name, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
