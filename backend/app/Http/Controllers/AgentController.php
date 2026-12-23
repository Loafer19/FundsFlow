<?php

namespace App\Http\Controllers;

use App\Actions\Agent\AgentHistory;
use App\Actions\Agent\AgentMessageStore;
use App\Actions\Agent\Documents\DocumentFile;
use App\Actions\Agent\Web\ConfirmWebAgentPendingAction;
use App\Actions\Agent\Web\RunWebAgentAction;
use App\Actions\Agent\Web\WebAgentChannel;
use App\Actions\Agent\Web\WebAgentSession;
use App\Actions\Agent\Web\WebAgentUploads;
use App\Actions\Telegram\TranscribeTelegramAudioAction;
use App\Models\User;
use App\Support\TransactionAttachmentRules;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Web chat drawer for the FundsFlow agent (same tools/quota as the Telegram bot).
 */
class AgentController extends Controller
{
    private const RUN_LOCK_SECONDS = 180;

    /** Short lock around transcript surgery (rewind) and Confirm, so neither overwrites the other. */
    private const EDIT_LOCK_SECONDS = 10;

    public function __construct(
        private readonly RunWebAgentAction $run,
        private readonly ConfirmWebAgentPendingAction $confirm,
        private readonly WebAgentUploads $uploads,
    ) {}

