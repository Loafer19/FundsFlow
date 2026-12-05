<?php

namespace App\Http\Controllers;

use App\Actions\Account\ExportAccountDataAction;
use App\Actions\Admin\DeleteUserAction;
use App\Actions\Monobank\DisconnectMonobankAction;
use App\Support\TelegramAiQuota;
use App\Support\UserAnalytics;
use App\Support\UserFormatter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AccountController extends Controller
{
    /** Old names PHP still accepts (and keeps as given) → the current id, matching the web app's list. */
    private const TIMEZONE_ALIASES = [
        'Europe/Kiev' => 'Europe/Kyiv',
        'Asia/Calcutta' => 'Asia/Kolkata',
        'Asia/Saigon' => 'Asia/Ho_Chi_Minh',
    ];

    public function __construct(
        private readonly ExportAccountDataAction $exportAccountData,
        private readonly TelegramAiQuota $aiQuota,
    ) {}

    public function updateCredentials(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'email' => [
                'required', 'string', 'max:255', 'email:dns,rfc',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'password' => 'required|string|min:8',
        ]);

        $user->fill($data);
        $user->password_set_at = now();
        $user->save();

        return response()->json([
            'user' => $user->load('identities'),
            'message' => 'Email and password saved successfully!',
        ]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'regex:/\S/'],
        ]);

        $user = $request->user();
        $user->update(['name' => trim($data['name'])]);

        return response()->json([
            'user' => $user->load('identities'),
        ]);
    }

    /**
     * Permanently delete the signed-in account and all its data. The email must be typed to confirm.
     */
    public function destroy(
        Request $request,
        DeleteUserAction $deleteUser,
        DisconnectMonobankAction $disconnectMonobank,
    ): JsonResponse {
        $user = $request->user();

        $data = $request->validate([
            'email' => 'required|string|max:255',
        ]);

        if (mb_strtolower(trim($data['email'])) !== mb_strtolower($user->email)) {
            throw ValidationException::withMessages(['email' => 'Type your account email to confirm.']);
        }

        try {
            // Stop the Monobank webhook first; the rows are removed with the account.
            $disconnectMonobank->execute($user);
            $deleteUser->executeForSelf($user);
        } catch (\DomainException $e) {
            abort(403, $e->getMessage());
        }

        return response()->json(['message' => 'Account deleted.']);
    }

    public function updateOnboarding(Request $request): JsonResponse
    {
        $data = $request->validate([
            'step' => 'required|string|in:welcome,telegram,completed,dismissed',
        ]);

        $user = $request->user();
        UserAnalytics::onboardingStep($user, $data['step']);

        return response()->json([
            'user' => $user->load('identities'),
        ]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $user = $request->user();

        // ICU still sends BC names (Europe/Kiev, Asia/Calcutta, Asia/Saigon). Store the canonical id.
        $timezone = $request->input('timezone');

        if (is_string($timezone) && $timezone !== '') {
            try {
                $name = (new \DateTimeZone($timezone))->getName();
                $request->merge(['timezone' => self::TIMEZONE_ALIASES[$name] ?? $name]);
            } catch (\Exception) {
                // validate() below rejects a name PHP does not know.
            }
        }

        // PATCH semantics: callers (e.g. MCP) may send only the keys they change.
        $data = $request->validate([
            // The lists the settings picker offers; MCP sends them too.
            'moneyFormat' => ['sometimes', 'string', Rule::in(UserFormatter::MONEY_FORMATS)],
            'dateFormat' => ['sometimes', 'string', Rule::in(UserFormatter::dateFormatKeys())],
            'decimals' => 'sometimes|boolean',
            'timezone' => 'sometimes|string|timezone:all_with_bc',
            // App theme (DaisyUI name); used by server-rendered report PDFs (Telegram send_report).
            'theme' => ['sometimes', 'string', 'regex:/^[a-z0-9-]{1,32}$/'],
            // Last app version whose "What's new" the user has seen (web footer dot + popup).
            'whatsNewSeen' => ['sometimes', 'string', 'regex:/^\d+\.\d+\.\d+$/'],
        ]);

        if (array_key_exists('decimals', $data)) {
            $data['decimals'] = (bool) $data['decimals'];
        }

        $user->preferences = array_merge($user->preferences ?? [], $data);

        $user->save();

        return response()->json([
            'user' => $user->load('identities'),
        ]);
    }

    public function aiQuota(Request $request): JsonResponse
    {
        return response()->json(
            $this->aiQuota->snapshot($request->user()),
        );
    }

    public function export(Request $request): JsonResponse
    {
        // Compact JSON (no pretty-print) — faster and smaller with large transaction sets.
        return response()->json(
            $this->exportAccountData->execute($request->user()),
            200,
            [],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    public function mcpTokenStatus(Request $request): JsonResponse
    {
        $token = $request->user()->tokens()->where('name', 'mcp')->latest('id')->first();

        return response()->json([
            'active' => $token !== null,
            'created_at' => $token?->created_at?->toIso8601String(),
        ]);
    }

    public function createMcpToken(Request $request): JsonResponse
    {
        $user = $request->user();

        $user->tokens()->where('name', 'mcp')->delete();

        $plainTextToken = $user->createToken('mcp')->plainTextToken;

        return response()->json([
            'token' => $plainTextToken,
            'created_at' => now()->toIso8601String(),
            'message' => 'MCP token created. Copy it now — it will not be shown again.',
        ]);
    }

    public function revokeMcpToken(Request $request): JsonResponse
    {
        $request->user()->tokens()->where('name', 'mcp')->delete();

        return response()->json([
            'message' => 'MCP token revoked.',
            'active' => false,
        ]);
    }
}
