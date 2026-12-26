<?php

namespace App\Channels\Telegram\Handlers;

use App\Actions\Agent\AgentHistory;
use App\Actions\Telegram\RunTelegramAgentAction;
use App\Actions\Telegram\TranscribeTelegramAudioAction;
use App\Channels\Telegram\TelegramChatSession;
use App\Channels\Telegram\TelegramClient;
use App\Channels\Telegram\TelegramCopy;
use App\Channels\Telegram\TelegramEditor;
use App\Channels\Telegram\TelegramHistory;
use App\Channels\Telegram\TelegramSupport;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Throwable;

class MessageHandler
{
    /** Telegram Bot API download limit for getFile. */
    private const MAX_VOICE_BYTES = 20 * 1024 * 1024;

    public function __construct(
        private readonly TelegramClient $client,
        private readonly TelegramSupport $support,
        private readonly AuthHandler $authHandler,
        private readonly MenuHandler $menuHandler,
        private readonly EditAmountHandler $editAmountHandler,
        private readonly MediaHandler $mediaHandler,
        private readonly NaturalLanguageHandler $naturalLanguageHandler,
        private readonly TelegramChatSession $session,
        private readonly TranscribeTelegramAudioAction $transcribeAudio,
        private readonly AgentHistory $history,
        private readonly TelegramHistory $notes,
        private readonly SupportHandler $supportHandler,
        private readonly TelegramEditor $editor,
        private readonly TextEditorHandler $textEditor,
        private readonly SearchHandler $searchHandler,
        private readonly BudgetLimitHandler $budgetLimits,
    ) {}

    /**
     * @param array<string, mixed> $message
     */
    public function handleMessage(array $message): void
    {
        $chatId = $message['chat']['id'];
        $telegramUserId = isset($message['from']['id']) ? (int) $message['from']['id'] : $chatId;
        $text = trim((string) ($message['text'] ?? ''));

        if ($text === '') {
            return;
        }

        // Text or a command instead of the file a 📎 Attach prompt asked for: drop the prompt, go on.
        $this->support->cancelAttach($chatId, $telegramUserId);

        $this->handleIncomingText($chatId, $telegramUserId, $text, replyTo: $this->messageId($message), quoted: $this->quotedBotText($message));
    }

    /**
     * Telegram voice note or audio file → STT → same path as typed text.
     *
     * @param array<string, mixed> $message
     */
    public function handleVoiceMessage(array $message): void
    {
        $chatId = $message['chat']['id'];
        $telegramUserId = isset($message['from']['id']) ? (int) $message['from']['id'] : $chatId;
        $this->support->cancelAttach($chatId, $telegramUserId);

        $user = $this->support->resolveUser($chatId);

        if (!$user) {
            $this->client->sendMessage($chatId, TelegramCopy::NOT_LINKED);

            return;
        }

        $this->session->touch($telegramUserId, $chatId);

        if (!$this->transcribeAudio->isConfigured()) {
            $this->client->sendMessage(
                $chatId,
                "Voice messages aren't available yet (speech-to-text isn't configured). Type your message instead",
            );

            return;
        }

        if (!$this->transcribeAudio->hasQuota($user)) {
            $this->support->sendQuotaExhausted($chatId, $user, $this->transcribeAudio->quota());

            return;
        }

        $file = $this->extractVoiceOrAudioFile($message);

        if ($file === null) {
            $this->client->sendMessage($chatId, "Couldn't read that voice message. Try again or type instead");

            return;
        }

        if (!$this->client->statusDraft($chatId, 'Transcribing voice', 'record_voice')) {
            $this->client->sendMessage($chatId, 'Listening…');
        }

        $downloaded = $this->downloadVoiceFile($chatId, $file);

        if ($downloaded === null) {
            return;
        }

        [$contents, $meta] = $downloaded;
        $transcript = $this->transcribeAudio->execute($user, $contents, $meta['name'], $meta['mime']);

        if ($transcript === null) {
            $this->client->sendMessage(
                $chatId,
                "Couldn't transcribe that voice message. Try again or type instead",
            );

            return;
        }

        if ($transcript === '') {
            $this->client->sendMessage(
                $chatId,
                "Didn't catch any speech. Try again closer to the mic, or type instead",
            );

            return;
        }

        // One shared-quota decrement per voice message that successfully hits STT.
        // Downstream NL/receipt AI calls may consume additional units like typed text.
        $this->transcribeAudio->consumeQuota($user);
        $remainingAfterStt = $this->transcribeAudio->quota()->remaining($user);

        $this->client->sendMessage($chatId, 'Heard: ' . $transcript);

        // Caption-style: if the voice was sent with a caption, ignore it — transcript is the command.
        $this->handleIncomingText(
            $chatId,
            $telegramUserId,
            $transcript,
            skipAuthGate: true,
            user: $user,
            replyTo: $this->messageId($message),
            quoted: $this->quotedBotText($message),
        );

        // If NL also ran and consumed, it already sent a low-remaining hint.
        // Otherwise hint here when STT alone left the budget low.
        if ($this->transcribeAudio->quota()->remaining($user) === $remainingAfterStt) {
            $hint = $this->transcribeAudio->quota()->lowRemainingHint($user);

            if ($hint !== null) {
                $this->client->sendMessage($chatId, $hint);
            }
        }
    }

