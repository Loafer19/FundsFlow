<?php

namespace App\Actions\Agent;

use App\Models\AgentMessage;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Saved assistant chat in the database (agent_messages): the web drawer transcript (full items) and
 * Telegram turns (text). Keeps the newest KEEP messages per user. Every method is a no-op when the
 * table is missing (code deployed before its migration) and never breaks a chat turn on failure.
 */
class AgentMessageStore
{
    public const KEEP = 500;

    public const PAGE = 40;

    private ?bool $ready = null;

    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('agent_messages');
    }

    /**
     * @param array<string, mixed> $item chat item (web) or ['role','kind','text','at'] (telegram)
     * @param null|array<string, mixed> $pending
     */
    public function add(User $user, string $channel, array $item, ?string $turnId = null, ?array $pending = null): ?AgentMessage
    {
        if (!$this->ready()) {
            return null;
        }

        try {
            $row = AgentMessage::query()->create([
                'user_id' => $user->id,
                'channel' => $channel === AgentHistory::TELEGRAM ? AgentHistory::TELEGRAM : AgentHistory::WEB,
                'role' => ($item['role'] ?? null) === 'user' ? 'user' : 'assistant',
                'kind' => mb_substr((string) ($item['kind'] ?? 'text'), 0, 24),
                'item_id' => is_string($item['id'] ?? null) ? mb_substr($item['id'], 0, 64) : null,
                'turn_id' => $turnId !== null ? mb_substr($turnId, 0, 64) : null,
                'ref' => is_string($item['pending_id'] ?? null) ? mb_substr($item['pending_id'], 0, 64) : null,
                'item' => $item,
                'pending' => $pending,
            ]);
            $this->prune($user);

            return $row;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Remember the pending proposal behind a web Confirm card (so it can be confirmed after the cache expired). */
    public function setPending(User $user, string $ref, ?array $pending): void
    {
        if (!$this->ready()) {
            return;
        }

        AgentMessage::query()->where('user_id', $user->id)->where('ref', $ref)->where('kind', 'confirm')
            ->update(['pending' => $pending === null ? null : json_encode($pending)]);
    }

    /** @return null|array<string, mixed> */
    public function pending(User $user, string $ref): ?array
    {
        if (!$this->ready()) {
            return null;
        }

        $row = AgentMessage::query()->where('user_id', $user->id)->where('ref', $ref)->where('kind', 'confirm')->latest('id')->first();
        $item = $row?->item ?? [];

        return is_array($row?->pending) && (($item['status'] ?? null) === 'pending') ? $row->pending : null;
    }

    /**
     * Merge a patch into saved web items that match.
     *
     * @param callable(array<string, mixed>): bool $match
     * @param array<string, mixed> $patch
     */
    public function patch(User $user, callable $match, array $patch): void
    {
        if (!$this->ready()) {
            return;
        }

        foreach (AgentMessage::query()->where('user_id', $user->id)->where('channel', AgentHistory::WEB)->latest('id')->limit(self::KEEP)->get() as $row) {
            $item = is_array($row->item) ? $row->item : [];

            if ($match($item)) {
                $row->item = array_replace($item, $patch);

                if (($row->item['status'] ?? null) !== 'pending') {
                    $row->pending = null;
                }
                $row->save();
            }
        }
    }

    public function dropTurn(User $user, string $channel, string $turnId): void
    {
        if (!$this->ready()) {
            return;
        }

        AgentMessage::query()->where('user_id', $user->id)->where('channel', $channel)->where('turn_id', $turnId)->delete();
    }

    public function clear(User $user): void
    {
        if ($this->ready()) {
            AgentMessage::query()->where('user_id', $user->id)->delete();
        }
    }

    /**
     * One page of the saved chat, oldest first. $before = return messages older than this row id.
     * Telegram rows become text items with via = telegram.
     *
     * @return array{items: list<array<string, mixed>>, has_more: bool, next_before: null|int}
     */
    public function page(User $user, ?int $before = null, int $limit = self::PAGE): array
    {
        if (!$this->ready()) {
            return ['items' => [], 'has_more' => false, 'next_before' => null];
        }

        $limit = max(1, min(100, $limit));
        $query = AgentMessage::query()->where('user_id', $user->id);

        if ($before !== null && $before > 0) {
            $query->where('id', '<', $before);
        }
        $rows = $query->latest('id')->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit)->reverse()->values();

        return [
            'items' => $rows->map(fn (AgentMessage $row): array => $this->toItem($row))->all(),
            'has_more' => $hasMore,
            'next_before' => $rows->isNotEmpty() ? (int) $rows->first()->id : null,
        ];
    }

    /** @return array<string, mixed> */
    public function toItem(AgentMessage $row): array
    {
        $item = is_array($row->item) ? $row->item : [];

        if ($row->channel === AgentHistory::TELEGRAM) {
            $item = [
                'id' => 'tg-' . $row->id,
                'role' => $row->role,
                'kind' => ($item['kind'] ?? 'text') === 'proposal' ? 'notice' : 'text',
                'text' => (string) ($item['text'] ?? ''),
                'at' => $item['at'] ?? $row->created_at?->toIso8601String(),
                ...(($item['kind'] ?? null) === 'proposal' ? ['proposal_status' => $item['status'] ?? null] : []),
            ];
        }

        $item['db_id'] = (int) $row->id;
        $item['via'] = $row->channel;

        return $item;
    }

    /**
     * The saved web transcript (web items only), oldest first, for restoring the session cache.
     *
     * @return list<array<string, mixed>>
     */
    public function webTranscript(User $user, int $limit): array
    {
        if (!$this->ready()) {
            return [];
        }

        return AgentMessage::query()->where('user_id', $user->id)->where('channel', AgentHistory::WEB)
            ->latest('id')->limit(max(1, $limit))->get()->reverse()->values()
            ->map(fn (AgentMessage $row): array => is_array($row->item) ? $row->item : [])->all();
    }

    private function prune(User $user): void
    {
        $cutoff = AgentMessage::query()->where('user_id', $user->id)->latest('id')->skip(self::KEEP)->value('id');

        if ($cutoff !== null) {
            AgentMessage::query()->where('user_id', $user->id)->where('id', '<=', $cutoff)->delete();
        }
    }
}
