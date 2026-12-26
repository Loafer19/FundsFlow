<?php

namespace App\Channels\Telegram\Handlers;

use App\Actions\Budgets\CalculateLimitStatusAction;
use App\Actions\Budgets\ListBudgetsAction;
use App\Actions\Budgets\UpdateBudgetAction;
use App\Channels\Telegram\TelegramClient;
use App\Channels\Telegram\TelegramHistory;
use App\Channels\Telegram\TelegramSupport;
use App\Channels\Telegram\Widgets\TelegramWidgetData;
use App\Channels\Telegram\Widgets\TelegramWidgetSync;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\User;
use App\Support\UserFormatter;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * In-bot spending limit editor for /budgets (both HTML widget queries and classic inline keyboard
 * callbacks + typed exact amount reply).
 */
class BudgetLimitHandler
{
    public const CACHE_PREFIX = 'telegram_edit_budget_limit:';

    private const PROMPT_TTL_MINUTES = 10;

    public function __construct(
        private readonly TelegramClient $client,
        private readonly TelegramSupport $support,
        private readonly ListBudgetsAction $listBudgets,
        private readonly UpdateBudgetAction $updateBudget,
        private readonly CalculateLimitStatusAction $limitStatus,
        private readonly TelegramWidgetData $widgetData,
        private readonly TelegramWidgetSync $widgetSync,
        private readonly TelegramHistory $history,
    ) {}

    public function awaiting(int|string $chatId): bool
    {
        return Cache::has(self::CACHE_PREFIX . $chatId);
    }

    public function cancelPrompt(int|string $chatId): void
    {
        Cache::forget(self::CACHE_PREFIX . $chatId);
    }

    /**
     * Widget query: bl:<budgetId>:<amount> — save a new limit directly from budgets.html.
     *
     * @return array<string, mixed>
     */
    public function handleWidgetSave(User $user, int|string $chatId, int $budgetId, string $rawAmount): array
    {
        $amount = $this->parseAmount($rawAmount);

        if ($amount === null) {
            return ['ok' => 0, 'e' => 'Enter a positive limit amount'];
        }

        $budget = $this->findSpendingLimit($user, $budgetId);

        if (!$budget) {
            return ['ok' => 0, 'e' => 'Budget not found'];
        }

        try {
            $this->applyLimit($user, $chatId, $budget, $amount);
        } catch (Throwable) {
            return ['ok' => 0, 'e' => 'Could not update limit'];
        }

        $detail = $this->widgetData->budgetDetail($user, $budgetId);

        return $detail !== null ? ['ok' => 1] + $detail : ['ok' => 1];
    }

    /**
     * Widget query: blp:<budgetId> — ask the user in chat to type an exact limit amount.
     *
     * @return array<string, mixed>
     */
    public function handleWidgetPrompt(User $user, int|string $chatId, int $budgetId): array
    {
        $budget = $this->findSpendingLimit($user, $budgetId);

        if (!$budget) {
            return ['ok' => 0, 'e' => 'Budget not found'];
        }

        $period = $this->activePeriod($budget);
        $label = $budget->label($period);
        $current = $period ? UserFormatter::formatMoney($user, (float) $period->amount) : '';

        $this->startPrompt($chatId, $budgetId);

        $this->client->sendMessage(
            $chatId,
            '✏️ Send the new limit for <b>' . $this->support->escapeHtml($label) . '</b>'
                . ($current !== '' ? ' (current: ' . $this->support->escapeHtml($current) . ')' : '')
                . "\nExample: <code>5000</code>",
            ['inline_keyboard' => [[
                ['text' => '✖️ Cancel', 'callback_data' => 'blc'],
            ]]],
            TelegramSupport::PARSE_HTML,
        );

        return ['ok' => 1];
    }

