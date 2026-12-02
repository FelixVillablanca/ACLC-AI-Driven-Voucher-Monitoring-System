<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Domain\AI\AiOverview;
use App\Domain\AI\Ml\MlClient;
use App\Domain\Audit\AuditTrail;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Jobs\TrainAiModels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * The AI part of Global settings for the Super Admin (Phase 5, 2026-11-30; Framer BfnusLHkd):
 *   GET  /superadmin/ai          service, models per company, last 30 days' checks, "Test on last 30 days", retrain state
 *   POST /superadmin/ai/retrain  "Retrain now" (202): both models of every company, in the background
 *        409 ML_NOT_CONFIGURED (no ML service) · 409 RETRAIN_IN_PROGRESS (one is already running)
 */
class AiController extends Controller
{
    public function show(AiOverview $overview): JsonResponse
    {
        return response()->json(['data' => $overview->get()]);
    }

    public function retrain(Request $request, MlClient $ml, AiOverview $overview): JsonResponse
    {
        if (! $ml->configured()) {
            throw new ApiException('The ML service isn’t set up on this server (ML_SERVICE_URL), so there is nothing to retrain.', 'ML_NOT_CONFIGURED', 409);
        }
        // 30 minutes at most: if a worker dies mid-way, the lock frees itself
        if (! Cache::add(AiOverview::RETRAIN_LOCK, true, now()->addMinutes(30))) {
            throw new ApiException('Retraining is already running. You’ll get a notice when it finishes.', 'RETRAIN_IN_PROGRESS', 409);
        }

        $user = $request->user();
        Cache::forever(AiOverview::RETRAIN_KEY, [
            'requested_at' => now()->toIso8601String(),
            'requested_by' => trim("{$user->first_name} {$user->last_name}"),
        ]);
        AuditTrail::record([
            'user_id' => $user->id, 'company_id' => null, 'action' => 'ai_retrain_requested',
            'table_name' => 'ai_models', 'record_id' => null, 'new_values' => ['models' => ['category_classifier', 'anomaly_isolation_forest']],
            'ip_address' => $request->ip(),
        ]);
        TrainAiModels::dispatch($user->id);

        return response()->json(['data' => $overview->get()], 202);
    }
}
