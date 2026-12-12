<?php

namespace App\Services\Wallet;

use App\Actions\Transactions\CreateTransactionAction;
use App\Enums\TransactionSource;
use App\Models\MonobankTagRule;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WalletWebhook;
use App\Services\Monobank\MerchantNormalizer;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Turns whatever a phone automation posts into a FundsFlow transaction: an iOS Shortcuts "Transaction"
 * automation (Apple Pay), a MacroDroid / Tasker notification trigger (Google Wallet), or plain JSON /
 * form data. Amounts arrive as numbers or localized strings ("₴120.50", "1 250,00 UAH", "-350"); a raw
 * notification text is parsed for the amount and the merchant when no amount field is sent.
 */
class WalletWebhookService
{
    public const EXTERNAL_SOURCE = 'wallet';

    /** An identical webhook transaction (amount + merchant) inside this window is a retry, not a new purchase. */
    public const DEDUPE_SECONDS = 120;

    public const SOURCES = ['apple_pay', 'google_wallet', 'shortcut', 'macrodroid', 'tasker', 'webhook', 'test'];

    private const AMOUNT_KEYS = ['amount', 'sum', 'value', 'price', 'total'];

    private const MERCHANT_KEYS = ['merchant', 'merchant_name', 'payee', 'store', 'name', 'title', 'description'];

    private const TEXT_KEYS = ['text', 'notification', 'notification_text', 'message', 'body', 'raw', 'content'];

    private const ACCOUNT_KEYS = ['account', 'card', 'wallet', 'pass', 'account_name', 'card_name'];

    private const TAG_KEYS = ['tags', 'tag', 'category', 'categories'];

    private const DATE_KEYS = ['date', 'timestamp', 'time', 'datetime', 'at', 'created_at'];

    private const ID_KEYS = ['id', 'external_id', 'transaction_id'];

    private const CURRENCY = '(?:[€$£₴₽¥₸₼₹]|zł|uah|usd|eur|gbp|pln|chf|czk|грн\.?)';

    private const NUMBER = '(\d{1,3}(?:[ \x{00A0}\x{202F}\x{2009}\']\d{3})+(?:[.,]\d{1,2})?|\d+(?:[.,]\d+)*)';

    /** Notification titles that name the app, not the merchant. */
    private const GENERIC_TITLES = '/^(?:google\s*(?:pay|wallet)|g\s*pay|apple\s*pay|wallet|payment|purchase|transaction|notification|оплата|покупка|платіж)$/iu';

    private const INCOME_WORDS = '/\b(?:received|refund(?:ed)?|credited|top[- ]?up|deposit(?:ed)?|cashback|incoming)\b|зарахування|надходження|повернення|поповнення/iu';

    public function __construct(private readonly CreateTransactionAction $createTransaction) {}

    /**
     * Creates the webhook or rotates its token. The plain token is returned once and never stored.
     *
     * @return array{webhook: WalletWebhook, token: string}
     */
    public function issueToken(User $user): array
    {
        $token = 'ffw_' . Str::random(40);

        $webhook = WalletWebhook::query()->firstOrNew(['user_id' => $user->id]);
        $webhook->forceFill([
            'user_id' => $user->id,
            'token_hash' => WalletWebhook::hashToken($token),
            'token_prefix' => substr($token, 0, 8),
        ])->save();

        return ['webhook' => $webhook->fresh(), 'token' => $token];
    }

