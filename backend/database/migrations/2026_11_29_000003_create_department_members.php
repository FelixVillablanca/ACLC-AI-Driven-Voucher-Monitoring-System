<?php

use App\Domain\Audit\AuditTrail;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Departments become officer teams (user decisions 2026-11-29).
 *
 * 1. department_members: which Accounting Officers belong to which department. An officer may be in several.
 *    Today's officers keep their users.department_id as their first membership. users.department_id itself is left
 *    as it was (the code stops reading it), so a rollback loses nothing; a later clean-up migration can drop it.
 * 2. A department head must be one of its officer members: heads who aren't are cleared (one audit row each, by System).
 *    Rolling back does NOT bring those heads back.
 * 3. budget_change_requests also holds a proposal for a NEW yearly budget (kind 'allocate', no allocation yet), so
 *    every budget and every change waits for a Supervisor. department_id + fiscal_year say which budget it is.
 * 4. audit_logs.department_id: which department an entry is about (the department Activity page). It is NOT part of
 *    the tamper fingerprint (AuditTrail::fingerprint), so filling it in for old rows keeps them "untouched".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('department_members', function (Blueprint $t) {
            $t->id();
            $t->foreignId('department_id')->constrained('departments')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();

            $t->unique(['department_id', 'user_id'], 'department_members_department_user_unique');
            $t->index('user_id', 'department_members_user_index');
        });

        Schema::table('audit_logs', function (Blueprint $t) {
            $t->unsignedBigInteger('department_id')->nullable()->after('company_id')
                ->comment('The department this entry is about (department Activity page); not in the fingerprint');
            $t->index(['department_id', 'created_at'], 'audit_logs_department_created_index');
        });

        $now = now();
        DB::table('users')->where('role', 'accounting_officer')->whereNotNull('department_id')
            ->whereIn('department_id', DB::table('departments')->select('id'))
            ->orderBy('id')->get(['id', 'department_id'])
            ->each(fn ($u) => DB::table('department_members')->insert([
                'department_id' => $u->department_id, 'user_id' => $u->id, 'created_at' => $now, 'updated_at' => $now,
            ]));

        // Heads who aren't officer members of their own department stop being head
        DB::table('departments')->whereNotNull('head_user_id')
            ->whereNotExists(fn ($q) => $q->from('department_members')
                ->whereColumn('department_members.department_id', 'departments.id')
                ->whereColumn('department_members.user_id', 'departments.head_user_id'))
            ->orderBy('id')->get(['id', 'company_id', 'name', 'head_user_id'])
            ->each(function ($d) {
                DB::table('departments')->where('id', $d->id)->update(['head_user_id' => null]);
                AuditTrail::record([
                    'company_id' => $d->company_id,
                    'action' => 'department_head_changed',
                    'table_name' => 'departments',
                    'record_id' => $d->id,
                    'old_values' => ['head_user_id' => $d->head_user_id],
                    'new_values' => ['name' => $d->name, 'head_user_id' => null,
                        'reason' => 'Departments now have officer members only; the head must be one of them'],
                ]);
            });

        Schema::table('budget_change_requests', function (Blueprint $t) {
            $t->enum('kind', ['allocate', 'change'])->default('change')->after('company_id')
                ->comment('allocate = a proposed NEW yearly budget (no allocation yet); change = edit an existing one');
            $t->foreignId('department_id')->nullable()->after('kind')->constrained('departments')->restrictOnDelete();
            $t->unsignedSmallInteger('fiscal_year')->nullable()->after('department_id');
            $t->unsignedBigInteger('budget_allocation_id')->nullable()->change();
            $t->decimal('current_budget', 15, 2)->nullable()->comment('The allocation when the request was made; NULL for a new budget')->change();
            $t->decimal('current_alert_pct', 5, 2)->nullable()->change();
            $t->index(['department_id', 'fiscal_year', 'status'], 'budget_change_requests_department_year_status_index');
        });
        DB::statement('UPDATE budget_change_requests r JOIN budget_allocations a ON a.id = r.budget_allocation_id
            SET r.department_id = a.department_id, r.fiscal_year = a.fiscal_year');

        $this->backfillAuditDepartments();
    }

    public function down(): void
    {
        // Each step checks first, so a rollback that stopped halfway can simply be run again
        if (Schema::hasColumn('audit_logs', 'department_id')) {
            Schema::table('audit_logs', function (Blueprint $t) {
                $t->dropIndex('audit_logs_department_created_index');
                $t->dropColumn('department_id');
            });
        }

        if (Schema::hasColumn('budget_change_requests', 'kind')) {
            DB::table('budget_change_requests')->where('kind', 'allocate')->delete();
            // the foreign key goes first: MariaDB won't drop an index a foreign key still uses
            Schema::table('budget_change_requests', fn (Blueprint $t) => $t->dropForeign(['department_id']));
            Schema::table('budget_change_requests', function (Blueprint $t) {
                $t->dropIndex('budget_change_requests_department_year_status_index');
                $t->dropColumn(['kind', 'department_id', 'fiscal_year']);
            });
        }
        DB::table('budget_change_requests')->whereNull('current_budget')->update(['current_budget' => 0]);
        DB::table('budget_change_requests')->whereNull('current_alert_pct')->update(['current_alert_pct' => 0]);
        Schema::table('budget_change_requests', function (Blueprint $t) {
            $t->unsignedBigInteger('budget_allocation_id')->nullable(false)->change();
            $t->decimal('current_budget', 15, 2)->nullable(false)->comment('The allocation when the request was made')->change();
            $t->decimal('current_alert_pct', 5, 2)->nullable(false)->change();
        });

        Schema::dropIfExists('department_members');
    }

    private function backfillAuditDepartments(): void
    {
        $joins = [
            'vouchers' => 'JOIN vouchers x ON x.id = l.record_id SET l.department_id = x.department_id',
            'voucher_approvals' => 'JOIN voucher_approvals p ON p.id = l.record_id JOIN vouchers x ON x.id = p.voucher_id SET l.department_id = x.department_id',
            'cheques' => 'JOIN cheques c ON c.id = l.record_id JOIN vouchers x ON x.id = c.voucher_id SET l.department_id = x.department_id',
            'budget_allocations' => 'JOIN budget_allocations x ON x.id = l.record_id SET l.department_id = x.department_id',
            'budget_change_requests' => 'JOIN budget_change_requests x ON x.id = l.record_id SET l.department_id = x.department_id',
            'financial_reports' => 'JOIN financial_reports x ON x.id = l.record_id SET l.department_id = x.department_id',
            'ai_forecasts' => 'JOIN ai_forecasts x ON x.id = l.record_id SET l.department_id = x.department_id',
        ];
        foreach ($joins as $table => $join) {
            DB::update("UPDATE audit_logs l {$join} WHERE l.table_name = ? AND l.department_id IS NULL", [$table]);
        }
        DB::update("UPDATE audit_logs SET department_id = record_id WHERE table_name = 'departments' AND department_id IS NULL");
    }
};