    /**
     * POST /api/agent/chat — Server-Sent Events stream of one assistant turn.
     *
     * JSON, or multipart/form-data when receipt photos are attached: `images[]` (up to
     * WebAgentUploads::MAX_FILES, JPEG/PNG/WebP sniffed from the bytes, 8 MB each), the
     * message is then optional (it works like a Telegram photo caption) and `context`
     * may be a JSON string.
     *
     * `rewind` = replace_last (edit: `message` replaces the last user message) or regenerate (re-run
     * the last user message; `message` is ignored) drops the last turn first, see
     * WebAgentSession::rewindLastTurn. `turn_id` is the id of that user message; a stale one gets 409.
     * Photos can't be combined with a rewind.
     *
     * Or documents: `document` (one) and/or `documents[]` (up to DocumentFile::maxFiles() in all; PDF,
     * DOCX, CSV, XLSX, ODS, JSON, OFX/QFX, QIF, HTML; kind sniffed from the bytes + extension, see
     * DocumentFile; DocumentFile::maxTotalBytes() together): one receipt, or ONE bulk import of all
     * files behind one Confirm card. Not with a rewind.
     *
     * Photos and documents may come together (limits counted separately): they are read as one,
     * see RunWebReceiptAction::startMixed.
     */
    public function chat(Request $request): StreamedResponse|JsonResponse
    {
        if (is_string($request->input('context'))) {
            $decoded = json_decode((string) $request->input('context'), true);
            $request->merge(['context' => is_array($decoded) ? $decoded : null]);
        }

        $data = $request->validate([
            'message' => ['nullable', 'string', 'max:' . max(1, (int) config('agent.web_message_max_chars'))],
            'images' => ['nullable', 'array', 'max:' . WebAgentUploads::MAX_FILES],
            'images.*' => [
                'bail',
                'file',
                'max:' . intdiv(WebAgentUploads::MAX_BYTES, 1024),
                'mimetypes:' . implode(',', array_keys(WebAgentUploads::MIMES)),
            ],
            'document' => ['nullable', 'file', 'max:' . intdiv(max(DocumentFile::maxBytes(DocumentFile::PDF), DocumentFile::maxBytes(DocumentFile::CSV)), 1024)],
            'documents' => ['nullable', 'array', 'max:' . DocumentFile::maxFiles()],
            'documents.*' => ['bail', 'file', 'max:' . intdiv(max(DocumentFile::maxBytes(DocumentFile::PDF), DocumentFile::maxBytes(DocumentFile::CSV)), 1024)],
            'conversation_id' => ['nullable', 'string', 'max:64'],
            'rewind' => ['nullable', 'string', 'in:' . WebAgentSession::REWIND_REPLACE . ',' . WebAgentSession::REWIND_REGENERATE],
            'turn_id' => ['required_with:rewind', 'nullable', 'string', 'max:64'],
            'context' => ['nullable', 'array'],
            'context.tab' => ['nullable', 'string', 'in:' . implode(',', WebAgentChannel::CONTEXT_TABS)],
            'context.period_type' => ['nullable', 'string', 'in:week,month,year'],
            'context.from' => ['nullable', 'date_format:Y-m-d'],
            'context.to' => ['nullable', 'date_format:Y-m-d'],
            'context.tag_ids' => ['nullable', 'array', 'max:50'],
            'context.tag_ids.*' => ['integer', 'min:1'],
            'context.untagged' => ['nullable', 'boolean'],
        ], [
            'images.max' => 'Send up to ' . WebAgentUploads::MAX_FILES . ' photos at a time.',
            'images.*.file' => 'That photo could not be uploaded. Try again.',
            'images.*.uploaded' => 'Each photo must be ' . intdiv(WebAgentUploads::MAX_BYTES, 1024 * 1024) . ' MB or smaller.',
            'images.*.max' => 'Each photo must be ' . intdiv(WebAgentUploads::MAX_BYTES, 1024 * 1024) . ' MB or smaller.',
            'images.*.mimetypes' => 'Only JPEG, PNG, WebP and HEIC photos are supported.',
            'document.file' => 'That file could not be uploaded. Try again.',
            'document.uploaded' => 'That file is too large.',
            'document.max' => 'That file is too large: PDF up to ' . DocumentFile::formatBytes(DocumentFile::maxBytes(DocumentFile::PDF))
                . ', other documents up to ' . DocumentFile::formatBytes(DocumentFile::maxBytes(DocumentFile::CSV)) . '.',
            'documents.max' => 'Send up to ' . DocumentFile::maxFiles() . ' files at a time.',
            'documents.*.file' => 'A file could not be uploaded. Try again.',
            'documents.*.uploaded' => 'A file is too large.',
            'documents.*.max' => 'A file is too large: PDF up to ' . DocumentFile::formatBytes(DocumentFile::maxBytes(DocumentFile::PDF))
                . ', other documents up to ' . DocumentFile::formatBytes(DocumentFile::maxBytes(DocumentFile::CSV)) . '.',
        ]);

        $user = $request->user();
        $context = $this->screenContext(is_array($data['context'] ?? null) ? $data['context'] : []);
        $message = trim((string) ($data['message'] ?? ''));
        $images = $request->file('images', []);
        $images = is_array($images) ? array_values($images) : [];
        $documents = $request->file('documents', []);
        $documents = array_values(array_filter(
            array_merge([$request->file('document')], is_array($documents) ? $documents : []),
            static fn ($file) => $file instanceof UploadedFile,
        ));

        if (count($documents) > DocumentFile::maxFiles()) {
            return response()->json(['message' => 'Send up to ' . DocumentFile::maxFiles() . ' files at a time.'], 422);
        }
        $totalBytes = array_sum(array_map(static fn ($file) => (int) $file->getSize(), $documents));

        if ($totalBytes > DocumentFile::maxTotalBytes()) {
            return response()->json(['message' => 'These files are ' . DocumentFile::formatBytes($totalBytes) . ' together; up to '
                . DocumentFile::formatBytes(DocumentFile::maxTotalBytes()) . ' per message.'], 422);
        }
        $document = $documents[0] ?? null;
        $rewind = isset($data['rewind']) ? (string) $data['rewind'] : null;

        if ($rewind !== null && ($images !== [] || $document !== null)) {
            return response()->json(['message' => "Files can't be attached when editing or regenerating a message."], 422);
        }

        if ($message === '' && $images === [] && $document === null && $rewind !== WebAgentSession::REWIND_REGENERATE) {
            return response()->json(['message' => 'The message field is required.'], 422);
        }

        // Private temp copies; the receipt flow attaches them on Confirm and deletes them.
        $files = [];

        try {
            foreach ($images as $image) {
                $files[] = $this->uploads->store($user, $image);
            }

            foreach ($documents as $upload) {
                try {
                    $files[] = $this->uploads->storeDocument($user, $upload);
                } catch (ValidationException $e) {
                    if (count($documents) === 1) {
                        throw $e;
                    }
                    $name = TransactionAttachmentRules::sanitizeOriginalName((string) ($upload->getClientOriginalName() ?: 'file'));

                    throw ValidationException::withMessages(['documents' => $name . ': ' . collect($e->errors())->flatten()->first()]);
                }
            }
        } catch (Throwable $e) {
            $this->uploads->delete($user, $files);

            throw $e;
        }

        // One running turn per user (double submit / several tabs).
        $lock = Cache::lock('web_agent_run:' . $user->id, self::RUN_LOCK_SECONDS);

        if (!$lock->get()) {
            $this->uploads->delete($user, $files);

            return response()->json(['message' => 'The assistant is still answering your previous message.'], 409);
        }

        $conversationId = isset($data['conversation_id']) ? (string) $data['conversation_id'] : null;
        $rewoundAsk = null;

        if ($rewind !== null) {
            $rewound = $this->rewind($user, $rewind, (string) $data['turn_id'], $conversationId);

            if (!$rewound['ok']) {
                $lock->release();

                return response()->json(['message' => $rewound['message'], 'reason' => $rewound['reason']], 409);
            }

            if ($rewind === WebAgentSession::REWIND_REGENERATE) {
                $message = $rewound['text'];
            }
            $rewoundAsk = $rewound['ask_context'];
        }

        return response()->stream(function () use ($user, $message, $conversationId, $context, $lock, $files, $rewoundAsk): void {
            ignore_user_abort(true);
            @set_time_limit(self::RUN_LOCK_SECONDS);

            $emit = static function (string $event, array $payload): void {
                $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                echo 'event: ' . $event . "\n";
                echo 'data: ' . (is_string($json) ? $json : '{}') . "\n\n";

                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            };

            try {
                // Padding comment pushes the headers + first bytes through any proxy buffer.
                echo ':' . str_repeat(' ', 2048) . "\n\n";

                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();

                $this->run->execute($user, $message, $conversationId, $emit(...), $context, $files, $rewoundAsk);
            } catch (Throwable $e) {
                Log::error('AgentController: chat stream failed', ['message' => $e->getMessage()]);
                $emit('error', ['code' => 'server_error', 'message' => 'Something went wrong. Please try again.']);
                $emit('done', ['status' => 'error']);
            } finally {
                $lock->release();
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-store, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * POST /api/agent/confirm — apply or cancel the staged change of a Confirm card.
     */
    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pending_id' => ['required', 'string', 'max:64'],
            'action' => ['required', 'string', 'in:confirm,cancel'],
        ]);

        $user = $request->user();

        try {
            $result = Cache::lock('web_agent_edit:' . $user->id, self::EDIT_LOCK_SECONDS)
                ->block(5, fn (): array => $this->confirm->execute($user, (string) $data['pending_id'], (string) $data['action']));
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'The assistant is busy. Try again in a moment.'], 423);
        }