    public function findByToken(?string $token): ?WalletWebhook
    {
        $token = trim((string) $token);

        if ($token === '' || strlen($token) > 200) {
            return null;
        }

        $hash = WalletWebhook::hashToken($token);
        $webhook = WalletWebhook::query()->where('token_hash', $hash)->first();

        return $webhook && hash_equals((string) $webhook->token_hash, $hash) ? $webhook : null;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @throws ValidationException when no amount can be found
     *
     * @return array{transaction: Transaction, duplicate: bool, matched: array<string, mixed>}
     */
    public function ingest(WalletWebhook $webhook, array $payload, bool $test = false): array
    {
        /** @var User $user */
        $user = $webhook->user;
        $parsed = $this->parse($payload);

        if ($parsed['amount'] === null || abs($parsed['amount']) < 0.005) {
            throw ValidationException::withMessages([
                'amount' => 'Could not find an amount. Send "amount" (e.g. 120.50) or a notification "text" like "Paid ₴120.50 at Silpo".',
            ]);
        }

        $note = $parsed['merchant'] ?? 'Wallet payment';
        $amount = $parsed['type'] === 'income' ? $parsed['amount'] : -$parsed['amount'];

        $existing = $this->findDuplicate($user, $amount, $note, $parsed['external_id']);

        if ($existing) {
            $webhook->forceFill(['last_received_at' => now()])->save();

            return [
                'transaction' => $existing->load(['tags', 'attachments', 'transactionType']),
                'duplicate' => true,
                'matched' => ['account' => null, 'tags' => [], 'tags_from' => null, 'unmatched_tags' => []],
            ];
        }

        $account = $this->matchAccount($user, $parsed['account'], $parsed['text'], $webhook);
        [$categoryIds, $tagsFrom, $unmatched] = $this->matchCategories($user, $parsed['tags'], $note, (bool) $webhook->auto_match_tags);

        $source = $test ? 'test' : ($parsed['source'] ?? 'webhook');

        $transaction = $this->createTransaction->execute($user, [
            'at' => $this->parseDate($parsed['date'], $user),
            'amount' => round($amount, 2),
            'note' => Str::limit($note, 250, ''),
            'tags' => array_values(array_unique([...$categoryIds, ...($account ? [(int) $account->id] : [])])),
            'external_source' => self::EXTERNAL_SOURCE,
            'external_id' => $parsed['external_id'] ?? (string) Str::uuid(),
            'external_meta' => array_filter([
                'source' => $source,
                'merchant' => $parsed['merchant'],
                'account_hint' => $parsed['account'],
                'text' => $parsed['text'] !== null ? Str::limit($parsed['text'], 500, '') : null,
                'test' => $test ?: null,
            ], fn ($value) => $value !== null),
        ], TransactionSource::Webhook);

        $webhook->forceFill([
            'last_received_at' => now(),
            'received_count' => (int) $webhook->received_count + 1,
        ])->save();

        return [
            'transaction' => $transaction,
            'duplicate' => false,
            'matched' => [
                'account' => $account ? ['id' => (int) $account->id, 'title' => $account->title] : null,
                'tags' => $user->tags()->whereIn('id', $categoryIds)->get(['id', 'title'])
                    ->map(fn (Tag $tag) => ['id' => (int) $tag->id, 'title' => $tag->title])->values()->all(),
                'tags_from' => $tagsFrom,
                'unmatched_tags' => $unmatched,
            ],
        ];
    }

    /**
     * Field aliases, case-insensitive keys, a nested "transaction" / "data" object, and a raw notification
     * text for whatever the structured fields leave out.
     *
     * @param array<string, mixed> $payload
     * @return array{amount: ?float, type: string, merchant: ?string, text: ?string, account: ?string, tags: list<string>, date: mixed, source: ?string, external_id: ?string}
     */
    public function parse(array $payload): array
    {
        $data = $this->normalizeKeys($payload);
        $text = $this->firstString($data, self::TEXT_KEYS);
        $merchant = $this->firstString($data, self::MERCHANT_KEYS, true);
        $rawAmount = $this->first($data, self::AMOUNT_KEYS);

        // A description / title that is itself a notification ("Paid €4.50 at Cafe") counts as text.
        if ($text === null && $merchant !== null && $rawAmount === null && preg_match('/\d/', $merchant)) {
            $text = $merchant;
            $merchant = null;
        }

        $amount = self::parseAmount($rawAmount);
        $negative = $amount !== null && $amount < 0;

        if ($amount === null && $text !== null) {
            $amount = self::amountFromText($text);
            $negative = $amount !== null && $amount < 0;
        }

        if ($merchant === null && $text !== null) {
            $merchant = self::merchantFromText($text);
        }

        $typeField = mb_strtolower((string) ($this->firstString($data, ['type', 'kind', 'direction']) ?? ''));
        $type = match (true) {
            in_array($typeField, ['income', 'credit', 'in', 'incoming', 'refund'], true) => 'income',
            in_array($typeField, ['expense', 'debit', 'out', 'outgoing', 'payment'], true) => 'expense',
            $negative => 'expense',
            $text !== null && preg_match(self::INCOME_WORDS, $text) === 1 => 'income',
            default => 'expense',
        };

        $source = mb_strtolower((string) ($this->firstString($data, ['source', 'app']) ?? ''));
        $source = str_replace([' ', '-'], '_', $source);

        return [
            'amount' => $amount !== null ? abs($amount) : null,
            'type' => $type,
            'merchant' => $merchant !== null ? self::cleanMerchant($merchant) : null,
            'text' => $text,
            'account' => $this->firstString($data, self::ACCOUNT_KEYS),
            'tags' => $this->tagNames($this->first($data, self::TAG_KEYS)),
            'date' => $this->first($data, self::DATE_KEYS),
            'source' => in_array($source, self::SOURCES, true) ? $source : ($source !== '' ? 'webhook' : null),
            'external_id' => ($id = $this->firstString($data, self::ID_KEYS)) !== null ? Str::limit($id, 180, '') : null,
        ];
    }

    /**
     * Signed amount from a number or a localized string: "120,50", "₴120.50", "$14.99", "1 250,00 UAH",
     * "-350", "(12.00)". Null when there is no number.
     */
    public static function parseAmount(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? round((float) $value, 2) : null;
        }

        if (!is_string($value) || !preg_match('/' . self::NUMBER . '/u', $value, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $before = substr($value, 0, $match[1][1]);
        $number = self::normalizeNumber($match[1][0]);

        if ($number === null) {
            return null;
        }

        return preg_match('/[-−–(]/u', $before) ? -$number : $number;
    }

    /**
     * The amount in a notification: a number next to a currency first ("€4.50", "350 UAH"), else the first
     * number that is not a card mask, a time or a date.
     */
    public static function amountFromText(string $text): ?float
    {
        $sign = '([-−–+]?)';
        $patterns = [
            '/' . $sign . '\s*' . self::CURRENCY . '\s*' . $sign . '\s*' . self::NUMBER . '/iu',
            '/' . $sign . '\s*' . self::NUMBER . '\s*' . self::CURRENCY . '(?![\p{L}])/iu',
        ];

        $best = null;

        foreach ($patterns as $i => $pattern) {
            if (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE)) {
                $number = self::normalizeNumber($i === 0 ? $m[3][0] : $m[2][0]);
                $negative = in_array($m[1][0], ['-', '−', '–'], true) || ($i === 0 && in_array($m[2][0], ['-', '−', '–'], true));

                if ($number !== null && ($best === null || $m[0][1] < $best[0])) {
                    $best = [$m[0][1], $negative ? -$number : $number];
                }
            }
        }

        if ($best !== null) {
            return $best[1];
        }

        preg_match_all('/([-−–]?)(?<![*•#\d.,:\/])' . self::NUMBER . '(?![\d:\/])/u', $text, $all, PREG_SET_ORDER);

        foreach ($all as $m) {
            $number = self::normalizeNumber($m[2]);

            if ($number !== null) {
                return $m[1] !== '' ? -$number : $number;
            }
        }

        return null;
    }

    /**
     * "Paid €4.50 at Cafe" → "Cafe"; "Silpo: -350.00 UAH" → "Silpo"; "Оплата 120,50 ₴ Сільпо" → "Сільпо".
     */
    public static function merchantFromText(string $text): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        if (preg_match('/(?:^|\s)(?:at|to|from|@)\s+(.+)$/iu', $text, $m)) {
            $candidate = preg_split('/\s+(?:on|with|using|via|by|card|for)\s|[,;!(]|\.\s|\s[-–—]\s/iu', $m[1])[0] ?? '';
            $candidate = self::cleanMerchant($candidate);

            if ($candidate !== '' && preg_match('/\p{L}/u', $candidate)) {
                return $candidate;
            }
        }

        if (preg_match('/^([^:]{2,80}):\s*\S/u', $text, $m)) {
            $candidate = self::cleanMerchant($m[1]);

            if ($candidate !== '' && preg_match('/\p{L}/u', $candidate) && !preg_match('/\d/', $candidate) && !preg_match(self::GENERIC_TITLES, $candidate)) {
                return $candidate;
            }
        }

        $rest = preg_replace('/[-−–+]?\s*' . self::CURRENCY . '?\s*[-−–+]?\s*' . self::NUMBER . '\s*' . self::CURRENCY . '?(?![\p{L}])/iu', ' ', $text) ?? $text;
        $rest = preg_replace('/\b(?:you|have|paid|pay|payment|purchase|spent|approved|successful|transaction|card|google\s*pay|google\s*wallet|apple\s*pay|with|using)\b|оплата|покупка|списання|картка|успішна/iu', ' ', $rest) ?? $rest;
        $rest = self::cleanMerchant($rest);

        return $rest !== '' && preg_match('/\p{L}/u', $rest) ? Str::limit($rest, 120, '') : null;
    }

