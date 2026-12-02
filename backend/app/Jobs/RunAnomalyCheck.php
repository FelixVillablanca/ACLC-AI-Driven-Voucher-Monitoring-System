<?php

namespace App\Jobs;

use App\Domain\AI\Anomaly\AnomalyCheck;
use App\Domain\AI\Ml\MlServiceException;
use App\Domain\Audit\AuditTrail;
use App\Domain\Tenancy\Support\DepartmentTeam;
use App\Domain\Vouchers\VoucherStatus as S;
use App\Models\Notification;
use App\Models\Voucher;
use App\Support\LiveCounts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * The automatic check after a voucher is submitted (or resubmitted), in the background so Submit stays fast.
 * Writes the score, the reason, the signals and the source ('model' = the company's AI model took part,
 * Phase 5; 'rules' = plain rules only, while the company has too little history or the ML service is off) without touching
 * updated_at. Only while the voucher still waits for Accounting (`pending`). A newly flagged voucher
 * notifies the company's Accounting Officers (bell, type anomaly_flagged) and writes an audit row `voucher_flagged`
 * (by the system).
 */
class RunAnomalyCheck implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public function __construct(public int $voucherId) {}

    public function handle(AnomalyCheck $check): void
    {
        $voucher = Voucher::find($this->voucherId);
        if (! $voucher || $voucher->status !== S::Pending->value) {
            return;
        }

        // Phase 5 (2026-11-30): rules + the company's AI model. If the ML service is down, try again later;
        // the last try goes ahead with the rules only, so no voucher waits for the AI for long.
        try {
            $result = $check->check($voucher, fallbackWhenDown: $this->attempts() >= $this->tries);
        } catch (MlServiceException) {
            $this->release($this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)]);

            return;
        }
        $signals = array_map(fn ($s) => array_diff_key($s, ['weight' => true, 'reason' => true]), $result['signals']);

        DB::table('vouchers')->where('id', $voucher->id)->where('status', S::Pending->value)->update([
            'ai_anomaly_flag' => $result['flagged'] ? 1 : 0,
            'ai_anomaly_score' => $result['score'],
            'ai_anomaly_reason' => $result['flagged'] ? $result['reason'] : null,
            'ai_check_signals' => json_encode($signals),
            'ai_check_source' => $result['source'], // 'model' when the AI model scored it, else 'rules'
            'ai_checked_at' => now(),
        ]);
        LiveCounts::companyChanged($voucher->company_id); // a direct update: the "flagged" counts moved

        if ($result['flagged']) {
            // Audit trail (2026-11-27, Framer xqItzoFYK "System flagged …"): who = the system, no IP
            AuditTrail::record([
                'user_id' => null, 'company_id' => $voucher->company_id, 'action' => 'voucher_flagged',
                'table_name' => 'vouchers', 'record_id' => $voucher->id,
                'new_values' => ['voucher_number' => $voucher->voucher_number, 'score' => (string) $result['score'],
                    'reason' => $result['reason'], 'source' => $result['source']],
            ]);
            // the officers of the voucher's department (2026-11-29)
            collect(DepartmentTeam::recipientIds($voucher->company_id, $voucher->department_id))
                ->each(fn (int $id) => Notification::create([
                    'recipient_id' => $id,
                    'type' => 'anomaly_flagged',
                    'title' => "Flagged: {$voucher->voucher_number} needs a close look",
                    'message' => ($result['source'] === 'model' ? 'AI check' : 'Automatic check')." (score {$result['score']}): {$result['reason']}",
                    'voucher_id' => $voucher->id,
                ]));
        }
    }
}