    /**
     * @param array<string, mixed> $message
     */
    private function messageId(array $message): ?int
    {
        return is_int($message['message_id'] ?? null) ? $message['message_id'] : null;
    }

    /**
     * Text of the bot message the user replied to (context for the assistant), cut short.
     *
     * @param array<string, mixed> $message
     */
    private function quotedBotText(array $message): ?string
    {
        $replied = $message['reply_to_message'] ?? null;

        if (!is_array($replied) || ($replied['from']['is_bot'] ?? false) !== true) {
            return null;
        }
        $text = trim((string) ($replied['text'] ?? $replied['caption'] ?? ''));

        return $text !== '' ? mb_substr($text, 0, 500) : null;
    }

    /**
     * Shared entry for typed text and post-STT transcripts.
     */
    private function handleIncomingText(
        int|string $chatId,
        int|string $telegramUserId,
        string $text,
        bool $skipAuthGate = false,
        ?User $user = null,
        ?int $replyTo = null,
        ?string $quoted = null,
    ): void {
        if (str_starts_with($text, '/start')) {
            $this->authHandler->handleStart([
                'chat' => ['id' => $chatId],
                'from' => ['id' => $telegramUserId],
                'text' => $text,
            ]);

            return;
        }

        if ($text === '/help') {
            $this->support->sendHelp($chatId);

            return;
        }

        if ($text === '/app') {
            $this->support->sendMiniAppHint($chatId);

            return;
        }

        if ($user === null) {
            $user = $this->support->resolveUser($chatId);
        }

        if (!$user) {
            if ($text === '/unlink') {
                $this->client->sendMessage($chatId, "This chat isn't linked to a FundsFlow account");

                return;
            }

            if (!$skipAuthGate) {
                $this->client->sendMessage($chatId, TelegramCopy::NOT_LINKED);
            }

            return;
        }

        $this->session->touch($telegramUserId, $chatId);

        // Menu views: one line each in the assistant memory shared with the web chat.
        $view = match (true) {
            $text === '/month' || $text === TelegramSupport::MENU_MONTH => 'Month summary',
            $text === '/recent' || $text === TelegramSupport::MENU_RECENT => 'Recent transactions',
            $text === '/tags' || $text === TelegramSupport::MENU_TAGS => 'Tags',
            $text === '/budgets' || $text === TelegramSupport::MENU_BUDGETS => 'Budgets',
            $text === '/recurring' || $text === TelegramSupport::MENU_RECURRING => 'Recurring rules',
            $text === '/add' || $text === TelegramSupport::MENU_ADD => 'Quick add',
            $text === '/notifications' => 'Notification settings',
            default => null,
        };

        if ($view !== null) {
            $this->notes->outcome($chatId, $user, "Shown in Telegram: {$view}");
        }

        match (true) {
            $text === '/month' || $text === TelegramSupport::MENU_MONTH => $this->menuHandler->sendMonthSummary($user, $chatId, $telegramUserId),
            $text === '/recent' || $text === TelegramSupport::MENU_RECENT => $this->menuHandler->sendRecent($user, $chatId, $telegramUserId),
            $text === '/tags' || $text === TelegramSupport::MENU_TAGS => $this->menuHandler->sendTags($user, $chatId, $telegramUserId),
            $text === '/budgets' || $text === TelegramSupport::MENU_BUDGETS => $this->menuHandler->sendBudgets($user, $chatId, $telegramUserId),
            $text === '/add' || $text === TelegramSupport::MENU_ADD => $this->menuHandler->sendAddWidget($user, $chatId),
            $text === '/recurring' || $text === TelegramSupport::MENU_RECURRING => $this->menuHandler->sendRecurring($user, $chatId),
            $text === TelegramSupport::MENU_WEB => $this->support->sendMiniAppHint($chatId),
            $text === '/website' => $this->authHandler->sendWebsiteLoginCode($user, $chatId),
            $text === '/notifications' => $this->menuHandler->sendNotifications($user, $chatId),
            $text === '/mute' => $this->authHandler->handleMute($chatId, true),
            $text === '/unmute' => $this->authHandler->handleMute($chatId, false),
            $text === '/unlink' => $this->authHandler->handleUnlink($chatId),
            (bool) preg_match('/^\/(reset|new)(@\w+)?$/', $text) => $this->resetConversation($user, $chatId, $telegramUserId),
            SupportHandler::matches($text) => $this->supportHandler->handle($user, $chatId, $text),
            str_starts_with($text, '/newtag') => $this->menuHandler->handleNewTag($user, $chatId, $text),
            (bool) preg_match('/^\/find(?:@\w+)?(?:\s|$)/i', $text) => $this->searchHandler->handleCommand($user, $chatId, $text),
            (bool) preg_match('/^\/[A-Za-z0-9_]+(@\w+)?$/', $text) => $this->handleUnknownCommand($chatId, $text),
            default => $this->handleDefaultText($user, $chatId, $text, $telegramUserId, $replyTo, $quoted),
        };
    }

