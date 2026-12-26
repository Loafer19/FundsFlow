<?php

namespace App\Channels\Telegram;

use App\Models\Identity;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Gentle evening reminder when a user hasn't logged any transaction for 3 days.
 * Opt-in per chat via /notifications (meta inactivity_nudge), sent from the user's
 * local 20:00 on (hourly scheduler run), at most once per calendar day.
 */
class InactivityNudge
{
    public const LOCAL_HOUR = 20;

    public const INACTIVE_DAYS = 3;

    public function __construct(
        private readonly TelegramClient $client,
    ) {}

    /**
     * @return int nudges sent
     */
    public function sendDue(): int
    {
        $sent = 0;

        $identities = Identity::query()
            ->where('provider', 'telegram')
            ->with('user')
            ->get();

        foreach ($identities as $identity) {
            $user = $identity->user;

            if (!$user instanceof User || $user->isBlocked() || !$this->enabledFor($identity)) {
                continue;
            }

            $now = $user->nowInTimezone();

            if ($now->hour < self::LOCAL_HOUR) {
                continue;
            }

            $today = $now->toDateString();

            if (!$this->isInactive($user, $now)) {
                continue;
            }

            if (!Cache::add($this->sentKey($identity, $today), true, now()->addDays(2))) {
                continue;
            }

            try {
                $this->client->sendMessage(
                    $identity->external_id,
                    "👋 You haven't logged any transactions in the last " . self::INACTIVE_DAYS . ' days.
'
                        . 'Send something like <code>250 coffee</code> or tap ➕ Add to keep your balance up to date.',
                    $this->keyboard(),
                    TelegramSupport::PARSE_HTML,
                );
                $sent++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }

    public function enabledFor(Identity $identity): bool
    {
        return !($identity->meta['muted'] ?? false)
            && (bool) ($identity->meta['inactivity_nudge'] ?? false);
    }

    private function isInactive(User $user, CarbonInterface $now): bool
    {
        $cutoffWall = $now->copy()->subDays(self::INACTIVE_DAYS);
        $cutoffUtc = now()->subDays(self::INACTIVE_DAYS);

        $hasRecent = $user->transactions()
            ->where(static function ($query) use ($cutoffWall, $cutoffUtc): void {
                $query->where('at', '>=', $cutoffWall->format('Y-m-d H:i:s'))
                    ->orWhere('created_at', '>=', $cutoffUtc);
            })
            ->exists();

        if ($hasRecent) {
            return false;
        }

        // Avoid nudging brand-new accounts on their very first days before they've started logging.
        if ($user->created_at !== null && $user->created_at->gt($cutoffUtc) && !$user->transactions()->exists()) {
            return false;
        }

        return true;
    }

    private function sentKey(Identity $identity, string $date): string
    {
        return "tg_inactivity_nudge:{$identity->id}:{$date}";
    }

    /**
     * @return array<string, mixed>
     */
    private function keyboard(): array
    {
        return ['inline_keyboard' => [[
            ['text' => '➕ Add', 'callback_data' => 'menu:add'],
            ['text' => '🔕 Turn off', 'callback_data' => 'notify:inactivity:0'],
        ]]];
    }
}