        return response()->json($result, $result['status'] === 'outdated' ? 409 : 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * GET /api/agent/history — current conversation transcript + quota.
     */
    public function history(Request $request): JsonResponse
    {
        $user = $request->user();
        $session = new WebAgentSession($user);
        $conversationId = $session->conversationId();
        $state = $session->state();
        $before = $request->query('before');
        $page = app(AgentMessageStore::class)->page($user, is_numeric($before) ? (int) $before : null);

        // Saved chat (web + Telegram) when there is one; otherwise the session transcript.
        if (is_numeric($before)) {
            return response()->json([
                'conversation_id' => $conversationId,
                'items' => $page['items'],
                'has_more' => $page['has_more'],
                'next_before' => $page['next_before'],
            ], 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return response()->json([
            'conversation_id' => $conversationId,
            'items' => $page['items'] !== [] ? $page['items'] : $state['transcript'],
            'has_more' => $page['has_more'],
            'next_before' => $page['next_before'],
            'expires_at' => $state['expires_at'],
            'quota' => $this->run->quotaPayload($user),
        ], 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * DELETE /api/agent/conversation — forget the conversation (pending previews included) and the
     * assistant memory shared with Telegram. Telegram's own pending previews stay.
     */
    public function reset(Request $request): JsonResponse
    {
        $user = $request->user();
        $session = new WebAgentSession($user);
        $session->clear();
        // "New chat" also clears the memory shared with the Telegram assistant.
        app(AgentHistory::class)->clear($user);
        $this->uploads->deleteAll($user);

        return response()->json([
            'ok' => true,
            'conversation_id' => $session->conversationId(),
            'quota' => $this->run->quotaPayload($user),
        ]);
    }

    /**
     * POST /api/agent/transcribe — speech-to-text for the web chat mic (multipart `audio`, up to 2 minutes).
     * Same xAI STT as Telegram voice notes; counts toward the shared daily AI quota.
     */
    public function transcribe(Request $request, TranscribeTelegramAudioAction $stt): JsonResponse
    {
        $request->validate([
            'audio' => ['required', 'file', 'max:20480'],
        ], [
            'audio.required' => 'No recording was received.',
            'audio.max' => 'The recording is too long.',
        ]);

        $user = $request->user();

        if (!$stt->isConfigured()) {
            return response()->json(['message' => 'Voice input is not available right now.'], 503);
        }

        if (!$stt->hasQuota($user)) {
            return response()->json(['message' => 'Your daily AI limit is used up. Try again tomorrow.'], 429);
        }

        $file = $request->file('audio');
        $mime = (string) ($file->getMimeType() ?: 'audio/webm');

        if (!str_starts_with($mime, 'audio/') && !in_array($mime, ['video/webm', 'application/ogg', 'application/octet-stream'], true)) {
            return response()->json(['message' => 'That file is not an audio recording.'], 422);
        }

        $text = $stt->execute($user, (string) file_get_contents($file->getRealPath()), (string) ($file->getClientOriginalName() ?: 'voice.webm'), $mime);

        if ($text === null) {
            return response()->json(['message' => 'Could not transcribe the recording. Try again.'], 502);
        }

        $text = trim($text);

        if ($text !== '') {
            $stt->consumeQuota($user);
        }

        return response()->json(['text' => $text], 200, [], JSON_UNESCAPED_UNICODE);
    }

    /**
     * Drop the last turn for an edit / regenerate (under the edit lock, so a Confirm can't land in between).
     *
     * @return array{ok: false, reason: string, message: string}|array{ok: true, text: string, ask_context: null|array{prior_question: string}}
     */
    private function rewind(User $user, string $mode, string $turnId, ?string $conversationId): array
    {
        $session = new WebAgentSession($user);

        if ($conversationId === null || $conversationId !== $session->conversationId()) {
            return ['ok' => false, 'reason' => 'outdated', 'message' => 'This chat has changed. Send it as a new message instead.'];
        }

        try {
            $result = Cache::lock('web_agent_edit:' . $user->id, self::EDIT_LOCK_SECONDS)
                ->block(5, static fn (): array => $session->rewindLastTurn($turnId, $mode));
        } catch (LockTimeoutException) {
            return ['ok' => false, 'reason' => 'busy', 'message' => 'The assistant is busy. Try again in a moment.'];
        }

        if ($result['ok'] && is_array($result['dropped_pending'])) {
            $this->uploads->delete($user, WebAgentUploads::refsIn($result['dropped_pending']));
        }

        return $result;
    }

    /**
     * Keep only the known, validated screen-context keys (tag ownership is checked when used).
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function screenContext(array $raw): array
    {
        $ctx = [];

        if (isset($raw['tab'])) {
            $ctx['tab'] = (string) $raw['tab'];
        }

        if (isset($raw['period_type'])) {
            $ctx['period_type'] = (string) $raw['period_type'];
        }

        if (isset($raw['from'], $raw['to']) && (string) $raw['from'] <= (string) $raw['to']) {
            $ctx['from'] = (string) $raw['from'];
            $ctx['to'] = (string) $raw['to'];
        }

        if (is_array($raw['tag_ids'] ?? null) && $raw['tag_ids'] !== []) {
            $ctx['tag_ids'] = array_values(array_unique(array_map('intval', $raw['tag_ids'])));
        }

        if (filter_var($raw['untagged'] ?? false, FILTER_VALIDATE_BOOL)) {
            $ctx['untagged'] = true;
        }

        return $ctx;
    }
}
