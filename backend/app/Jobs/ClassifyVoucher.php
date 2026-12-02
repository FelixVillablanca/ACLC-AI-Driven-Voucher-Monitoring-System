<?php

namespace App\Jobs;

use App\Domain\AI\Classification\SuggestCategory;
use App\Domain\AI\Classification\VoucherText;
use App\Domain\Vouchers\VoucherStatus as S;
use App\Models\Voucher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Automatic Classification after Submit (Phase 5, 2026-11-30): stores the model's category for the reviewers
 * (ai_category_suggestion = the category NAME at that moment, ai_category_confidence = %), so the review
 * pages can say "matches the AI" or "the AI would say Travel (82%)". Advisory only; never changes the category.
 * Nothing is stored when there's no model / no known words; the service being down retries (3 tries).
 */
class ClassifyVoucher implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(public int $voucherId) {}

    public function handle(SuggestCategory $suggest): void
    {
        $voucher = Voucher::find($this->voucherId);
        if (! $voucher || ! in_array($voucher->status, [S::Pending->value, S::UnderReview->value], true)) {
            return;
        }

        $lines = DB::table('voucher_line_items')->where('voucher_id', $voucher->id)->orderBy('sort_order')->pluck('description');
        $text = VoucherText::of($voucher->payee_name, $voucher->description, $voucher->purpose, $lines);
        $answer = $suggest->forText((int) $voucher->company_id, $text);

        if ($answer['status'] === 'unavailable') {
            $this->release($this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)]); // try again later

            return;
        }
        if (! in_array($answer['status'], ['suggested', 'low_confidence'], true)) {
            return;
        }

        // straight to the table: the voucher's updated_at (the clerk's "was it changed?" check) stays as it is
        DB::table('vouchers')->where('id', $voucher->id)->update([
            'ai_category_suggestion' => $answer['category']['name'],
            'ai_category_confidence' => $answer['confidence'],
        ]);
    }
}
