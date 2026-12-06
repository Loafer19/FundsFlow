<?php

namespace App\Channels\Telegram\Handlers;

use App\Actions\Campaigns\AttributeUserAction;
use App\Actions\Identities\GenerateTelegramLinkCodeAction;
use App\Channels\Telegram\TelegramClient;
use App\Channels\Telegram\TelegramCopy;
use App\Channels\Telegram\TelegramSupport;
use App\Channels\Telegram\Widgets\TelegramWidgetSync;
use App\Models\Identity;
use App\Models\User;
use App\Support\AppSettings;
use App\Support\CampaignToken;
use App\Support\TelegramCode;
use App\Support\UserActivity;
use App\Support\UserAnalytics;

class AuthHandler
{
    private const UNLINK_REFUSED = "Can't unlink: Telegram is your only way to sign in. Set a password in FundsFlow → Settings, or link Google or GitHub first";

    public function __construct(
        private readonly TelegramClient $client,
        private readonly TelegramSupport $support,
        private readonly TelegramWidgetSync $widgetSync,
    ) {}

    /**
     * @param array<string, mixed> $message
     */
    public function handleStart(array $message): void
    {
        $chatId = $message['chat']['id'];
        $payload = trim(substr(trim($message['text']), strlen('/start')));

        // "c_<token>" comes from the landing (campaign attribution), not from a link code: it only
        // matters for a brand-new account, and everything else behaves as a plain /start.
        $campaign = CampaignToken::fromStartPayload($payload);

        if ($campaign !== null) {
            $payload = '';
        }

        if ($this->support->resolveUser($chatId)) {
            $this->support->sendWelcome($chatId, "👋 You're all set, this chat is linked to your FundsFlow account");

            return;
        }

        $meta = [
            'username' => $message['from']['username'] ?? null,
            'first_name' => $message['from']['first_name'] ?? null,
        ];

        if ($payload !== '' && TelegramCode::normalize($payload) !== null) {
            $this->linkToExistingAccount($chatId, $payload, $meta);

            return;
        }

        $this->registerNewAccount($chatId, $meta, $payload !== '' ? $payload : null, $campaign);
    }

    /**
     * @param array<string, mixed> $meta
     */
    public function linkToExistingAccount(int|string $chatId, string $code, array $meta): void
    {
        // Deep-link payload or a typed "/start k7qm-2xpa": both normalise to the same code.
        $userId = TelegramCode::pull(GenerateTelegramLinkCodeAction::CACHE_PREFIX, $code);

        if (!$userId) {
            $this->client->sendMessage(
                $chatId,
                'This link has expired. Get a new one from FundsFlow → Settings → Accounts, '
                    . 'or send /start with no link to create a new account.',
            );

            return;
        }

        $user = User::find($userId);

        if (!$user) {
            $this->client->sendMessage($chatId, 'That account no longer exists. Send /start to create a new one');

            return;
        }

        $user->identities()->create([
            'provider' => 'telegram',
            'external_id' => (string) $chatId,
            'meta' => $meta,
        ]);

        $this->support->sendWelcome($chatId, '✅ Linked to your FundsFlow account');
    }

    /**
     * @param array<string, mixed> $meta
     */
    public function registerNewAccount(int|string $chatId, array $meta, ?string $source = null, ?string $campaign = null): void
    {
        $email = "telegram-{$chatId}@fundsflow.invalid";
        $previous = User::where('email', $email)->first();

        // /unlink keeps the account, so its synthetic email still exists. Only
        // the bot creates .invalid emails (signup and credentials require a
        // DNS-valid domain), so this account came from this very chat: link it back.
        if ($previous && !$previous->identities()->where('provider', 'telegram')->exists()) {
            $previous->identities()->create([
                'provider' => 'telegram',
                'external_id' => (string) $chatId,
                'meta' => $meta,
            ]);

            $this->support->sendWelcome($chatId, '✅ Linked back to your FundsFlow account');

            return;
        }

        // Admin → Settings → "New registrations" off: only linking an existing account works.
        if (!app(AppSettings::class)->registrationEnabled()) {
            $this->client->sendMessage(
                $chatId,
                'New sign-ups are currently closed. If you already have a FundsFlow account, '
                    . 'open FundsFlow → Settings → Accounts and link Telegram from there.',
            );

            return;
        }

        $user = User::create([
            'name' => $meta['first_name'] ?: 'Telegram User',
            // The old account now belongs to another Telegram chat; don't collide with its email.
            'email' => $previous ? 'telegram-' . $chatId . '-' . str()->lower(str()->random(6)) . '@fundsflow.invalid' : $email,
            'password' => str()->random(32),
        ]);

        $user->identities()->create([
            'provider' => 'telegram',
            'external_id' => (string) $chatId,
            'meta' => $meta,
        ]);

        $attribution = app(AttributeUserAction::class)->execute($user, $campaign, 'telegram');
        UserAnalytics::signedUp($user, 'telegram', $source ?? $attribution?->sourceLabel());
        UserActivity::touch($user);

        $this->support->sendWelcome($chatId, '👋 Welcome to FundsFlow, your account is ready', newAccount: true);
    }

