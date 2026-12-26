<?php

namespace App\Channels\Telegram\Handlers;

use App\Channels\Telegram\RichCards;
use App\Channels\Telegram\TelegramClient;
use App\Channels\Telegram\TelegramSupport;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use App\Support\UserFormatter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

/**
 * /find <query>: interactive transaction search with period filter (This month / All time),
 * pagination, period total, and quick Open buttons.
 */
class SearchHandler
{
    public const PER_PAGE = 6;

    public const PERIOD_MONTH = 'm';

    public const PERIOD_ALL = 'a';

    private const CACHE_TTL_MINUTES = 60;

    public function __construct(
        private readonly TelegramClient $client,
        private readonly TelegramSupport $support,
    ) {}

    public function handleCommand(User $user, int|string $chatId, string $text): void
    {
        $query = trim((string) preg_replace('/^\/find(?:@\w+)?\s*/i', '', $text, 1));

        if ($query === '') {
            $this->client->sendMessage(
                $chatId,
                "Usage: /find <query>\nExample: /find coffee",
            );

            return;
        }

        $token = $this->storeQuery($chatId, $query);
        $view = $this->buildView($user, $query, $token, self::PERIOD_MONTH, 0);

        $this->client->sendRichOrHtml($chatId, $view['rich'], $view['html'], $view['reply_markup']);
    }

    public function handleCallback(
        User $user,
        int|string $chatId,
        ?int $messageId,
        string $callbackId,
        string $token,
        string $period,
        int $page,
    ): void {
        $query = $this->loadQuery($chatId, $token);

        if ($query === null) {
            $this->client->answerCallbackQuery($callbackId, 'Search expired. Run /find again');

            return;
        }

        $period = $period === self::PERIOD_ALL ? self::PERIOD_ALL : self::PERIOD_MONTH;
        $view = $this->buildView($user, $query, $token, $period, max(0, $page));

        $this->client->answerCallbackQuery($callbackId);

        if ($messageId !== null) {
            $this->client->editRichOrHtml($chatId, $messageId, $view['rich'], $view['html'], $view['reply_markup']);
        } else {
            $this->client->sendRichOrHtml($chatId, $view['rich'], $view['html'], $view['reply_markup']);
        }
    }

    /**
     * @return array{html: string, rich: string, reply_markup: array<string, mixed>, total: int, net: float}
     */
    public function buildView(User $user, string $query, string $token, string $period, int $page): array
    {
        $builder = $this->queryBuilder($user, $query, $period);
        $all = $builder->with('tags')->latest('at')->latest('id')->get();

        $totalCount = $all->count();
        $totalPages = max(1, (int) ceil($totalCount / self::PER_PAGE));
        $page = max(0, min($page, $totalPages - 1));
        $slice = $all->slice($page * self::PER_PAGE, self::PER_PAGE)->values();

        $standard = $all->filter(static fn (Transaction $tx): bool => !$tx->isTransfer());
        $income = (float) $standard->filter(static fn (Transaction $tx): bool => (float) $tx->amount > 0)->sum('amount');
        $expense = (float) $standard->filter(static fn (Transaction $tx): bool => (float) $tx->amount < 0)->sum('amount');
        $net = $income + $expense;

        $esc = fn (string $value): string => $this->support->escapeHtml($value);
        $periodLabel = $period === self::PERIOD_MONTH
            ? $user->nowInTimezone()->format('F Y')
            : 'All time';

        $header = '🔍 <b>Search:</b> <code>' . $esc($query) . '</code> · ' . $esc($periodLabel);
        $richHeader = '<h3>🔍 Search: ' . RichCards::esc($query) . ' · ' . RichCards::esc($periodLabel) . '</h3>';

        $duplicateTitles = $this->support->duplicateTagTitles($user);

        if ($totalCount === 0) {
            $empty = $period === self::PERIOD_MONTH
                ? 'No matching transactions this month. Tap All time to broaden the search.'
                : 'No matching transactions found.';

            return [
                'html' => "{$header}\n\n<i>{$empty}</i>",
                'rich' => "{$richHeader}<p><i>{$empty}</i></p>",
                'reply_markup' => $this->keyboard($token, $period, 0, 1, []),
                'total' => 0,
                'net' => 0.0,
            ];
        }

        $summaryParts = ["{$totalCount} " . ($totalCount === 1 ? 'entry' : 'entries')];

        if ($expense < 0 && $income > 0) {
            $summaryParts[] = 'Spent ' . UserFormatter::formatMoney($user, abs($expense));
            $summaryParts[] = 'Income ' . $this->support->signedMoney($user, $income);
            $summaryParts[] = 'Net ' . $this->support->signedMoney($user, $net);
        } elseif ($expense < 0) {
            $summaryParts[] = 'Total ' . UserFormatter::formatMoney($user, $expense);
        } elseif ($income > 0) {
            $summaryParts[] = 'Total ' . $this->support->signedMoney($user, $income);
        }

        $summaryLine = implode(' · ', $summaryParts);

        $htmlItems = [];
        $richRows = '';
        $openButtons = [];

        foreach ($slice as $index => $transaction) {
            $num = $page * self::PER_PAGE + $index + 1;
            $amountText = $transaction->isTransfer()
                ? '⇄ ' . UserFormatter::formatMoney($user, (float) $transaction->amount)
                : $this->support->signedMoney($user, (float) $transaction->amount);
            $dateText = $transaction->at->format('d.m.Y');
            $noteText = $this->support->truncateNote($transaction->note);
            $tagLabels = $transaction->tags
                ->map(fn (Tag $tag): string => $this->support->disambiguatedTagLabel($tag, $duplicateTitles))
                ->take(3)
                ->implode(' · ');

            $line = "<b>{$num}.</b> <code>{$dateText}</code> · <b>" . $esc($amountText) . '</b>';

            if ($noteText !== '') {
                $line .= ' — ' . $esc($noteText);
            }

            if ($tagLabels !== '') {
                $line .= "\n   <i>" . $esc($tagLabels) . '</i>';
            }

            $htmlItems[] = $line;

            $richRows .= '<tr><td>' . $num . '</td>'
                . '<td><code>' . $transaction->at->format('d.m') . '</code></td>'
                . '<td><b>' . RichCards::esc($amountText) . '</b></td>'
                . '<td>' . RichCards::esc($noteText !== '' ? $noteText : '—')
                . ($tagLabels !== '' ? '<br><i>' . RichCards::esc($tagLabels) . '</i>' : '') . '</td></tr>';

            $openButtons[] = [
                'text' => 'Open ' . $num,
                'callback_data' => "open:{$transaction->id}",
            ];
        }

        $html = "{$header}\n" . $esc($summaryLine) . "\n\n" . implode("\n\n", $htmlItems);
        $rich = "{$richHeader}<p>" . RichCards::esc($summaryLine) . '</p><table striped compact>' . $richRows . '</table>';

        return [
            'html' => $html,
            'rich' => $rich,
            'reply_markup' => $this->keyboard($token, $period, $page, $totalPages, $openButtons),
            'total' => $totalCount,
            'net' => $net,
        ];
    }