    /**
     * Classic fallback callback: open or adjust the inline limit editor message.
     */
    public function openInlineEditor(
        User $user,
        int|string $chatId,
        ?int $messageId,
        string $callbackId,
        int $budgetId,
        ?float $draftAmount = null,
    ): void {
        $budget = $this->findSpendingLimit($user, $budgetId);

        if (!$budget) {
            $this->client->answerCallbackQuery($callbackId, 'Budget not found');

            return;
        }

        $period = $this->activePeriod($budget);

        if (!$period) {
            $this->client->answerCallbackQuery($callbackId, 'Budget has no active period');

            return;
        }

        $current = (float) $period->amount;
        $draft = $draftAmount !== null ? max(1.0, round($draftAmount, 2)) : $current;
        $label = $budget->label($period);
        $st = $this->limitStatus->execute($period, $user);

        $esc = fn (string $v): string => $this->support->escapeHtml($v);
        $text = '✏️ <b>Edit limit: ' . $esc($label) . "</b>\n"
            . 'Current: ' . $esc(UserFormatter::formatMoney($user, $current))
            . ' · Spent: ' . $esc(UserFormatter::formatMoney($user, (float) $st['spent'])) . "\n"
            . 'New limit: <b>' . $esc(UserFormatter::formatMoney($user, $draft)) . '</b>';

        $keyboard = $this->inlineEditorKeyboard($budgetId, $draft);

        $this->client->answerCallbackQuery($callbackId);

        if ($messageId !== null) {
            $this->client->editMessageText($chatId, $messageId, $text, $keyboard, TelegramSupport::PARSE_HTML);
        } else {
            $this->client->sendMessage($chatId, $text, $keyboard, TelegramSupport::PARSE_HTML);
        }
    }

    public function handleInlineSave(
        User $user,
        int|string $chatId,
        ?int $messageId,
        string $callbackId,
        int $budgetId,
        string $rawAmount,
    ): void {
        $amount = $this->parseAmount($rawAmount);

        if ($amount === null) {
            $this->client->answerCallbackQuery($callbackId, 'Enter a positive limit amount');

            return;
        }

        $budget = $this->findSpendingLimit($user, $budgetId);

        if (!$budget) {
            $this->client->answerCallbackQuery($callbackId, 'Budget not found');

            return;
        }

        $this->applyLimit($user, $chatId, $budget, $amount);
        $period = $this->activePeriod($budget->fresh('periods.tags') ?? $budget);
        $label = $budget->label($period);
        $formatted = UserFormatter::formatMoney($user, $amount);

        $this->client->answerCallbackQuery($callbackId, 'Limit updated');

        $text = '✅ Updated limit for <b>' . $this->support->escapeHtml($label) . '</b> to <b>'
            . $this->support->escapeHtml($formatted) . '</b>';
        $keyboard = ['inline_keyboard' => [[
            ['text' => '↩️ Back to budgets', 'callback_data' => 'blb'],
        ]]];

        if ($messageId !== null) {
            $this->client->editMessageText($chatId, $messageId, $text, $keyboard, TelegramSupport::PARSE_HTML);
        } else {
            $this->client->sendMessage($chatId, $text, $keyboard, TelegramSupport::PARSE_HTML);
        }
    }

    public function handleInlineTypePrompt(
        User $user,
        int|string $chatId,
        string $callbackId,
        int $budgetId,
    ): void {
        $result = $this->handleWidgetPrompt($user, $chatId, $budgetId);
        $this->client->answerCallbackQuery($callbackId, ($result['ok'] ?? 0) === 1 ? null : (string) ($result['e'] ?? 'Budget not found'));
    }

