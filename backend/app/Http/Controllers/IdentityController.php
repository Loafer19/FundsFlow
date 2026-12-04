<?php

namespace App\Http\Controllers;

use App\Actions\Identities\GenerateTelegramLinkCodeAction;
use App\Models\User;
use App\Support\TelegramCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IdentityController extends Controller
{
    public function telegramLinkCode(Request $request, GenerateTelegramLinkCodeAction $action): JsonResponse
    {
        $code = $action->execute($request->user());

        return response()->json([
            // Raw code goes into the t.me deep link; display is the grouped form.
            'code' => $code,
            'display' => TelegramCode::format($code),
        ]);
    }

    /**
     * Unlink Google, GitHub or Telegram. Refused when it would leave no way to sign in:
     * the account needs a password of its own or another linked provider.
     */
    public function destroy(Request $request, string $provider): JsonResponse
    {
        abort_unless(in_array($provider, [...User::AUTH_PROVIDERS, 'telegram'], true), 404);

        $user = $request->user();
        $identity = $user->identities()->where('provider', $provider)->first();

        abort_unless($identity, 404, 'This login is not linked.');

        if ($user->loginMethodsWithout($provider) < 1) {
            abort(422, 'Set a password or link another login first, so you can still sign in.');
        }

        $identity->delete();

        return response()->json([
            'user' => $user->load('identities'),
            'message' => 'Login unlinked.',
        ]);
    }
}
