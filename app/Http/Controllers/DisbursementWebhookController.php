<?php

namespace App\Http\Controllers;

use App\Services\DisbursementWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DisbursementWebhookController extends Controller
{
    public function __construct(
        private readonly DisbursementWebhookService $webhookService,
    ) {}

    public function iris(Request $request): JsonResponse
    {
        $result = $this->webhookService->handleIrisWebhook(
            rawPayload: (string) $request->getContent(),
            payload: $request->all(),
            signatureHeader: $request->header('X-Iris-Signature'),
        );

        return response()->json($result, (int) ($result['http_status'] ?? 200));
    }
}