    private static function cleanMerchant(string $value): string
    {
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return Str::limit(trim($value, " \t\n\r\0\x0B-–—,.;:!*•\"'"), 190, '');
    }

    private static function normalizeNumber(string $token): ?float
    {
        $number = preg_replace('/[ \x{00A0}\x{202F}\x{2009}\']/u', '', $token) ?? $token;
        $dot = strrpos($number, '.');
        $comma = strrpos($number, ',');

        if ($dot !== false && $comma !== false) {
            $decimal = $dot > $comma ? '.' : ',';
            $number = str_replace($decimal === '.' ? ',' : '.', '', $number);
            $number = str_replace(',', '.', $number);
        } elseif ($comma !== false) {
            $number = preg_match('/^\d{1,3}(?:,\d{3})+$/', $number) ? str_replace(',', '', $number) : str_replace(',', '.', $number);
        } elseif ($dot !== false && preg_match('/^\d{1,3}(?:\.\d{3}){2,}$/', $number)) {
            $number = str_replace('.', '', $number);
        }

        if (!preg_match('/^\d+(?:\.\d+)?$/', $number)) {
            return null;
        }

        return round((float) $number, 2);
    }

    private function findDuplicate(User $user, float $amount, string $note, ?string $externalId): ?Transaction
    {
        $base = Transaction::query()->where('user_id', $user->id)->where('external_source', self::EXTERNAL_SOURCE);

        if ($externalId !== null) {
            $byId = (clone $base)->where('external_id', $externalId)->first();

            if ($byId) {
                return $byId;
            }
        }

        $key = MerchantNormalizer::normalize($note);

        return (clone $base)
            ->where('created_at', '>=', now()->subSeconds(self::DEDUPE_SECONDS))
            ->latest('id')
            ->get()
            ->first(fn (Transaction $tx) => abs((float) $tx->amount - $amount) < 0.005 && MerchantNormalizer::normalize($tx->note) === $key);
    }

