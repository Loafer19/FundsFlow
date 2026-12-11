<?php

namespace App\Channels\Telegram;

/**
 * Wording the bot repeats in many places, kept in one spot so it stays identical everywhere.
 *
 * Punctuation rule: short status messages and toasts have no trailing dot (like the web app's
 * toasts); longer help or explanation text is written as normal sentences.
 */
final class TelegramCopy
{
    public const TRANSACTION_NOT_FOUND = 'Transaction not found';

    public const TRANSFER_NO_TAGS = 'A transfer has no tags or type. Change its accounts in the app';

    public const ACCOUNT_BLOCKED = 'Account blocked';

    public const NOT_LINKED = "Your account isn't linked yet. Send /start to get started";

    public const DRAFT_EXPIRED = 'This receipt draft expired. Send the photo again';

    public const NO_PENDING_RECEIPT = 'No pending receipt. Send a photo or PDF again';

    /**
     * The one "expired" template: "This <thing> expired. <What to do> again".
     *
     * @example TelegramCopy::expired('album', 'Send the photos') → "This album expired. Send the photos again"
     */
    public static function expired(string $thing, string $action): string
    {
        return "This {$thing} expired. {$action} again";
    }
}