    /**
     * A bare slash command the bot doesn't know (e.g. the removed /summary): the closest commands
     * and a pointer to /help instead of the AI path, so it costs no AI quota. In groups it stays
     * silent, since the command may be meant for another bot.
     */
    private function handleUnknownCommand(int|string $chatId, string $text): void
    {
        if ((int) $chatId > 0) {
            $suggestions = implode(', ', array_map(fn (string $name): string => '/' . $name, $this->support->suggestCommands($text)));

            $this->client->sendMessage($chatId, "Unknown command. Did you mean {$suggestions}? All commands: /help");
        }
    }

    /**
     * /reset, /new: forget this chat's assistant session (pending question / preview,
     * summary) and, in a private chat, the conversation memory shared with the web assistant.
     */
    private function resetConversation(User $user, int|string $chatId, int|string $telegramUserId): void
    {
        $this->session->clear($telegramUserId, $chatId);

        if (RunTelegramAgentAction::isPrivate($chatId, $telegramUserId)) {
            $this->history->clear($user);
            $this->client->sendMessage($chatId, 'Started a new conversation. The assistant forgot earlier messages here and in the web chat.');

            return;
        }

        $this->client->sendMessage($chatId, 'Started a new conversation in this chat');
    }

    private function handleDefaultText(
        User $user,
        int|string $chatId,
        string $text,
        int|string $telegramUserId,
        ?int $replyTo = null,
        ?string $quoted = null,
    ): void {
        if ($this->naturalLanguageHandler->handlePendingAskAnswer($user, $chatId, $text, $telegramUserId, $replyTo, $quoted)) {
            return;
        }

        // Reply to an import's "these tags don't exist" question (or another edit of that import).
        if ($this->mediaHandler->handleImportReply($user, $chatId, $telegramUserId, $text)) {
            return;
        }

        if ($this->textEditor->awaiting($chatId)) {
            $this->notes->input($chatId, $user, $text);
            $this->textEditor->handleTypedReply($user, $chatId, $text);

            return;
        }

        if ($this->mediaHandler->hasAwaitingDraft($chatId)) {
            $this->notes->input($chatId, $user, $text);
            $this->mediaHandler->completeDraftAmount($user, $chatId, $text);

            return;
        }

        if (Cache::has("telegram_pending_media:{$chatId}") || Cache::has("telegram_pending_media_await_text:{$chatId}")) {
            $this->notes->input($chatId, $user, $text);
            $this->mediaHandler->completePendingMedia($user, $chatId, $text);

            return;
        }

        if ($this->editor->awaitingNote($chatId)) {
            $this->notes->input($chatId, $user, $text);
            $this->editor->handleNoteReply($user, $chatId, $text);

            return;
        }

        if ($this->budgetLimits->awaiting($chatId)) {
            $this->notes->input($chatId, $user, $text);
            $this->budgetLimits->handleTypedReply($user, $chatId, $text);

            return;
        }

        if (Cache::has("telegram_edit_amount:{$chatId}")) {
            $this->notes->input($chatId, $user, $text);
            $this->editAmountHandler->handleEditAmountReply($user, $chatId, $text);

            return;
        }

        if ($this->naturalLanguageHandler->tryHandle($user, $chatId, $text, $telegramUserId, $replyTo, $quoted)) {
            return;
        }

        // Only when AI isn't configured on this server.
        $this->client->sendMessage($chatId, "AI isn't available here. Tap ➕ Add (or send /add) to log a transaction");
    }

