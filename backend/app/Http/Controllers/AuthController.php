<?php

namespace App\Http\Controllers;

use App\Actions\Auth\AuthenticateTelegramWebAppAction;
use App\Actions\Auth\LinkTelegramWebAppAction;
use App\Actions\Campaigns\AttributeUserAction;
use App\Models\Identity;
use App\Models\User;
use App\Support\AppSettings;
use App\Support\CampaignToken;
use App\Support\TelegramCode;
use App\Support\UserAnalytics;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

class AuthController extends Controller
{
    private const MAX_AUTH_TOKENS = 5;

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            // rfc only: a DNS lookup on every attempt makes login depend on the resolver.
            'email' => 'required|string|max:255|email:rfc',
            'password' => 'required|string|min:8',
        ]);

        $user = User::where('email', $data['email'])->first();

        if (!$user || !Hash::check($data['password'], $user->password)) {
            abort(401, 'Invalid credentials');
        }

        return response()->json([
            'user' => $user->load('identities'),
            'token' => $this->issueAuthToken($user),
        ]);
    }

    public function register(Request $request, AppSettings $settings): JsonResponse
    {
        // Admin → Settings → "New registrations": existing accounts can still sign in.
        abort_unless($settings->registrationEnabled(), 403, 'New sign-ups are currently closed.');

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|max:255|email:dns,rfc|unique:users',
            'password' => 'required|string|min:8',
            'source' => 'sometimes|nullable|string|max:255',
            // Campaign token the landing left in localStorage (optional, ignored when unknown).
            'campaign' => 'sometimes|nullable|string|max:64',
        ]);

        $source = $data['source'] ?? null;
        $campaign = $data['campaign'] ?? null;
        unset($data['source'], $data['campaign']);

        $user = new User($data);
        $user->password_set_at = now();
        $user->save();
        $attribution = app(AttributeUserAction::class)->execute($user, is_string($campaign) ? $campaign : null, 'email');
        UserAnalytics::signedUp($user, 'email', (is_string($source) ? $source : null) ?? $attribution?->sourceLabel());

        return response()->json([
            'user' => $user->load('identities'),
            'token' => $this->issueAuthToken($user),
        ], 201);
    }

    /**
     * Email a password reset link. Same answer whether or not the email has an account (and
     * when the broker throttles or the mailer fails), so the endpoint can't be used to probe emails.
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|string|max:255|email:rfc',
        ]);

        try {
            Password::broker()->sendResetLink(['email' => $data['email']]);
        } catch (Throwable $e) {
            report($e);
        }

        return response()->json([
            'message' => 'If an account exists for this email, a reset link is on its way.',
        ]);
    }

    /**
     * Set a new password from an emailed token (expires per auth.passwords.users.expire).
     * Signs out existing web sessions; the user logs in again with the new password.
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => 'required|string|max:255',
            'email' => 'required|string|max:255|email:rfc',
            'password' => 'required|string|min:8|max:255',
        ]);

        $status = Password::broker()->reset($data, function (User $user, string $password): void {
            $user->forceFill(['password' => $password, 'password_set_at' => now()])->setRememberToken(Str::random(60));
            $user->save();
            $user->tokens()->where('name', 'auth_token')->delete();
        });

        // Unknown email and bad/expired token read the same.
        abort_unless($status === Password::PASSWORD_RESET, 422, 'This reset link is invalid or has expired.');

        return response()->json(['message' => 'Password updated.']);
    }

    public function loginWithTelegramCode(Request $request): JsonResponse
    {
        $data = $request->validate([
            // Users may paste the grouped form (K7QM-2XPA) or type it in lowercase.
            'code' => 'required|string|max:32',
        ]);

        $userId = TelegramCode::pull('telegram_login', $data['code']);

        if (!$userId) {
            abort(422, 'This code is invalid or has expired.');
        }

        $user = User::findOrFail($userId);

        return response()->json([
            'user' => $user->load('identities'),
            'token' => $this->issueAuthToken($user),
        ]);
    }

    public function loginWithTelegramWebApp(Request $request, AuthenticateTelegramWebAppAction $action): JsonResponse
    {
        $data = $request->validate([
            'initData' => 'required|string',
        ]);

        $result = $action->execute($data['initData']);

        if (isset($result['needs_auth'])) {
            return response()->json([
                'needs_auth' => true,
                'telegram' => $result['telegram'],
            ]);
        }

        /** @var User $user */
        $user = $result['user'];

        return response()->json([
            'user' => $user->load('identities'),
            'token' => $this->issueAuthToken($user),
        ]);
    }

    public function linkTelegramWebApp(Request $request, LinkTelegramWebAppAction $action): JsonResponse
    {
        $data = $request->validate([
            'initData' => 'required|string',
        ]);

        $user = $action->execute($request->user(), $data['initData']);

        return response()->json([
            'user' => $user,
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => $request->user()->load('identities'),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Logged out successfully!',
        ]);
    }

    public function redirectToProvider(Request $request, string $provider): RedirectResponse
    {
        abort_unless(in_array($provider, User::AUTH_PROVIDERS, true), 404);

        $response = Socialite::driver($provider)->stateless()->redirect();

        // The stateless flow keeps no session, so first-touch values ride in short-lived cookies on this
        // API host until the callback. Set on the response itself: the API middleware stack has no
        // queued-cookie middleware, so cookie()->queue() would never reach the browser.
        $source = UserAnalytics::sanitizeSource($request->query('source'));
        // Campaign token from the landing (?c=), see App\Actions\Campaigns\AttributeUserAction.
        $campaign = $request->query('c');

        foreach (array_filter([
            'ff_signup_source' => $source,
            'ff_campaign' => is_string($campaign) && CampaignToken::isValid($campaign) ? $campaign : null,
        ]) as $name => $value) {
            $response->withCookie(cookie($name, $value, 20, '/', null, $request->isSecure(), true, false, 'lax'));
        }

        return $response;
    }

    public function handleProviderCallback(Request $request, string $provider): RedirectResponse|JsonResponse
    {
        abort_unless(in_array($provider, User::AUTH_PROVIDERS, true), 404);

        $frontend = rtrim((string) config('app.frontend_url'), '/');

        try {
            $socialUser = Socialite::driver($provider)->stateless()->user();
            $providerId = (string) $socialUser->getId();
            $email = $socialUser->getEmail();

            if (!$email) {
                return redirect($frontend . '#auth_error=' . urlencode('Email is required from provider'));
            }

            $meta = [
                'name' => $socialUser->getName(),
                'nickname' => $socialUser->getNickname(),
                'avatar' => $socialUser->getAvatar(),
            ];

            $identity = Identity::where('provider', $provider)->where('external_id', $providerId)->first();

            if ($identity) {
                $identity->update(['meta' => $meta]);
                $user = $identity->user;
            } else {
                // The provider vouches for control of this email, so an
                // existing account with the same email is linked rather
                // than blocked.
                $user = User::where('email', $email)->first();

                if (!$user) {
                    if (!app(AppSettings::class)->registrationEnabled()) {
                        return redirect($frontend . '#auth_error=' . urlencode('New sign-ups are currently closed'));
                    }

                    $user = User::create([
                        'name' => $socialUser->getName() ?: strstr($email, '@', true),
                        'email' => $email,
                        'password' => str()->random(32),
                    ]);
                    $campaign = $request->cookie('ff_campaign');
                    $attribution = app(AttributeUserAction::class)->execute($user, is_string($campaign) ? $campaign : null, $provider);
                    UserAnalytics::signedUp($user, $provider, $request->cookie('ff_signup_source') ?? $attribution?->sourceLabel());
                }

                $user->identities()->create([
                    'provider' => $provider,
                    'external_id' => $providerId,
                    'meta' => $meta,
                ]);
            }

            if ($user->isBlocked()) {
                return redirect($frontend . '#auth_error=' . urlencode('Account blocked'));
            }

            return redirect($frontend . '#token=' . urlencode($this->issueAuthToken($user)));
        } catch (Exception $e) {
            report($e);

            return redirect($frontend . '#auth_error=' . urlencode('Authentication failed'));
        }
    }

    private function issueAuthToken(User $user): string
    {
        abort_if($user->isBlocked(), 403, 'Account blocked');

        $existing = $user->tokens()
            ->where('name', 'auth_token')
            ->orderBy('created_at')
            ->get();

        $overflow = $existing->count() - (self::MAX_AUTH_TOKENS - 1);

        if ($overflow > 0) {
            $existing->take($overflow)->each->delete();
        }

        return $user->createToken('auth_token', ['*'], now()->addDays(30))->plainTextToken;
    }
}
