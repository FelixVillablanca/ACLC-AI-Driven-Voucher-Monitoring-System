<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Company bank list + "cheque number sent to the clerk" (user decisions 2026-11-29).
 *
 *   company_banks         the banks a company works with, kept by its Admin (Configuration → Categories → Banks).
 *                         Every bank field (voucher Bank transfer, saved payee, cheque) is a dropdown of this list.
 *                         Vouchers / payees / cheques store the bank NAME as text (no foreign key), so deleting or
 *                         renaming a bank never changes old records.
 *   notifications.type    + 'cheque_issued': the Supervisor entered the cheque number, the clerk is told.
 */
return new class extends Migration
{
    private const OLD_TYPES = "'voucher_approved','voucher_rejected','voucher_pending','anomaly_flagged','budget_alert',"
        ."'security_alert','access_changed','user_changed','department_alert','company_changed','system_alert',"
        ."'draft_expiry','support_request','voucher_returned','budget_change','report_ready','report_signoff','cheque_stale'";

    public function up(): void
    {
        Schema::create('company_banks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $t->string('name', 150)->comment('e.g. BDO Unibank');
            $t->string('code', 20)->nullable()->comment('Optional short name, e.g. BDO');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();

            // letter case is ignored by the collation, so "bdo" and "BDO" count as the same name
            $t->unique(['company_id', 'name'], 'company_banks_company_name_unique');
            $t->unique(['company_id', 'code'], 'company_banks_company_code_unique'); // several NULL codes are fine
        });

        DB::statement('ALTER TABLE `notifications` MODIFY `type` ENUM('.self::OLD_TYPES.",'cheque_issued') NOT NULL");
    }

    public function down(): void
    {
        DB::table('notifications')->where('type', 'cheque_issued')->delete();
        DB::statement('ALTER TABLE `notifications` MODIFY `type` ENUM('.self::OLD_TYPES.') NOT NULL');
        Schema::dropIfExists('company_banks');
    }
};