    /**
     * @param array<string, mixed> $message
     * @return null|array{file_id: string, name: string, mime: string, file_size: int}
     */
    private function extractVoiceOrAudioFile(array $message): ?array
    {
        if (isset($message['voice']) && is_array($message['voice'])) {
            $voice = $message['voice'];

            return [
                'file_id' => (string) ($voice['file_id'] ?? ''),
                'name' => 'voice.ogg',
                'mime' => (string) ($voice['mime_type'] ?? 'audio/ogg'),
                'file_size' => (int) ($voice['file_size'] ?? 0),
            ];
        }

        if (isset($message['audio']) && is_array($message['audio'])) {
            $audio = $message['audio'];
            $mime = (string) ($audio['mime_type'] ?? 'audio/mpeg');
            $name = (string) ($audio['file_name'] ?? 'audio.mp3');

            return [
                'file_id' => (string) ($audio['file_id'] ?? ''),
                'name' => $name !== '' ? $name : 'audio.mp3',
                'mime' => $mime !== '' ? $mime : 'audio/mpeg',
                'file_size' => (int) ($audio['file_size'] ?? 0),
            ];
        }

        return null;
    }

    /**
     * Download without receipt JPEG/PDF MIME rules.
     *
     * @param array{file_id: string, name: string, mime: string, file_size: int} $file
     * @return null|array{0: string, 1: array{name: string, mime: string}}
     */
    private function downloadVoiceFile(int|string $chatId, array $file): ?array
    {
        if ($file['file_id'] === '') {
            $this->client->sendMessage($chatId, "Couldn't download that voice message from Telegram");

            return null;
        }

        try {
            $meta = $this->client->getFile($file['file_id']);
            $filePath = $meta['result']['file_path'] ?? null;
            $fileSize = (int) ($meta['result']['file_size'] ?? $file['file_size'] ?? 0);

            if (!$filePath) {
                $this->client->sendMessage($chatId, "Couldn't download that voice message from Telegram");

                return null;
            }

            if ($fileSize > self::MAX_VOICE_BYTES) {
                $this->client->sendMessage($chatId, 'That voice message is too large (max 20 MB)');

                return null;
            }

            $contents = $this->client->downloadFile($filePath);
        } catch (Throwable) {
            $this->client->sendMessage($chatId, "Couldn't download that voice message from Telegram");

            return null;
        }

        return [$contents, ['name' => $file['name'], 'mime' => $file['mime']]];
    }
}