    public function handleTypedReply(User $user, int|string $chatId, string $text): void
    {
        $state = Cache::get(self::CACHE_PREFIX . $chatId);
        Cache::forget(self::CACHE_PREFIX . $chatId);

        $budgetId = is_array($state) ? (int) ($state['budget_id'] ?? 0) : 0;

        if ($budgetId <= 0) {
            return;
        }

        $amount = $this->parseAmount($text);

        if ($amount === null) {
            $this->startPrompt($chatId, $budgetId);
            $this->client->sendMessage(
                $chatId,
                'Send a positive number for the new limit, e.g. <code>5000</code>',
                ['inline_keyboard' => [[
                    ['text' => '✖️ Cancel', 'callback_data' => 'blc'],
                ]]],
                TelegramSupport::PARSE_HTML,
            );

            return;
        }

        $budget = $this->findSpendingLimit($user, $budgetId);

        if (!$budget) {
            $this->client->sendMessage($chatId, 'Budget not found');

            return;
        }

        $this->applyLimit($user, $chatId, $budget, $amount);
        $period = $this->activePeriod($budget->fresh('periods.tags') ?? $budget);
        $label = $budget->label($period);

        $this->client->sendMessage(
            $chatId,
            '✅ Updated limit for <b>' . $this->support->escapeHtml($label) . '</b> to <b>'
                . $this->support->escapeHtml(UserFormatter::formatMoney($user, $amount)) . '</b>',
            ['inline_keyboard' => [[
                ['text' => '💰 View budgets', 'callback_data' => 'blb'],
            ]]],
            TelegramSupport::PARSE_HTML,
        );
    }

    private function applyLimit(User $user, int|string $chatId, Budget $budget, float $amount): void
    {
        $updated = $this->updateBudget->execute($user, $budget, ['amount' => $amount]);
        $period = $this->activePeriod($updated);
        $label = $updated->label($period);

        $this->history->outcome(
            $chatId,
            $user,
            'Updated budget limit for ' . $label . ' to ' . UserFormatter::formatMoney($user, $amount),
        );

        $this->widgetSync->refresh($user);
    }

    private function findSpendingLimit(User $user, int $budgetId): ?Budget
    {
        $budget = $this->listBudgets->execute($user)
            ->first(static fn (Budget $item): bool => (int) $item->id === $budgetId);

        if (!$budget instanceof Budget || $budget->isGoal()) {
            return null;
        }

        return $budget;
    }

    private function activePeriod(Budget $budget): ?BudgetPeriod
    {
        return $budget->periods->first(static fn (BudgetPeriod $period): bool => $period->ends_at === null);
    }

    private function parseAmount(string $raw): ?float
    {
        $clean = str_replace([' ', ','], ['', '.'], trim($raw));

        if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $clean)) {
            return null;
        }

        $value = round((float) $clean, 2);

        return $value > 0 ? $value : null;
    }

    private function startPrompt(int|string $chatId, int $budgetId): void
    {
        Cache::put(
            self::CACHE_PREFIX . $chatId,
            ['budget_id' => $budgetId],
            now()->addMinutes(self::PROMPT_TTL_MINUTES),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function inlineEditorKeyboard(int $budgetId, float $draft): array
    {
        $stepSmall = $draft >= 1000 ? 100.0 : 50.0;
        $stepLarge = $draft >= 1000 ? 500.0 : 250.0;

        $fmt = static fn (float $v): string => rtrim(rtrim(number_format(max(1.0, round($v, 2)), 2, '.', ''), '0'), '.');

        return ['inline_keyboard' => [
            [
                ['text' => '-' . (int) $stepLarge, 'callback_data' => "bls:{$budgetId}:" . $fmt($draft - $stepLarge)],
                ['text' => '-' . (int) $stepSmall, 'callback_data' => "bls:{$budgetId}:" . $fmt($draft - $stepSmall)],
                ['text' => '+' . (int) $stepSmall, 'callback_data' => "bls:{$budgetId}:" . $fmt($draft + $stepSmall)],
                ['text' => '+' . (int) $stepLarge, 'callback_data' => "bls:{$budgetId}:" . $fmt($draft + $stepLarge)],
            ],
            [
                ['text' => '⌨️ Exact amount', 'callback_data' => "blt:{$budgetId}"],
            ],
            [
                ['text' => '✅ Save', 'callback_data' => "blv:{$budgetId}:" . $fmt($draft)],
                ['text' => '↩️ Back', 'callback_data' => 'blb'],
                ['text' => '✖️ Cancel', 'callback_data' => 'blc'],
            ],
        ]];
    }
}
