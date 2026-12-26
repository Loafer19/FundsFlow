<?php

namespace App\Channels\Telegram;

use App\Actions\Agent\AgentTypeFields;
use App\Actions\Tags\ListTagsAction;
use App\Actions\Tags\MatchTagTitlesAction;
use App\Channels\Telegram\Widgets\WidgetAvailability;
use App\Models\Identity;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\TransactionType;
use App\Models\User;
use App\Support\QuickAddParser;
use App\Support\TelegramAiQuota;
use App\Support\TransactionAttachmentRules;
use App\Support\TransactionFields;
use App\Support\UserFormatter;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class TelegramSupport
{
    public const MENU_ADD = '➕ Add';

    public const MENU_MONTH = '📊 Month';

    public const MENU_RECENT = '🕘 Recent';

    public const MENU_TAGS = '🏷 Tags';

    public const MENU_BUDGETS = '💰 Budgets';

    public const MENU_RECURRING = '🔁 Recurring';

    /**
     * Legacy button from the v1 keyboard (the Telegram menu button next to the input opens the
     * Web UI). Still handled for chats that have the old keyboard: the reply carries the new one.
     */
    public const MENU_WEB = '🌐 Web UI';

    /**
     * Bump when menuKeyboard() changes: the next widget sent to a private chat whose identity has
     * an older menu_v attaches the new keyboard once.
     */
    public const MENU_VERSION = 2;

    public const PARSE_HTML = 'HTML';

    /**
     * The bot command menu (setMyCommands), most used first. Shortcuts that still work but are
     * not listed: /mute, /unmute (→ /notifications),
     * /newtag, /app, /new (→ /reset).
     */
    public const BOT_COMMANDS = [
        ['command' => 'add', 'description' => 'Quick add a transaction with the keypad'],
        ['command' => 'recent', 'description' => 'Recent transactions: edit, delete, files'],
        ['command' => 'find', 'description' => 'Search transactions by note, tag, or amount'],
        ['command' => 'month', 'description' => 'This month: income, expenses, net, top tags'],
        ['command' => 'budgets', 'description' => 'Spending limits and savings goals'],
        ['command' => 'tags', 'description' => "Your tags with this month's expenses and income"],
        ['command' => 'recurring', 'description' => 'Recurring payments: next dates, pause or resume'],
        ['command' => 'notifications', 'description' => 'Alerts and digest, recurring reminders, pinned month, mute'],
        ['command' => 'website', 'description' => 'One-time code to log in on the website'],
        ['command' => 'reset', 'description' => 'Start a new AI conversation'],
        ['command' => 'support', 'description' => 'Report a problem or send feedback'],
        ['command' => 'help', 'description' => 'All commands and tips'],
        ['command' => 'unlink', 'description' => 'Unlink Telegram; the account stays on the website'],
    ];

    /** Callback-data suffix tying a confirm button to the preview it was sent with. */
    public const NONCE_PATTERN = '[a-f0-9]{8}';

    public const RECENT_LIMIT = 5;

    public const NOTE_LIST_MAX = 28;

    /** ↩️ Undo on a freshly saved card works this long. */
    public const UNDO_SECONDS = 300;

    /** Minutes a 📎 Attach prompt waits for the file. */
    public const ATTACH_TTL_MINUTES = 10;

    private const TAGS_PER_PAGE = 8;

    /** Inline-button prefixes whose callback data carries a transaction id (cards, prompts). */
    private const TX_CALLBACK = '/^(?:edit|delask|delyes|delno|retag|editamt|files|attach|attx|undo|open|edate|enote|esign|etype|etypep|eback):(\d{1,10})(?::|$)/';

    public function __construct(
        private readonly TelegramClient $client,
        private readonly ListTagsAction $listTags,
        private readonly QuickAddParser $quickAdd,
        private readonly MatchTagTitlesAction $matchTags,
    ) {}

    /**
     * /start reply: a headline (account created, linked, already linked) and the same short blocks.
     */
    public function sendWelcome(int|string $chatId, string $headline, bool $newAccount = false): void
    {
        $this->client->sendMessage(
            $chatId,
            $headline . "\n\n" . $this->welcomeBlocks($newAccount),
            $this->menuKeyboard(),
            self::PARSE_HTML,
        );
    }

    /**
     * Telegram HTML; English UI copy.
     */
    public function welcomeBlocks(bool $newAccount = false): string
    {
        if ($newAccount) {
            return 'Just type what you spent, e.g. <code>250 coffee</code>, or send a receipt photo.'
                . "\n\nOr tap ➕ Add for the keypad. /website logs you in on the web, /help lists every command.";
        }

        return "<b>➕ Add</b>\n"
            . "Just write or say it: <i>350 groceries yesterday</i>\n"
            . "Send a receipt photo or PDF\n"
            . "Or tap ➕ Add for the keypad\n\n"
            . "<b>💬 Ask</b>\n"
            . "<i>How much did I spend on food this month?</i>\n"
            . "<i>Set a 5000 limit on cafes</i>\n\n"
            . "<b>⚡ AI limit</b>\n"
            . "Text, voice and receipts use your daily AI limit. ➕ Add is free\n\n"
            . 'Menu below, /help for all commands';
    }

    public function helpText(): string
    {
        return "<b>Add &amp; view</b>\n"
            . "/add — keypad, no AI needed\n"
            . "/recent — latest transactions\n"
            . "/find <query> — search transactions\n"
            . "/month — this month at a glance\n"
            . "/tags — expenses and income by tag\n\n"
            . "<b>Plan</b>\n"
            . "/budgets — limits and savings goals\n"
            . "/recurring — repeating payments\n\n"
            . "<b>Settings &amp; account</b>\n"
            . "/notifications — alerts, reminders, pinned month\n"
            . "/website — code to log in on the web\n"
            . "/reset — new AI conversation\n"
            . "/support — report a problem or idea\n"
            . "/unlink — unlink Telegram\n\n"
            . "<b>Tips</b>\n"
            . "Write or say it: <i>350 groceries yesterday</i>, <i>+15000 salary</i>\n"
            . "Send a receipt photo or PDF, a caption helps\n"
            . "Ask anything: <i>where did my money go this week?</i>\n"
            . "Reply to a bot message to ask about it\n"
            . "Fix a new entry with ✏️ Edit, or ↩️ Undo within 5 minutes\n"
            . '<blockquote expandable>Text, voice notes and receipts share a daily AI limit; Settings in the Web UI shows what is left. '
            . '➕ Add and the menu buttons never use it. '
            . 'The assistant remembers the last hour, shared with the web chat; /reset clears it. '
            . 'Live widgets work in a private chat with the bot; in groups, commands answer with text. '
            . 'Limit alerts come at 80% and 100%, payment reminders the evening before; /notifications has the switches</blockquote>';
    }

    /**
     * Up to $limit listed commands closest to what was typed (prefix or small edit distance first),
     * plus a few old names that moved (/summary → /month). Without a good match the most used ones.
     *
     * @return list<string> command names without the slash
     */
    public function suggestCommands(string $typed, int $limit = 4): array
    {
        $typed = strtolower(ltrim(explode('@', $typed)[0], '/'));
        $moved = ['summary' => 'month', 'report' => 'month', 'balance' => 'month', 'list' => 'recent', 'transactions' => 'recent', 'search' => 'find', 'settings' => 'notifications', 'login' => 'website', 'budget' => 'budgets', 'tag' => 'tags'];
        $names = array_column(self::BOT_COMMANDS, 'command');

        $scores = [];

        foreach ($names as $position => $name) {
            $distance = levenshtein($typed, $name);
            $related = $typed !== '' && (str_starts_with($name, $typed) || str_starts_with($typed, $name));
            $scores[$name] = ($moved[$typed] ?? null) === $name ? -2 : ($related ? -1 : ($distance <= 3 ? $distance : 99)) + $position / 100;
        }

        asort($scores);

        $best = array_keys(array_filter($scores, fn (float $score): bool => $score < 99));

        return array_slice($best ?: array_slice($names, 0, 3), 0, $limit);
    }

    public function sendHelp(int|string $chatId): void
    {
        $this->client->sendMessage($chatId, $this->helpText(), $this->menuKeyboard(), self::PARSE_HTML);
    }

    public function sendMiniAppHint(int|string $chatId): void
    {
        $this->client->sendMessage(
            $chatId,
            'Open the Web UI from the menu button next to the message field',
            $this->menuKeyboard(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function menuKeyboard(): array
    {
        return [
            'keyboard' => [
                [self::MENU_ADD, self::MENU_RECENT],
                [self::MENU_MONTH, self::MENU_BUDGETS],
                [self::MENU_TAGS, self::MENU_RECURRING],
            ],
            'resize_keyboard' => true,
        ];
    }

    public function resolveUser(int|string $chatId): ?User
    {
        return $this->resolveIdentity($chatId)?->user;
    }

    public function resolveIdentity(int|string $chatId): ?Identity
    {
        return Identity::query()
            ->where('provider', 'telegram')
            ->where('external_id', (string) $chatId)
            ->first();
    }

    public function escapeHtml(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public function truncateNote(?string $note, int $max = self::NOTE_LIST_MAX): string
    {
        if ($note === null || $note === '') {
            return '';
        }

        if (mb_strlen($note) <= $max) {
            return $note;
        }

        return mb_substr($note, 0, max(1, $max - 1)) . '…';
    }

    /**
     * 10-cell bar, filled cells rounded down (96% never looks full). Callers append the percent.
     */
    public function progressBar(float $ratio, int $width = 10): string
    {
        $filled = (int) floor(round(max(0.0, min(1.0, $ratio)) * $width, 6));

        return str_repeat('█', $filled) . str_repeat('░', $width - $filled);
    }

    public function formatTagListHtml(Transaction $transaction): string
    {
        if ($transaction->tags->isEmpty()) {
            return 'No tags';
        }

        return $transaction->tags
            ->map(fn (Tag $tag) => $this->escapeHtml(trim($tag->emoji . ' ' . $tag->title)))
            ->implode(' · ');
    }

    /**
     * "🏷 Food" for a tag without its own emoji; "💼 Salary · 🅱️ PUMB" as is, so the line doesn't
     * start with two emoji in a row.
     */
    public static function tagLine(string $label): string
    {
        return self::startsWithEmoji(strip_tags($label)) ? $label : '🏷 ' . $label;
    }

    public static function startsWithEmoji(string $text): bool
    {
        return preg_match('/^[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{2300}-\x{23FF}\x{2190}-\x{21FF}\x{3030}\x{303D}\x{3297}\x{3299}\x{00A9}\x{00AE}\x{203C}\x{2049}\x{2122}\x{2139}]/u', ltrim($text)) === 1;
    }

    /**
     * Cards use DD.MM.YYYY everywhere in Telegram (widgets, editor, text cards), whatever the web
     * app's date display setting: a year-less "11 Nov" is ambiguous for older entries.
     */
    public static function cardDate(CarbonInterface|string $date): string
    {
        return ($date instanceof CarbonInterface ? $date : Carbon::parse($date))->format('d.m.Y');
    }

    /**
     * The one card layout for a transaction everywhere (saved, updated, confirm, deleted):
     * headline, bold signed amount, 📅 date, 📝 note, 📎 files, 🏷 tags. The sign carries the
     * direction, so there is no 📉/📈.
     */
    public function formatTransactionCard(User $user, Transaction $transaction, string $headline = '✅ Saved'): string
    {
        $transfer = $transaction->isTransfer();
        // A transfer is neutral: no sign.
        $money = $this->escapeHtml($transfer
            ? UserFormatter::formatMoney($user, (float) $transaction->amount)
            : $this->signedMoney($user, (float) $transaction->amount));
        $date = $this->escapeHtml(self::cardDate($transaction->at));

        $lines = [
            $this->escapeHtml($headline),
            '',
            "<b>{$money}</b>",
            "📅 {$date}",
        ];

        if ($transaction->note) {
            $lines[] = '📝 ' . $this->escapeHtml($transaction->note);
        }

        if ($typeLine = self::typeLine($user, $transaction)) {
            $lines[] = $this->escapeHtml($typeLine);
        }

        if ($transaction->relationLoaded('attachments') && $transaction->attachments->isNotEmpty()) {
            $count = $transaction->attachments->count();
            $lines[] = '📎 ' . $count . ' file' . ($count === 1 ? '' : 's');
        }

        if ($place = $this->placeLine($transaction)) {
            $lines[] = $place;
        }

        $lines[] = $transfer
            ? '↔️ ' . $this->escapeHtml(self::transferRoute($transaction))
            : self::tagLine($this->formatTagListHtml($transaction));

        return implode("\n", $lines);
    }

    /** "💳 Mono Black → 💵 Cash": the two accounts of a transfer. */
    public static function transferRoute(Transaction $transaction): string
    {
        $transaction->loadMissing('tags');
        $label = static function (string $side) use ($transaction): string {
            $tag = $transaction->tags->first(fn ($tag) => $tag->pivot?->role === $side);

            return $tag ? trim($tag->emoji . ' ' . $tag->title) : '?';
        };

        return $label(Transaction::LINK_FROM) . ' → ' . $label(Transaction::LINK_TO);
    }

    /**
     * "📍 WOG" for a transaction with a location, else null. No map link: it would add a link
     * preview to every card (the web drawer has the map link).
     */
    public function placeLine(Transaction $transaction): ?string
    {
        $location = is_array($transaction->location) ? $transaction->location : null;

        if (!isset($location['lat'], $location['lng'])) {
            return null;
        }

        return '📍 ' . $this->escapeHtml(trim((string) ($location['title'] ?? '')) ?: 'Place pinned');
    }

    /** "⛽ Fuel · 40 l · 58,90 ₴ · OKKO" (type + first values), or null for a typeless transaction. */
    public static function typeLine(User $user, Transaction $transaction, int $limit = 4): ?string
    {
        if ($transaction->transaction_type_id === null) {
            return null;
        }

        $type = $transaction->transactionType;

        if (!$type instanceof TransactionType) {
            return null;
        }

        $summary = TransactionFields::summary($type, is_array($transaction->data) ? $transaction->data : [], $user, $limit);

        return $type->label() . ($summary !== '' ? ' · ' . $summary : '');
    }

    public function formatTransactionListItem(User $user, Transaction $transaction, int $index): string
    {
        $money = $this->escapeHtml(UserFormatter::formatMoney($user, $transaction->amount));
        $note = $transaction->note
            ? $this->escapeHtml($this->truncateNote($transaction->note))
            : '—';
        $date = $this->escapeHtml(self::cardDate($transaction->at));
        // All tags, like the card ("💼 Salary · 🅱️ PUMB"); past three it says "+N".
        $labels = $transaction->tags->map(fn ($tag) => $this->escapeHtml(trim($tag->emoji . ' ' . $tag->title)))->values();
        $tagLabel = $labels->isEmpty()
            ? 'Untagged'
            : $labels->take(3)->implode(' · ') . ($labels->count() > 3 ? ' +' . ($labels->count() - 3) : '');

        $meta = "📅 {$date} · " . self::tagLine($tagLabel);

        if ($transaction->relationLoaded('attachments') && $transaction->attachments->isNotEmpty()) {
            $meta .= ' · 📎';
        }

        return ($index + 1) . ". <b>{$money}</b> · {$note}\n    {$meta}";
    }

    public function formatTransactionLine(User $user, Transaction $transaction): string
    {
        $emoji = $transaction->amount > 0 ? '📈' : '📉';
        $note = $transaction->note ? " — {$transaction->note}" : '';
        $files = '';

        if ($transaction->relationLoaded('attachments') && $transaction->attachments->isNotEmpty()) {
            $files = ' 📎' . $transaction->attachments->count();
        }

        return sprintf(
            '%s %s%s%s (%s)',
            $emoji,
            UserFormatter::formatMoney($user, $transaction->amount),
            $note,
            $files,
            self::cardDate($transaction->at),
        );
    }

    /**
     * $remember: also note it in the assistant memory ("Saved: …", "Receipt saved: …"); off when
     * the card only re-shows an existing transaction.
     */
    public function sendSavedTransaction(
        int|string $chatId,
        User $user,
        Transaction $transaction,
        string $headline = '✅ Saved',
        bool $remember = true,
        ?int $editMessageId = null,
        bool $undo = false,
    ): void {
        $text = $this->formatTransactionCard($user, $transaction, $headline);
        $keyboard = $this->postSaveKeyboard($transaction, $chatId, $undo);

        if ($editMessageId !== null) {
            // A confirm card or the "Reading receipt…" line turns into the result in place.
            $this->client->editMessageText($chatId, $editMessageId, $text, $keyboard, self::PARSE_HTML);
        } else {
            $this->client->sendMessage($chatId, $text, $keyboard, self::PARSE_HTML);
        }

        if ($remember) {
            $label = trim(preg_replace('/^[^\p{L}]+/u', '', $headline) ?? $headline);
            $label = match (true) {
                str_contains($label, 'receipt') => 'Receipt saved',
                $label === 'Saved without file' => 'Receipt saved (file not attached)',
                default => $label,
            };
            app(TelegramHistory::class)->outcome($chatId, $user, $label . ': ' . TelegramHistory::transactionLine($user, $transaction));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function postSaveKeyboard(Transaction $transaction, int|string|null $chatId = null, bool $undo = false): array
    {
        $id = $transaction->id;
        $undo = $undo && $this->canUndo($transaction);
        $undoButton = ['text' => '↩️ Undo', 'callback_data' => "undo:{$id}"];
        $delete = ['text' => '🗑 Delete', 'callback_data' => "delask:{$id}"];

        if (self::widgetEditorAvailable($chatId)) {
            // Private chat: one ✏️ Edit opens the widget editor (amount, date, tags, note).
            $row = [['text' => '✏️ Edit', 'callback_data' => "edit:{$id}"], $delete];

            return ['inline_keyboard' => [$undo ? [$undoButton, ...$row] : $row]];
        }

        return $this->textEditKeyboard($transaction, $undo);
    }

    /**
     * Groups (and private chats while Telegram refuses widgets): tag picker, a typed amount, files.
     *
     * @return array<string, mixed>
     */
    public function textEditKeyboard(Transaction $transaction, bool $undo = false, ?User $user = null): array
    {
        $id = $transaction->id;
        $user ??= $transaction->user;
        $undo = $undo && $this->canUndo($transaction);
        $amount = (float) $transaction->amount;
        // A transfer: no tags (its two accounts), no expense/income switch, no type.
        $transfer = $transaction->isTransfer();
        $rows = $transfer
            ? [
                [
                    ['text' => '✏️ Amount', 'callback_data' => "editamt:{$id}"],
                    ['text' => '📅 Date', 'callback_data' => "edate:{$id}"],
                ],
                [['text' => '📝 Note', 'callback_data' => "enote:{$id}"]],
            ]
            : [
                [
                    ['text' => '🏷 Tags', 'callback_data' => "retag:{$id}"],
                    ['text' => '✏️ Amount', 'callback_data' => "editamt:{$id}"],
                ],
                [
                    ['text' => '📅 Date', 'callback_data' => "edate:{$id}"],
                    ['text' => '📝 Note', 'callback_data' => "enote:{$id}"],
                ],
                $this->signButtons('tx', $id, $amount),
            ];

        if (!$transfer && $user && $this->liveTypes($user)->isNotEmpty()) {
            $rows[] = [$this->typeButton('tx', $id, $transaction->transactionType)];
        }

        $files = $transaction->relationLoaded('attachments') ? $transaction->attachments->count() : 0;
        $fileRow = [];

        if ($files < TransactionAttachmentRules::MAX_PER_TRANSACTION) {
            $fileRow[] = ['text' => '📎 Attach', 'callback_data' => "attach:{$id}"];
        }

        if ($files > 0) {
            $fileRow[] = ['text' => self::filesLabel($files), 'callback_data' => "files:{$id}"];
        }

        if ($fileRow !== []) {
            $rows[] = $fileRow;
        }

        $rows[] = [['text' => '🗑 Delete', 'callback_data' => "delask:{$id}"]];

        if ($undo) {
            array_unshift($rows, [['text' => '↩️ Undo', 'callback_data' => "undo:{$id}"]]);
        }

        return ['inline_keyboard' => $rows];
    }

    /**
     * Undo is for "I didn't mean that": a few minutes after the entry was created.
     */
    public function canUndo(Transaction $transaction): bool
    {
        return $transaction->created_at !== null
            && $transaction->created_at->gt(now()->subSeconds(self::UNDO_SECONDS));
    }

    /**
     * Headline of a card message, kept when its keyboard re-renders the card (tag picker, delete
     * cancelled). Unknown first lines (a Monobank line) become "Transaction".
     */
    public static function cardHeadline(?string $messageText, string $fallback = 'Transaction'): string
    {
        $first = trim(strtok((string) $messageText, "\n") ?: '');

        return preg_match('/^(✅ |🔁 |✏️ |Transaction$)/u', $first) ? $first : $fallback;
    }

    /**
     * The ✏️ Edit widget works only in a private chat and only while Telegram accepts widgets.
     */
    public static function widgetEditorAvailable(int|string|null $chatId): bool
    {
        return ($chatId === null || self::isPrivateChat($chatId)) && !WidgetAvailability::blocked();
    }

    public static function isPrivateChat(int|string $chatId): bool
    {
        return (int) $chatId > 0;
    }

    public function signedMoney(User $user, float $amount): string
    {
        $formatted = UserFormatter::formatMoney($user, $amount);

        return $amount > 0 && !str_starts_with($formatted, '+') ? '+' . $formatted : $formatted;
    }

    /**
     * Two short lines and a ➕ Add button (free, no AI) when today's AI assists are used up.
     */
    public function sendQuotaExhausted(int|string $chatId, User $user, TelegramAiQuota $quota): void
    {
        $limit = $quota->dailyLimit($user);

        if (!$quota->enabledGlobally() || $limit <= 0) {
            $text = "AI is turned off right now\n➕ Add and the menu still work";
        } else {
            $text = "All {$limit} AI assists for today are used\nThey're back at midnight. ➕ Add works without AI";
        }

        $this->client->sendMessage($chatId, $text, $this->addButtonKeyboard());
    }

    /**
     * @return array<string, mixed>
     */
    public function addButtonKeyboard(): array
    {
        return ['inline_keyboard' => [[['text' => '➕ Add', 'callback_data' => 'menu:add']]]];
    }

    /**
     * Before → after for an agent's update, the card for a delete or a staged create.
     * Changed fields show "<s>old</s> → new"; unchanged ones as on the saved card.
     *
     * @param array<string, mixed> $payload
     */
    public function formatAgentPreviewCard(User $user, string $action, array $payload, ?Transaction $before): string
    {
        if ($action === 'delete_transaction' && $before) {
            return $this->formatTransactionCard($user, $before, '🗑 Delete this transaction?');
        }

        $amount = (float) ($payload['amount'] ?? 0);
        $at = (string) ($payload['at'] ?? $user->todayDateString());
        $note = isset($payload['note']) && is_string($payload['note']) && $payload['note'] !== '' ? $payload['note'] : null;
        $tagIds = array_map('intval', is_array($payload['tag_ids'] ?? null) ? $payload['tag_ids'] : []);
        $tagLabel = fn (array $ids): string => $ids === []
            ? 'No tags'
            : $user->tags()->whereIn('id', $ids)->orderBy('title')->get(['emoji', 'title'])
                ->map(fn (Tag $tag) => $this->escapeHtml(trim($tag->emoji . ' ' . $tag->title)))->implode(' · ');
        $money = fn (float $v): string => $this->escapeHtml($this->signedMoney($user, $v));
        $date = fn (string $d): string => $this->escapeHtml(self::cardDate($d));
        $diff = fn (string $old, string $new): string => $old === $new ? $new : "<s>{$old}</s> → {$new}";

        $typeId = array_key_exists('transaction_type_id', $payload) ? $payload['transaction_type_id'] : $before?->transaction_type_id;
        $newType = $typeId ? $user->transactionTypes()->withTrashed()->find((int) $typeId) : null;
        $newTypeLine = $newType instanceof TransactionType
            ? AgentTypeFields::cardLine(
                $newType,
                AgentTypeFields::evaluate(
                    $newType,
                    is_array($payload['fields'] ?? null) ? $payload['fields'] : [],
                    is_array($payload['data'] ?? null) ? $payload['data'] : (is_array($before?->data) ? $before->data : []),
                ),
                $user,
            )
            : null;

        if ($action !== 'update_transaction' || !$before) {
            $lines = ['➕ Save this transaction?', '', '<b>' . $money($amount) . '</b>', '📅 ' . $date($at)];

            if ($note !== null) {
                $lines[] = '📝 ' . $this->escapeHtml($note);
            }

            if ($newTypeLine !== null) {
                $lines[] = $this->escapeHtml($newTypeLine);
            }
            $lines[] = self::tagLine($tagLabel($tagIds));

            return implode("\n", $lines);
        }

        $oldTags = $before->tags->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $newTags = collect($tagIds)->sort()->values()->all();
        $oldNote = $before->note ? $this->escapeHtml($before->note) : '—';
        $newNote = $note !== null ? $this->escapeHtml($note) : '—';
        $oldType = $before->transaction_type_id ? $before->transactionType : null;
        $oldTypeLine = $oldType instanceof TransactionType
            ? AgentTypeFields::cardLine($oldType, is_array($before->data) ? $before->data : [], $user)
            : null;

        $lines = [
            '✏️ Change this transaction?',
            '',
            '<b>' . $diff($money((float) $before->amount), $money($amount)) . '</b>',
            '📅 ' . $diff($date($before->at->toDateString()), $date($at)),
        ];

        if ($oldNote !== '—' || $newNote !== '—') {
            $lines[] = '📝 ' . $diff($oldNote, $newNote);
        }

        if ($oldTypeLine !== null || $newTypeLine !== null) {
            $lines[] = $diff(
                $oldTypeLine !== null ? $this->escapeHtml($oldTypeLine) : 'No type',
                $newTypeLine !== null ? $this->escapeHtml($newTypeLine) : 'No type',
            );
        }
        $lines[] = self::tagLine($oldTags === $newTags ? $tagLabel($newTags) : $diff($tagLabel($oldTags), $tagLabel($newTags)));

        return implode("\n", $lines);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteConfirmKeyboard(int $transactionId): array
    {
        return [
            'inline_keyboard' => [[
                ['text' => '🗑 Delete', 'callback_data' => "delyes:{$transactionId}"],
                ['text' => '↩️ Cancel', 'callback_data' => "delno:{$transactionId}"],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function mediaAmountKeyboard(): array
    {
        return [
            'inline_keyboard' => [[
                ['text' => '−100', 'callback_data' => 'mediaamt:-100'],
                ['text' => '−500', 'callback_data' => 'mediaamt:-500'],
                ['text' => 'Other', 'callback_data' => 'mediaamt:other'],
                ['text' => '↩️ Cancel', 'callback_data' => 'mediacancel'],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function receiptDraftKeyboard(string $nonce, int|string|null $chatId = null, ?User $user = null, ?array $draft = null): array
    {
        // Private chat: ✏️ Edit opens the widget editor; groups (or no widgets) use the text editor.
        if (self::widgetEditorAvailable($chatId)) {
            return [
                'inline_keyboard' => [[
                    ['text' => '✅ Confirm', 'callback_data' => "draft:ok:{$nonce}"],
                    ['text' => '✏️ Edit', 'callback_data' => "draft:open:{$nonce}"],
                    ['text' => '↩️ Cancel', 'callback_data' => "draft:cancel:{$nonce}"],
                ]],
            ];
        }

        $amount = is_array($draft) && isset($draft['amount']) && is_numeric($draft['amount'])
            ? (float) $draft['amount']
            : null;
        $rows = [
            [['text' => '✅ Confirm', 'callback_data' => "draft:ok:{$nonce}"]],
            [
                ['text' => '🏷 Tags', 'callback_data' => "draft:tags:{$nonce}"],
                ['text' => '✏️ Amount', 'callback_data' => "draft:amt:{$nonce}"],
            ],
            [
                ['text' => '📅 Date', 'callback_data' => "draft:date:{$nonce}"],
                ['text' => '📝 Note', 'callback_data' => "draft:note:{$nonce}"],
            ],
        ];

        if ($amount !== null) {
            $rows[] = $this->signButtons('draft', $nonce, $amount);
        }

        if ($user && $this->liveTypes($user)->isNotEmpty()) {
            $typeId = is_array($draft) && isset($draft['transaction_type_id']) ? (int) $draft['transaction_type_id'] : null;
            $type = $typeId ? $this->liveTypes($user)->firstWhere('id', $typeId) : null;
            $rows[] = [$this->typeButton('draft', $nonce, $type instanceof TransactionType ? $type : null)];
        }

        $rows[] = [['text' => '↩️ Cancel', 'callback_data' => "draft:cancel:{$nonce}"]];

        return ['inline_keyboard' => $rows];
    }

    /**
     * Today / Yesterday / 2 days ago, plus a typed DD.MM.YYYY.
     *
     * @return array<string, mixed>
     */
    public function dateEditKeyboard(string $scope, int|string $id, string $currentAt, string $today): array
    {
        $prefix = $scope === 'draft' ? "draft:date:{$id}" : "edate:{$id}";
        $back = $scope === 'draft' ? "draft:back:{$id}" : "eback:{$id}";
        $mark = function (string $at, string $label) use ($currentAt): string {
            return $at === $currentAt ? "{$label} ✓" : $label;
        };

        $todayLabel = $mark($today, 'Today');
        $yesterday = date('Y-m-d', strtotime($today . ' -1 day'));
        $twoDays = date('Y-m-d', strtotime($today . ' -2 days'));

        return ['inline_keyboard' => [
            [
                ['text' => $todayLabel, 'callback_data' => "{$prefix}:0"],
                ['text' => $mark($yesterday, 'Yesterday'), 'callback_data' => "{$prefix}:1"],
                ['text' => $mark($twoDays, '2 days ago'), 'callback_data' => "{$prefix}:2"],
            ],
            [['text' => 'Type DD.MM.YYYY', 'callback_data' => "{$prefix}:t"]],
            [['text' => '⬅️ Back', 'callback_data' => $back]],
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    public function dateTypeKeyboard(string $scope, int|string $id): array
    {
        $back = $scope === 'draft' ? "draft:back:{$id}" : "eback:{$id}";

        return ['inline_keyboard' => [[['text' => '⬅️ Back', 'callback_data' => $back]]]];
    }

    /**
     * @return array<string, mixed>
     */
    public function noteEditKeyboard(string $scope, int|string $id): array
    {
        $prefix = $scope === 'draft' ? "draft:note:{$id}" : "enote:{$id}";

        return ['inline_keyboard' => [[
            ['text' => '🚫 Clear', 'callback_data' => "{$prefix}:x"],
            ['text' => '↩️ Cancel', 'callback_data' => "{$prefix}:c"],
        ]]];
    }

    /**
     * @return array<string, mixed>
     */
    public function amountEditKeyboard(string $scope, int|string $id): array
    {
        $back = $scope === 'draft' ? "draft:back:{$id}" : "eback:{$id}";

        return ['inline_keyboard' => [[['text' => '↩️ Cancel', 'callback_data' => $back]]]];
    }

    /**
     * @return array<string, mixed>
     */
    public function typeEditKeyboard(User $user, string $scope, int|string $id, ?int $currentId, int $page = 0): array
    {
        $types = $this->liveTypes($user);
        $pages = $types->isEmpty() ? [collect()] : $types->chunk(self::TAGS_PER_PAGE)->values();
        $page = max(0, min($page, $pages->count() - 1));
        $prefix = $scope === 'draft' ? "draft:type:{$id}" : "etype:{$id}";
        $pagePrefix = $scope === 'draft' ? "draft:typep:{$id}" : "etypep:{$id}";
        $back = $scope === 'draft' ? "draft:back:{$id}" : "eback:{$id}";
        $rows = [];

        foreach ($pages[$page] as $type) {
            $label = $type->label();
            $rows[] = [[
                'text' => (int) $type->id === $currentId ? $label . ' ✓' : $label,
                'callback_data' => "{$prefix}:{$type->id}",
            ]];
        }

        $rows[] = [[
            'text' => $currentId === null ? 'No type ✓' : 'No type',
            'callback_data' => "{$prefix}:0",
        ]];

        if ($pages->count() > 1) {
            $nav = [];

            if ($page > 0) {
                $nav[] = ['text' => '◀️', 'callback_data' => $pagePrefix . ':' . ($page - 1)];
            }

            $nav[] = ['text' => ($page + 1) . '/' . $pages->count(), 'callback_data' => 'noop'];

            if ($page < $pages->count() - 1) {
                $nav[] = ['text' => '▶️', 'callback_data' => $pagePrefix . ':' . ($page + 1)];
            }

            $rows[] = $nav;
        }

        $rows[] = [['text' => '⬅️ Back', 'callback_data' => $back]];

        return ['inline_keyboard' => $rows];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function signButtons(string $scope, int|string $id, float $amount): array
    {
        $prefix = $scope === 'draft' ? "draft:sign:{$id}" : "esign:{$id}";
        $income = $amount > 0;

        return [
            ['text' => $income ? 'Expense' : 'Expense ✓', 'callback_data' => "{$prefix}:e"],
            ['text' => $income ? 'Income ✓' : 'Income', 'callback_data' => "{$prefix}:i"],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function typeButton(string $scope, int|string $id, ?TransactionType $type): array
    {
        $data = $scope === 'draft' ? "draft:type:{$id}" : "etype:{$id}";
        $label = $type instanceof TransactionType ? $type->label() : '📂 Type';

        if (mb_strlen($label) > 32) {
            $label = mb_substr($label, 0, 31) . '…';
        }

        return ['text' => $label, 'callback_data' => $data];
    }

    /**
     * @return Collection<int, TransactionType>
     */
    public function liveTypes(User $user): Collection
    {
        return $user->transactionTypes()->orderBy('name')->get();
    }

    /**
     * @return array<string, mixed>
     */
    public function albumChoiceKeyboard(string $groupId): array
    {
        return [
            'inline_keyboard' => [[
                ['text' => 'One transaction', 'callback_data' => 'album:one:' . $groupId],
                ['text' => 'Separate', 'callback_data' => 'album:each:' . $groupId],
            ], [
                ['text' => '📋 Transaction list', 'callback_data' => 'album:list:' . $groupId],
            ]],
        ];
    }

    /**
     * Under "these tags don't exist yet" for an import; a typed reply works too.
     *
     * @return array<string, mixed>
     */
    public function importTagsKeyboard(string $nonce): array
    {
        return [
            'inline_keyboard' => [[
                ['text' => '🆕 Create them', 'callback_data' => "imp:create:{$nonce}"],
                ['text' => 'Without tags', 'callback_data' => "imp:none:{$nonce}"],
            ], [
                ['text' => '↩️ Cancel', 'callback_data' => "imp:cancel:{$nonce}"],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function nlCreateTagsKeyboard(string $nonce): array
    {
        return [
            'inline_keyboard' => [[
                ['text' => '✅ Confirm', 'callback_data' => "nl:tags:ok:{$nonce}"],
                ['text' => '↩️ Cancel', 'callback_data' => "nl:tags:cancel:{$nonce}"],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function nlRenameConfirmKeyboard(string $nonce): array
    {
        return [
            'inline_keyboard' => [[
                ['text' => '✅ Confirm', 'callback_data' => "nl:rename:ok:{$nonce}"],
                ['text' => '↩️ Cancel', 'callback_data' => "nl:rename:cancel:{$nonce}"],
            ]],
        ];
    }

    /**
     * Confirm keyboard for agent-staged mutations (transactions, budgets, …).
     *
     * @return array<string, mixed>
     */
    public function nlAgentConfirmKeyboard(string $nonce, bool $delete = false): array
    {
        return [
            'inline_keyboard' => [[
                $delete
                    ? ['text' => '🗑 Delete', 'callback_data' => "nl:agent:ok:{$nonce}"]
                    : ['text' => '✅ Confirm', 'callback_data' => "nl:agent:ok:{$nonce}"],
                ['text' => '↩️ Cancel', 'callback_data' => "nl:agent:cancel:{$nonce}"],
            ]],
        ];
    }

    public function newNonce(): string
    {
        return bin2hex(random_bytes(4));
    }

    /**
     * First caller wins: a double tap or a webhook retry on the same button
     * must not apply the change twice.
     */
    public function claimNonce(string $nonce): bool
    {
        return Cache::add('telegram_confirm_claimed:' . $nonce, true, now()->addHour());
    }

    /**
     * Inline suggestions for ask_user (English labels). Callback index into pending suggestions.
     *
     * @param list<string> $suggestions
     * @return array<string, mixed>
     */
    public function nlAskSuggestionsKeyboard(array $suggestions): array
    {
        $buttons = [];

        foreach (array_values($suggestions) as $index => $label) {
            $buttons[] = [
                'text' => mb_substr((string) $label, 0, 64),
                'callback_data' => 'nl:ask:choice:' . $index,
            ];
        }

        return ['inline_keyboard' => array_chunk($buttons, 2)];
    }

    /**
     * @param array<string, mixed> $draft
     */
    public function sendReceiptDraft(int|string $chatId, User $user, array $draft, ?int $editMessageId = null): ?int
    {
        $text = $this->formatReceiptDraftCard($user, $draft);
        $keyboard = $this->receiptDraftKeyboard((string) ($draft['nonce'] ?? ''), $chatId, $user, $draft);

        if ($editMessageId !== null) {
            $this->client->editMessageText($chatId, $editMessageId, $text, $keyboard, self::PARSE_HTML);

            return $editMessageId;
        }

        $result = $this->client->sendMessageResult($chatId, $text, $keyboard, self::PARSE_HTML);
        $id = $result['result']['message_id'] ?? null;

        return is_int($id) ? $id : null;
    }

    /**
     * @param array<string, mixed> $draft
     */
    public function formatReceiptDraftCard(User $user, array $draft): string
    {
        $amount = $draft['amount'] ?? null;
        $amount = is_numeric($amount) ? (float) $amount : null;
        $money = $amount !== null
            ? $this->escapeHtml($this->signedMoney($user, $amount))
            : '?';
        $at = (string) ($draft['at'] ?? $user->todayDateString());
        $date = $this->escapeHtml(self::cardDate($at));

        $lines = [
            $this->escapeHtml('🧾 Receipt draft'),
            '',
            "<b>{$money}</b>",
            "📅 {$date}",
        ];

        $note = $draft['note'] ?? null;

        if (is_string($note) && $note !== '') {
            $lines[] = '📝 ' . $this->escapeHtml($note);
        }

        $draftType = null;

        if (isset($draft['transaction_type_id'])) {
            $draftType = $user->transactionTypes()->find($draft['transaction_type_id']);

            if ($draftType instanceof TransactionType) {
                $values = AgentTypeFields::evaluate($draftType, is_array($draft['data'] ?? null) ? $draft['data'] : []);
                $lines[] = $this->escapeHtml(AgentTypeFields::cardLine($draftType, $values, $user));
            }
        }

        $titles = $draft['suggested_tag_titles'] ?? [];

        if (is_array($draft['tag_ids'] ?? null)) {
            // Picked in the editor: exact ids win over the AI's title guesses.
            $tags = $user->tags()->whereIn('id', $draft['tag_ids'])->orderBy('title')->get(['emoji', 'title']);
            $lines[] = self::tagLine($tags->isEmpty() ? 'No tags' : $tags->map(fn (Tag $tag) => $this->escapeHtml(trim($tag->emoji . ' ' . $tag->title)))->implode(' · '));
        } else {
            $matched = is_array($titles) && $titles !== [] ? $this->matchSuggestedTagTitles($user, $titles) : [];
            $defaultIds = $draftType instanceof TransactionType ? $draftType->defaultTagIds() : [];
            $effectiveIds = array_values(array_unique([
                ...array_map(static fn (Tag $tag): int => (int) $tag->id, $matched),
                ...$defaultIds,
            ]));

            if ($effectiveIds !== []) {
                $tags = $user->tags()->whereIn('id', $effectiveIds)->orderBy('title')->get(['emoji', 'title']);
                $lines[] = self::tagLine($tags->map(fn (Tag $tag) => $this->escapeHtml(trim($tag->emoji . ' ' . $tag->title)))->implode(' · '));
            } elseif (is_array($titles) && $titles !== []) {
                // None of the guesses is one of the user's tags: Confirm saves without tags, so say so.
                $hint = implode(', ', array_map(fn ($t) => $this->escapeHtml((string) $t), $titles));
                $lines[] = '🏷 No tags (not in your tags: ' . $hint . ')';
            } else {
                $lines[] = '🏷 No tags';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Match AI-suggested titles to the user's tags (case-insensitive exact title).
     *
     * @param list<string>|mixed $titles
     * @return list<int>
     */
    public function matchSuggestedTagIds(User $user, mixed $titles): array
    {
        return array_map(
            static fn (Tag $tag) => $tag->id,
            $this->matchSuggestedTagTitles($user, $titles),
        );
    }

    /**
     * @param list<string>|mixed $titles
     * @return list<Tag>
     */
    public function matchSuggestedTagTitles(User $user, mixed $titles): array
    {
        return $this->matchTags->execute($user, $titles);
    }

    /**
     * @return array<string, mixed>
     */
    public function tagKeyboard(User $user, Transaction $transaction, int $page = 0): array
    {
        return $this->tagPickerKeyboard($user, $transaction->tags->pluck('id')->all(), $page, (string) $transaction->id);
    }

    /**
     * Tag picker for a saved transaction or a receipt draft. Selected chips use a trailing ✓.
     *
     * @param list<int> $selectedIds
     * @return array<string, mixed>
     */
    public function tagPickerKeyboard(User $user, array $selectedIds, int $page, string $target, bool $draft = false): array
    {
        $tags = $this->listTags->execute($user);
        $tree = $this->buildTagTree($tags);
        $duplicates = self::duplicateTagTitlesFromCollection($tags);
        $tagsById = $tags->keyBy('id');
        $pages = array_chunk($tree, self::TAGS_PER_PAGE) ?: [[]];
        $page = max(0, min($page, count($pages) - 1));
        $selectedIds = array_map('intval', $selectedIds);

        $rows = array_map(fn (array $node) => [[
            'text' => $this->formatTagLabel(
                $node['tag'],
                $node['depth'],
                in_array((int) $node['tag']->id, $selectedIds, true),
                $duplicates,
                $tagsById,
            ),
            'callback_data' => $draft
                ? "dtagx:{$target}:{$node['tag']->id}:{$page}"
                : "tagx:{$target}:{$node['tag']->id}:{$page}",
        ]], $pages[$page]);

        if (count($pages) > 1) {
            $navRow = [];
            $pageCb = $draft ? "dtagp:{$target}:" : "tagpage:{$target}:";

            if ($page > 0) {
                $navRow[] = ['text' => '◀️', 'callback_data' => $pageCb . ($page - 1)];
            }

            $navRow[] = ['text' => ($page + 1) . '/' . count($pages), 'callback_data' => 'noop'];

            if ($page < count($pages) - 1) {
                $navRow[] = ['text' => '▶️', 'callback_data' => $pageCb . ($page + 1)];
            }

            $rows[] = $navRow;
        }

        $rows[] = [
            ['text' => '🚫 Clear all', 'callback_data' => $draft ? "dtagc:{$target}:{$page}" : "tagclear:{$target}:{$page}"],
            ['text' => '✅ Done', 'callback_data' => $draft ? "dtagd:{$target}" : "tagdone:{$target}"],
        ];

        return ['inline_keyboard' => $rows];
    }

    /**
     * @param Collection<int, Tag> $tags
     * @return array<int, array{tag: Tag, depth: int}>
     */
    public function buildTagTree(Collection $tags, ?int $parentId = null, int $depth = 0): array
    {
        $children = $tags
            ->filter(fn (Tag $tag) => $tag->parent_id === $parentId)
            ->sortBy('title')
            ->values();

        $result = [];

        foreach ($children as $child) {
            $result[] = ['tag' => $child, 'depth' => $depth];
            $result = array_merge($result, $this->buildTagTree($tags, $child->id, $depth + 1));
        }

        return $result;
    }

    /**
     * Normalized (lowercase) titles that appear on more than one active tag for this user.
     *
     * @return array<string, true>
     */
    public function duplicateTagTitles(User $user): array
    {
        return self::duplicateTagTitlesFromCollection($this->listTags->execute($user));
    }

    /**
     * @param Collection<int, Tag> $tags
     * @return array<string, true>
     */
    public static function duplicateTagTitlesFromCollection(Collection $tags): array
    {
        $counts = [];

        foreach ($tags as $tag) {
            $key = mb_strtolower(trim((string) $tag->title));

            if ($key !== '') {
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        $duplicates = [];

        foreach ($counts as $key => $count) {
            if ($count > 1) {
                $duplicates[$key] = true;
            }
        }

        return $duplicates;
    }

    /**
     * Tag label that appends the parent's title when multiple active tags share the same title,
     * e.g. "🛒 Groceries (Home)".
     *
     * @param array<string, true> $duplicateTitles
     * @param null|Collection<int, Tag> $tagsById
     */
    public function disambiguatedTagLabel(Tag $tag, array $duplicateTitles = [], ?Collection $tagsById = null): string
    {
        $base = trim($tag->emoji . ' ' . $tag->title);
        $key = mb_strtolower(trim((string) $tag->title));

        if (!isset($duplicateTitles[$key]) || $tag->parent_id === null) {
            return $base;
        }

        $parent = $tagsById?->get($tag->parent_id) ?? $tag->parent;

        if (!$parent instanceof Tag || trim((string) $parent->title) === '') {
            return $base;
        }

        return $base . ' (' . trim((string) $parent->title) . ')';
    }

    /**
     * @param array<string, true> $duplicateTitles
     * @param null|Collection<int, Tag> $tagsById
     */
    public function formatTagLabel(
        Tag $tag,
        int $depth,
        bool $selected = false,
        array $duplicateTitles = [],
        ?Collection $tagsById = null,
    ): string {
        $prefix = $depth > 0 ? str_repeat('  ', $depth) . '↳ ' : '';
        $label = $prefix . $this->disambiguatedTagLabel($tag, $duplicateTitles, $tagsById);

        return $selected ? $label . ' ✓' : $label;
    }

    /**
     * 📎 Files: send a transaction's attachments into the chat, images as photos (a document when
     * Telegram refuses the photo), everything else as documents. Files missing from storage are
     * skipped.
     *
     * @return array{sent: int, failed: int}
     */
    public function sendAttachments(int|string $chatId, Transaction $transaction, ?int $onlyId = null): array
    {
        $transaction->loadMissing('attachments');
        $sent = 0;
        $failed = 0;

        foreach ($transaction->attachments as $attachment) {
            if ($onlyId !== null && (int) $attachment->id !== $onlyId) {
                continue;
            }

            $disk = Storage::disk($attachment->disk);

            if ($disk->missing($attachment->path)) {
                $failed++;

                continue;
            }

            $contents = (string) $disk->get($attachment->path);
            $name = (string) ($attachment->original_name ?: basename((string) $attachment->path));
            $mime = (string) $attachment->mime;
            $asPhoto = str_starts_with($mime, 'image/') && $mime !== 'image/svg+xml';

            try {
                if ($asPhoto) {
                    try {
                        $this->client->sendPhoto($chatId, $contents, $name);
                    } catch (\RuntimeException) {
                        // Too large or unusual dimensions for a photo: send the original file instead.
                        $this->client->sendDocument($chatId, $contents, $name);
                    }
                } else {
                    $this->client->sendDocument($chatId, $contents, $name);
                }
                $sent++;
            } catch (\RuntimeException $e) {
                $failed++;
                Log::warning('Telegram attachment send failed', ['attachment' => $attachment->id, 'error' => $e->getMessage()]);
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /**
     * Files of a transaction for the /recent widget's 📎 Files box: id, name, m ("i" image /
     * "d" document) and size. Names are shortened until the answer fits Telegram's 1024 chars.
     *
     * @return list<array{i: int, n: string, m: string, s: int}>
     */
    public function attachmentList(Transaction $transaction, int $budget = 900): array
    {
        $transaction->loadMissing('attachments');

        foreach ([40, 28, 18, 10] as $max) {
            $list = $transaction->attachments->sortBy('id')->values()->map(static fn ($a): array => [
                'i' => (int) $a->id,
                'n' => mb_strimwidth((string) ($a->original_name ?: basename((string) $a->path)), 0, $max, '…'),
                'm' => str_starts_with((string) $a->mime, 'image/') ? 'i' : 'd',
                's' => (int) $a->size,
            ])->all();

            if (strlen((string) json_encode(['ok' => 1, 'l' => $list], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) <= $budget) {
                break;
            }
        }

        return $list;
    }

    public static function filesLabel(int $count): string
    {
        return '📎 Files (' . $count . ')';
    }

    /** "−350.00 · Silpo receipt · 13.11.2026": which transaction an attach prompt is for. */
    public function attachSummary(User $user, Transaction $transaction): string
    {
        $note = trim((string) $transaction->note);

        return UserFormatter::formatMoney($user, $transaction->amount)
            . ($note !== '' ? ' · ' . mb_strimwidth($note, 0, 40, '…') : '')
            . ' · ' . self::cardDate($transaction->at);
    }

    /**
     * 📎 Attach: prompt for a photo or file and remember (per chat and sender, 10 minutes) which
     * transaction it goes to. Returns an error for the user, or null when the prompt was sent.
     */
    public function startAttach(User $user, int|string $chatId, int|string $sender, Transaction $transaction): ?string
    {
        $free = TransactionAttachmentRules::MAX_PER_TRANSACTION - $transaction->attachments()->count();

        if ($free <= 0) {
            return 'Already has ' . TransactionAttachmentRules::MAX_PER_TRANSACTION . ' files';
        }

        $this->cancelAttach($chatId, $sender, null);
        $text = '📎 Send a photo or file to attach to ' . $this->attachSummary($user, $transaction)
            . "\n" . TransactionAttachmentRules::LABEL . ', up to 8 MB' . ($free < TransactionAttachmentRules::MAX_PER_TRANSACTION ? " · {$free} more" : '');
        $sent = $this->client->sendMessageResult($chatId, $text, [
            'inline_keyboard' => [[['text' => '↩️ Cancel', 'callback_data' => "attx:{$transaction->id}"]]],
        ]);

        if (!($sent['ok'] ?? false)) {
            return 'Could not start attaching';
        }

        Cache::put(self::attachKey($chatId, $sender), [
            'id' => (int) $transaction->id,
            'prompt' => (int) ($sent['result']['message_id'] ?? 0),
        ], now()->addMinutes(self::ATTACH_TTL_MINUTES));

        return null;
    }

    /** @return null|array{id: int, prompt: int} */
    public function pendingAttach(int|string $chatId, int|string $sender): ?array
    {
        $state = Cache::get(self::attachKey($chatId, $sender));

        return is_array($state) && isset($state['id']) ? $state : null;
    }

    /**
     * Forget a waiting 📎 Attach. With $notice the prompt turns into it (buttons removed).
     */
    public function cancelAttach(int|string $chatId, int|string $sender, ?string $notice = 'Attach cancelled'): bool
    {
        $state = Cache::pull(self::attachKey($chatId, $sender));

        if (!is_array($state)) {
            return false;
        }

        if ($notice !== null && ($state['prompt'] ?? 0) > 0) {
            $this->client->editMessageText($chatId, (int) $state['prompt'], $notice);
        }

        return true;
    }

    /**
     * Transaction id behind a message the user replied to: the id in its inline buttons (saved and
     * text cards, confirm results, the attach prompt), an open editor widget, or the detail open
     * in a /recent widget.
     *
     * @param array<string, mixed> $reply
     */
    public function transactionIdFromReply(int|string $chatId, array $reply): ?int
    {
        foreach (($reply['reply_markup']['inline_keyboard'] ?? []) as $row) {
            foreach ((array) $row as $button) {
                if (is_array($button) && preg_match(self::TX_CALLBACK, (string) ($button['callback_data'] ?? ''), $m)) {
                    return (int) $m[1];
                }
            }
        }

        $messageId = (int) ($reply['message_id'] ?? 0);

        if ($messageId <= 0) {
            return null;
        }

        $id = app(TelegramEditor::class)->transactionIdFor($chatId, $messageId)
            ?? Cache::get(self::recentOpenKey($chatId, $messageId));

        return is_int($id) && $id > 0 ? $id : null;
    }

    /** The /recent widget reports which detail is open (0 = list), so a reply to it can attach. */
    public static function rememberRecentOpen(int|string $chatId, int $widgetMessageId, int $transactionId): void
    {
        $key = self::recentOpenKey($chatId, $widgetMessageId);
        $transactionId > 0 ? Cache::put($key, $transactionId, now()->addHours(2)) : Cache::forget($key);
    }

    public static function attachKey(int|string $chatId, int|string $sender): string
    {
        return "telegram_attach:{$chatId}:{$sender}";
    }

    public function findOwnTransaction(User $user, int $transactionId): ?Transaction
    {
        $transaction = Transaction::with(['tags', 'attachments', 'transactionType'])->find($transactionId);

        if (!$transaction || $transaction->user_id !== $user->id) {
            return null;
        }

        return $transaction;
    }

    public function parseDate(string $raw): ?string
    {
        return $this->quickAdd->parseDate($raw);
    }

    /**
     * Only for a reply to the bot's own "send the amount" question (a receipt waiting for its
     * amount when AI can't read it). Free text never goes through this: it goes to the AI.
     *
     * @return null|array{at: string, amount: float, note: ?string}|array{error: string}
     */
    public function parseAmountReply(string $text, ?User $user = null): ?array
    {
        return $this->quickAdd->parseQuickAdd($text, $user);
    }

    private static function recentOpenKey(int|string $chatId, int $messageId): string
    {
        return "telegram_recent_open:{$chatId}:{$messageId}";
    }
}
