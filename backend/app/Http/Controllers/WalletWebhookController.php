<?php

namespace App\Http\Controllers;

use App\Http\Resources\TransactionResource;
use App\Models\Tag;
use App\Models\WalletWebhook;
use App\Services\Wallet\WalletWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Settings → Connections → Wallet webhook: the token (shown once), the default account, auto-matching
 * categories, and a one-click test through the same ingestion as a real phone request.
 */
class WalletWebhookController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $webhook = $this->webhook($request);

        return response()->json($webhook ? $webhook->status() : WalletWebhook::emptyStatus());
    }

    public function token(Request $request, WalletWebhookService $service): JsonResponse
    {
        $rotated = $this->webhook($request) !== null;
        ['webhook' => $webhook, 'token' => $token] = $service->issueToken($request->user());

        return response()->json([
            ...$webhook->status(),
            'token' => $token,
            'webhook_url' => WalletWebhook::urlBase() . '/' . $token,
            'message' => $rotated
                ? 'Token rotated. Update your phone automation — the old token no longer works.'
                : 'Webhook token created. Copy it now — it will not be shown again.',
        ], $rotated ? 200 : 201);
    }

    public function update(Request $request): JsonResponse
    {
        $webhook = $this->webhook($request);

        if (!$webhook) {
            return response()->json(['message' => 'Generate a webhook token first.'], 404);
        }

        $data = $request->validate([
            'enabled' => 'sometimes|boolean',
            'default_account_tag_id' => 'sometimes|nullable|integer',
            'auto_match_tags' => 'sometimes|boolean',
        ]);

        if (array_key_exists('default_account_tag_id', $data) && $data['default_account_tag_id'] !== null) {
            $isAccount = $request->user()->tags()
                ->whereKey((int) $data['default_account_tag_id'])
                ->where('role', Tag::ROLE_ACCOUNT)
                ->exists();

            if (!$isAccount) {
                throw ValidationException::withMessages(['default_account_tag_id' => 'Pick one of your accounts.']);
            }
        }

        $webhook->forceFill($data)->save();

        return response()->json([...$webhook->fresh()->status(), 'message' => 'Webhook settings saved!']);
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->webhook($request)?->delete();

        return response()->json([...WalletWebhook::emptyStatus(), 'message' => 'Webhook token revoked.']);
    }

    public function test(Request $request, WalletWebhookService $service): JsonResponse
    {
        $webhook = $this->webhook($request);

        if (!$webhook) {
            return response()->json(['message' => 'Generate a webhook token first.'], 404);
        }

        $result = $service->ingest($webhook, [
            'merchant' => 'Coffee',
            'amount' => 95,
            'type' => 'expense',
            'source' => 'test',
        ], true);

        return response()->json([
            'duplicate' => $result['duplicate'],
            'transaction' => new TransactionResource($result['transaction']),
            'matched' => $result['matched'],
            'status' => $webhook->fresh()->status(),
            'message' => $result['duplicate']
                ? 'A test transaction was already sent a moment ago.'
                : 'Test transaction created!',
        ], $result['duplicate'] ? 200 : 201);
    }

    private function webhook(Request $request): ?WalletWebhook
    {
        return WalletWebhook::query()->where('user_id', $request->user()->id)->first();
    }
}