    public function sendWebsiteLoginCode(User $user, int|string $chatId): void
    {
        $code = TelegramCode::issue('telegram_login', $user->id, now()->addMinutes(10));
        $display = TelegramCode::format($code);

        $frontend = rtrim((string) config('app.frontend_url'), '/');
        $loginUrl = $frontend . '/?telegram_code=' . rawurlencode($code);

        $this->client->sendMessage(
            $chatId,
            "Web login code:\n<code>{$display}</code>\n\nOpen FundsFlow to sign in automatically, or copy the code. Valid 10 minutes.",
            [
                'inline_keyboard' => [
                    [['text' => 'Open FundsFlow', 'url' => $loginUrl]],
                    [['text' => 'Copy code', 'copy_text' => ['text' => $display]]],
                ],
            ],
            'HTML',
        );
    }

    /**
     * /unlink asks first, and is refused when Telegram is the account's last way to sign in
     * (same rule as Unlink in the web Settings → Accounts).
     */
    public function handleUnlink(int|string $chatId): void
    {
        $identity = $this->support->resolveIdentity($chatId);

        if (!$identity) {
            $this->client->sendMessage($chatId, "This chat isn't linked to a FundsFlow account");

            return;
        }

        if (!$this->canUnlink($identity)) {
            $this->client->sendMessage($chatId, self::UNLINK_REFUSED);

            return;
        }

        $this->client->sendMessage($chatId, 'Unlink Telegram from your FundsFlow account? You can link it again from Settings → Accounts', [
            'inline_keyboard' => [[
                ['text' => '✅ Confirm', 'callback_data' => 'unlink:yes'],
                ['text' => '↩️ Cancel', 'callback_data' => 'unlink:no'],
            ]],
        ]);
    }

    public function handleUnlinkButton(int|string $chatId, ?int $messageId, string $callbackId, bool $confirmed): void
    {
        $identity = $this->support->resolveIdentity($chatId);

        if (!$identity) {
            $this->client->answerCallbackQuery($callbackId, TelegramCopy::NOT_LINKED);

            return;
        }

        if (!$confirmed) {
            $this->client->answerCallbackQuery($callbackId, 'Cancelled');
            $this->closeUnlinkPrompt($chatId, $messageId, '↩️ Cancelled, still linked');

            return;
        }

        if (!$this->canUnlink($identity)) {
            $this->client->answerCallbackQuery($callbackId, 'Not unlinked');
            $this->closeUnlinkPrompt($chatId, $messageId, self::UNLINK_REFUSED);

            return;
        }

        $identity->delete();
        $this->client->answerCallbackQuery($callbackId, 'Telegram unlinked!');
        $this->closeUnlinkPrompt($chatId, $messageId, '🔓 Unlinked. Your FundsFlow account remains on the website, but this chat is no longer connected');
    }

    public function handleMute(int|string $chatId, bool $muted): void
    {
        $identity = $this->support->resolveIdentity($chatId);

        if (!$identity) {
            $this->client->sendMessage($chatId, TelegramCopy::NOT_LINKED);

            return;
        }

        $identity->update(['meta' => [...($identity->meta ?? []), 'muted' => $muted]]);

        if ($identity->user) {
            $this->widgetSync->refreshNotifications($identity->user);
        }

        $this->client->sendMessage(
            $chatId,
            $muted ? '🔕 Notifications muted' : '🔔 Notifications on',
            ['inline_keyboard' => [[['text' => '⚙️ Notifications', 'callback_data' => 'notify:open']]]],
        );
    }

    private function canUnlink(Identity $identity): bool
    {
        return $identity->user !== null && $identity->user->loginMethodsWithout('telegram') >= 1;
    }

    private function closeUnlinkPrompt(int|string $chatId, ?int $messageId, string $text): void
    {
        $messageId
            ? $this->client->editMessageText($chatId, $messageId, $text)
            : $this->client->sendMessage($chatId, $text);
    }
}
