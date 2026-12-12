<?php

namespace App\Http\Controllers;

use App\Http\Resources\TransactionResource;
use App\Services\Wallet\WalletWebhookService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Public endpoint phones post payments to. Token: Authorization: Bearer, X-Webhook-Token, or the URL
 * path (/api/webhooks/wallet/{token}) for automation apps that can't set headers.
 */
class WalletWebhookIngestController extends Controller
{
    public function handle(Request $request, WalletWebhookService $service): JsonResponse
    {
        $token = $request->route('token')
            ?? $request->bearerToken()
            ?? $request->header('X-Webhook-Token')
            ?? $request->query('token');

        $webhook = $service->findByToken(is_string($token) ? $token : null);

        if (!$webhook) {
            return response()->json(['ok' => false, 'message' => 'Invalid or missing webhook token.'], 401);
        }

        if (!$webhook->enabled || $webhook->user?->isBlocked()) {
            return response()->json(['ok' => false, 'message' => 'This webhook is turned off in FundsFlow Settings.'], 403);
        }

        try {
            $result = $service->ingest($webhook, $this->payload($request));
        } catch (ValidationException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        } catch (AuthorizationException) {
            return response()->json(['ok' => false, 'message' => 'Not allowed.'], 403);
        }

        $transaction = $result['transaction'];

        return response()->json([
            'ok' => true,
            'duplicate' => $result['duplicate'],
            'message' => ($result['duplicate'] ? 'Already saved: ' : 'Saved: ') . $transaction->note . ' · ' . number_format((float) $transaction->amount, 2, '.', ''),
            'transaction' => new TransactionResource($transaction),
            'matched' => $result['matched'],
        ], $result['duplicate'] ? 200 : 201);
    }

    /**
     * JSON or form fields; a text/plain body (some Tasker / MacroDroid setups) is treated as notification text.
     *
     * @return array<string, mixed>
     */
    private function payload(Request $request): array
    {
        $payload = $request->except('token');

        if ($payload !== []) {
            return $payload;
        }

        $raw = trim((string) $request->getContent());

        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : ['text' => mb_substr($raw, 0, 1000)];
    }
}