    /**
     * The card / wallet name against the user's account tags: exact title, then either one containing the
     * other (longest title wins). No hint: an account title inside the notification text. Else the default.
     */
    private function matchAccount(User $user, ?string $hint, ?string $text, WalletWebhook $webhook): ?Tag
    {
        /** @var Collection<int, Tag> $accounts */
        $accounts = $user->tags()->where('role', Tag::ROLE_ACCOUNT)->get(['id', 'title', 'role']);
        $lower = fn (?string $value) => mb_strtolower(trim((string) $value));
        $match = null;

        if ($hint !== null && $lower($hint) !== '') {
            $needle = $lower($hint);
            $match = $accounts->first(fn (Tag $tag) => $lower($tag->title) === $needle)
                ?? $accounts
                    ->filter(fn (Tag $tag) => mb_strlen($lower($tag->title)) >= 2 && (str_contains($needle, $lower($tag->title)) || str_contains($lower($tag->title), $needle)))
                    ->sortByDesc(fn (Tag $tag) => mb_strlen($tag->title))
                    ->first();
        } elseif ($text !== null) {
            $haystack = $lower($text);
            $match = $accounts
                ->filter(fn (Tag $tag) => mb_strlen($lower($tag->title)) >= 3 && str_contains($haystack, $lower($tag->title)))
                ->sortByDesc(fn (Tag $tag) => mb_strlen($tag->title))
                ->first();
        }

        if ($match) {
            return $match;
        }

        return $webhook->default_account_tag_id
            ? $accounts->first(fn (Tag $tag) => (int) $tag->id === (int) $webhook->default_account_tag_id)
            : null;
    }

    /**
     * @param list<string> $names
     * @return array{0: list<int>, 1: ?string, 2: list<string>}
     */
    private function matchCategories(User $user, array $names, string $merchant, bool $autoMatch): array
    {
        /** @var Collection<int, Tag> $categories */
        $categories = $user->tags()->where('role', Tag::ROLE_CATEGORY)->get(['id', 'title', 'role']);

        if ($names !== []) {
            $ids = [];
            $unmatched = [];

            foreach ($names as $name) {
                $needle = mb_strtolower($name);
                $tag = $categories->first(fn (Tag $tag) => mb_strtolower(trim($tag->title)) === $needle || (ctype_digit($name) && (int) $tag->id === (int) $name));

                if ($tag) {
                    $ids[] = (int) $tag->id;
                } else {
                    $unmatched[] = $name;
                }
            }

            if ($ids !== [] || !$autoMatch) {
                return [array_values(array_unique($ids)), $ids !== [] ? 'payload' : null, $unmatched];
            }
        }

        $unmatched ??= [];

        if (!$autoMatch) {
            return [[], null, $unmatched];
        }

        $key = MerchantNormalizer::normalize($merchant);
        $live = $categories->keyBy(fn (Tag $tag) => (int) $tag->id);

        if ($key !== null) {
            $recent = $user->transactions()->standard()
                ->whereNotNull('note')
                ->latest('at')->latest('id')
                ->limit(500)
                ->with('tags')
                ->get(['id', 'note', 'at']);

            foreach ($recent as $transaction) {
                if (MerchantNormalizer::normalize($transaction->note) !== $key) {
                    continue;
                }

                $ids = $transaction->tags
                    ->filter(fn (Tag $tag) => $live->has((int) $tag->id))
                    ->map(fn (Tag $tag) => (int) $tag->id)->values()->all();

                if ($ids !== []) {
                    return [$ids, 'history', $unmatched];
                }
            }

            $ruleTag = MonobankTagRule::query()->where('user_id', $user->id)->where('merchant_key', $key)->value('tag_id');

            if ($ruleTag && $live->has((int) $ruleTag)) {
                return [[(int) $ruleTag], 'history', $unmatched];
            }
        }

        $haystack = mb_strtolower($merchant);
        $byTitle = $categories
            ->filter(function (Tag $tag) use ($haystack) {
                $title = mb_strtolower(trim($tag->title));

                return mb_strlen($title) >= 3
                    && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($title, '/') . '(?![\p{L}\p{N}])/u', $haystack) === 1;
            })
            ->sortByDesc(fn (Tag $tag) => mb_strlen($tag->title))
            ->first();