    /**
     * @return HasMany<Transaction, User>
     */
    private function queryBuilder(User $user, string $query, string $period): HasMany
    {
        $builder = $user->transactions();

        if ($period === self::PERIOD_MONTH) {
            $now = $user->nowInTimezone();
            $builder->onDays(
                $now->copy()->startOfMonth()->startOfDay(),
                $now->copy()->endOfMonth()->startOfDay(),
            );
        }

        $escaped = addcslashes($query, '%_\\');
        $like = '%' . $escaped . '%';
        $numeric = $this->parseNumericQuery($query);

        $builder->where(static function (Builder $sub) use ($like, $numeric): void {
            $sub->where('note', 'like', $like)
                ->orWhereHas('tags', static function (Builder $tagQuery) use ($like): void {
                    $tagQuery->where('title', 'like', $like);
                });

            if ($numeric !== null) {
                $sub->orWhereIn('amount', [$numeric, -$numeric]);
            }
        });

        return $builder;
    }

    private function parseNumericQuery(string $query): ?float
    {
        $clean = str_replace([' ', ','], ['', '.'], trim($query));

        if (!preg_match('/^[+-]?\d+(?:\.\d{1,2})?$/', $clean)) {
            return null;
        }

        return round(abs((float) $clean), 2);
    }

    /**
     * @param list<array{text: string, callback_data: string}> $openButtons
     * @return array<string, mixed>
     */
    private function keyboard(string $token, string $period, int $page, int $totalPages, array $openButtons): array
    {
        $rows = [];

        if ($openButtons !== []) {
            foreach (array_chunk($openButtons, 3) as $chunk) {
                $rows[] = $chunk;
            }
        }

        $rows[] = [
            [
                'text' => ($period === self::PERIOD_MONTH ? '✓ ' : '') . '📅 This month',
                'callback_data' => "find:{$token}:" . self::PERIOD_MONTH . ':0',
            ],
            [
                'text' => ($period === self::PERIOD_ALL ? '✓ ' : '') . '🗓 All time',
                'callback_data' => "find:{$token}:" . self::PERIOD_ALL . ':0',
            ],
        ];

        if ($totalPages > 1) {
            $nav = [];

            if ($page > 0) {
                $nav[] = ['text' => '◀️', 'callback_data' => "find:{$token}:{$period}:" . ($page - 1)];
            }

            $nav[] = ['text' => ($page + 1) . '/' . $totalPages, 'callback_data' => 'noop'];

            if ($page < $totalPages - 1) {
                $nav[] = ['text' => '▶️', 'callback_data' => "find:{$token}:{$period}:" . ($page + 1)];
            }

            $rows[] = $nav;
        }

        return ['inline_keyboard' => $rows];
    }

    private function storeQuery(int|string $chatId, string $query): string
    {
        $token = substr(md5($chatId . ':' . $query . ':' . microtime(true)), 0, 8);
        Cache::put($this->cacheKey($chatId, $token), $query, now()->addMinutes(self::CACHE_TTL_MINUTES));

        return $token;
    }

    private function loadQuery(int|string $chatId, string $token): ?string
    {
        $value = Cache::get($this->cacheKey($chatId, $token));

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function cacheKey(int|string $chatId, string $token): string
    {
        return "tg_find:{$chatId}:{$token}";
    }
}