        return $byTitle ? [[(int) $byTitle->id], 'title', $unmatched] : [[], null, $unmatched];
    }

    private function parseDate(mixed $value, User $user): string
    {
        $timezone = $user->timezone();
        $now = now($timezone);

        try {
            if ($value === null || $value === '' || is_array($value) || is_bool($value)) {
                return $now->format('Y-m-d H:i:s');
            }

            if (is_numeric($value)) {
                $seconds = (float) $value;
                $seconds = $seconds > 1e11 ? $seconds / 1000 : $seconds;

                return $seconds > 1e8
                    ? Carbon::createFromTimestamp((int) $seconds, $timezone)->format('Y-m-d H:i:s')
                    : $now->format('Y-m-d H:i:s');
            }

            $string = trim(str_ireplace(' at ', ' ', (string) $value));

            if (preg_match('/^(\d{4}-\d{2}-\d{2})$/', $string, $m)) {
                return $m[1] === $now->toDateString() ? $now->format('Y-m-d H:i:s') : $m[1] . ' 00:00:00';
            }

            if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})(?:[ T,]+(\d{1,2}):(\d{2}))?$/', $string, $m)) {
                $date = Carbon::create((int) $m[3], (int) $m[2], (int) $m[1], (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), 0, $timezone);
            } else {
                $date = preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/i', $string)
                    ? Carbon::parse($string)->setTimezone($timezone)
                    : Carbon::parse($string, $timezone);
            }

            // A phone with a wrong clock or a garbled date: keep the transaction, file it under now.
            if ($date->year < 2000 || $date->greaterThan($now->copy()->addDay())) {
                return $now->format('Y-m-d H:i:s');
            }

            return $date->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return $now->format('Y-m-d H:i:s');
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function normalizeKeys(array $payload): array
    {
        $data = [];

        foreach ($payload as $key => $value) {
            $data[str_replace([' ', '-'], '_', mb_strtolower(trim((string) $key)))] = $value;
        }

        foreach (['transaction', 'data', 'payload'] as $nested) {
            if (isset($data[$nested]) && is_array($data[$nested]) && !array_is_list($data[$nested])) {
                $data = [...$this->normalizeKeys($data[$nested]), ...array_diff_key($data, [$nested => true])];
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $keys
     */
    private function first(array $data, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '') {
                return $data[$key];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $keys
     */
    private function firstString(array $data, array $keys, bool $skipGeneric = false): ?string
    {
        foreach ($keys as $key) {
            $value = $data[$key] ?? null;

            if (!is_string($value) && !is_int($value) && !is_float($value)) {
                continue;
            }

            $value = trim((string) $value);

            if ($value === '' || ($skipGeneric && preg_match(self::GENERIC_TITLES, $value))) {
                continue;
            }

            return mb_substr($value, 0, 1000);
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function tagNames(mixed $value): array
    {
        $items = is_array($value) ? $value : (is_string($value) || is_int($value) ? preg_split('/[,;\n]/u', (string) $value) : []);

        return collect($items)
            ->filter(fn ($item) => is_string($item) || is_int($item))
            ->map(fn ($item) => trim(ltrim(trim((string) $item), '#')))
            ->filter(fn (string $item) => $item !== '')
            ->unique()->take(10)->values()->all();
    }
}
