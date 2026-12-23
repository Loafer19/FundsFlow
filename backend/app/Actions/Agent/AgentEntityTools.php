<?php

namespace App\Actions\Agent;

use App\Actions\Metrics\MetricTrackers;
use App\Actions\Tags\CreateTagAction;
use App\Actions\Tags\DeleteTagAction;
use App\Actions\Tags\RestoreTagAction;
use App\Actions\Tags\UpdateTagAction;
use App\Models\MetricTracker;
use App\Models\Tag;
use App\Models\TransactionType;
use App\Models\User;
use App\Support\UserFormatter;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Tags & accounts (create one with details, edit, archive, restore) and metric trackers
 * (weight, odometer, utilities…) for every agent transport, wired in through AgentPlanningTools.
 * Writes are prepare() (validated payload + Confirm/Cancel preview) and apply() (after Confirm),
 * through the same actions as the web API.
 */
class AgentEntityTools
{
    public const READ_TOOLS = ['list_metric_trackers'];

    public const STAGING_TOOLS = [
        'create_tag',
        'update_tag',
        'delete_tag',
        'restore_tag',
        'create_metric_tracker',
        'update_metric_tracker',
        'delete_metric_tracker',
        'add_metric_reading',
        'delete_metric_reading',
    ];

    public const PROMPT_RULE = '- Tags & accounts: tags have a role: category (what money is for) or account (a card, cash, a jar: has a balance, sends/receives transfers). create_tag creates one tag with details (role, initial_balance for accounts, parent, default transaction type); create_tags still creates several plain category tags. update_tag edits title, emoji, role, initial_balance, parent or default type. delete_tag archives a tag (children too; old transactions keep it), restore_tag brings one archived tag back. list_tags include_archived=true shows archived tags.
- Metric trackers (weight, odometer, electricity meter…): list_metric_trackers shows them with ids and latest readings. mode meter = the reading is a counter, usage is the difference between readings; snapshot = each reading is the value itself. A linked category tag adds the cost of that tag per unit. Trackers get a card on Analytics. create/update/delete a tracker and add/delete readings with the metric tools (each stages Confirm). To log a reading together with a purchase use metric_readings on create_transaction.';

    public function __construct(
        private readonly CreateTagAction $createTag,
        private readonly UpdateTagAction $updateTag,
        private readonly DeleteTagAction $deleteTag,
        private readonly RestoreTagAction $restoreTag,
        private readonly MetricTrackers $trackers,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        $fn = AgentToolExecutor::fn(...);
        $id = ['type' => 'integer'];
        $tagFields = [
            'title' => ['type' => 'string'],
            'emoji' => ['type' => 'string', 'description' => 'One emoji (default 🏷)'],
            'role' => ['type' => 'string', 'enum' => ['category', 'account'], 'description' => 'category (default) or account (card, cash, jar)'],
            'initial_balance' => ['type' => ['number', 'null'], 'description' => 'Accounts only: money on it before its first transaction (may be negative); null clears'],
            'parent_id' => ['type' => ['integer', 'null'], 'description' => 'Parent tag id; null makes it top-level'],
            'default_transaction_type_id' => ['type' => ['integer', 'null'], 'description' => 'Transaction type preselected when a new transaction gets this tag first; null clears'],
        ];

        return [
            $fn('list_metric_trackers', 'List metric trackers (id, title, unit, mode meter|snapshot, linked tag, latest value and change, readings newest first with reading ids).', ['type' => 'object', 'properties' => (object) []]),
            $fn('create_tag', 'Propose creating one tag or account with details. Stages Confirm/Cancel. For several plain category tags use create_tags.', [
                'type' => 'object',
                'properties' => $tagFields,
                'required' => ['title'],
            ]),
            $fn('update_tag', 'Propose editing a tag or account by id. Stages Confirm/Cancel. Only the fields you pass change.', [
                'type' => 'object',
                'properties' => ['id' => $id, ...$tagFields],
                'required' => ['id'],
            ]),
            $fn('delete_tag', 'Propose archiving a tag by id (soft delete; child tags are archived with it; transactions keep it; restore_tag brings it back). Stages Confirm/Cancel.', [
                'type' => 'object',
                'properties' => ['id' => $id],
                'required' => ['id'],
            ]),
            $fn('restore_tag', 'Propose restoring one archived tag by id (children stay archived). Stages Confirm/Cancel.', [
                'type' => 'object',
                'properties' => ['id' => $id],
                'required' => ['id'],
            ]),
            $fn('create_metric_tracker', 'Propose a new metric tracker (also adds its card to Analytics). Stages Confirm/Cancel.', [
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string', 'description' => 'e.g. Weight, Odometer'],
                    'unit' => ['type' => 'string', 'description' => 'e.g. kg, km, kWh'],
                    'mode' => ['type' => 'string', 'enum' => MetricTracker::MODES, 'description' => 'snapshot (default: each reading is the value) or meter (counter; usage = difference)'],
                    'tag_id' => ['type' => ['integer', 'null'], 'description' => 'Category tag whose spending gives the cost per unit'],
                    'size' => ['type' => 'string', 'enum' => ['S', 'M', 'L']],
                ],
                'required' => ['title', 'unit'],
            ]),
            $fn('update_metric_tracker', 'Propose editing a metric tracker. Stages Confirm/Cancel. Only the fields you pass change.', [
                'type' => 'object',
                'properties' => [
                    'id' => $id,
                    'title' => ['type' => 'string'],
                    'unit' => ['type' => 'string'],
                    'mode' => ['type' => 'string', 'enum' => MetricTracker::MODES],
                    'tag_id' => ['type' => ['integer', 'null']],
                ],
                'required' => ['id'],
            ]),
            $fn('delete_metric_tracker', 'Propose deleting a metric tracker with all its readings and its card. Stages Confirm/Cancel.', [
                'type' => 'object',
                'properties' => ['id' => $id],
                'required' => ['id'],
            ]),
            $fn('add_metric_reading', 'Propose logging a reading on a metric tracker. Stages Confirm/Cancel.', [
                'type' => 'object',
                'properties' => [
                    'tracker_id' => $id,
                    'value' => ['type' => 'number'],
                    'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD (default today)'],
                    'note' => ['type' => 'string'],
                ],
                'required' => ['tracker_id', 'value'],
            ]),
            $fn('delete_metric_reading', 'Propose deleting one reading (reading_id from list_metric_trackers) of a tracker. Stages Confirm/Cancel.', [
                'type' => 'object',
                'properties' => ['tracker_id' => $id, 'reading_id' => $id],
                'required' => ['tracker_id', 'reading_id'],
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function read(User $user, string $name, array $args): array
    {
        if ($name !== 'list_metric_trackers') {
            throw new InvalidArgumentException("Unknown read tool: {$name}");
        }

        $trackers = array_map(static function (array $t): array {
            $t['readings'] = array_slice($t['readings'] ?? [], 0, 10);

            return $t;
        }, $this->trackers->list($user));

        return ['count' => count($trackers), 'trackers' => $trackers];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    public function prepare(User $user, string $name, array $args): array
    {
        return match ($name) {
            'create_tag' => $this->prepareCreateTag($user, $args),
            'update_tag' => $this->prepareUpdateTag($user, $args),
            'delete_tag' => $this->prepareTagState($user, $args, false),
            'restore_tag' => $this->prepareTagState($user, $args, true),
            'create_metric_tracker' => $this->prepareCreateTracker($user, $args),
            'update_metric_tracker' => $this->prepareUpdateTracker($user, $args),
            'delete_metric_tracker' => $this->prepareDeleteTracker($user, $args),
            'add_metric_reading' => $this->prepareAddReading($user, $args),
            'delete_metric_reading' => $this->prepareDeleteReading($user, $args),
            default => throw new InvalidArgumentException("Unknown staging tool: {$name}"),
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok: bool, message: string, summary: string}
     */
    public function apply(User $user, string $action, array $payload): array
    {
        try {
            return match ($action) {
                'create_tag' => $this->applyCreateTag($user, $payload),
                'update_tag' => $this->applyUpdateTag($user, $payload),
                'delete_tag', 'restore_tag' => $this->applyTagState($user, $action, $payload),
                'create_metric_tracker', 'update_metric_tracker', 'delete_metric_tracker', 'add_metric_reading', 'delete_metric_reading' => $this->applyMetric($user, $action, $payload),
                default => ['ok' => false, 'message' => 'Nothing to confirm.', 'summary' => 'Nothing to confirm.'],
            };
        } catch (ValidationException $e) {
            $msg = (string) collect($e->errors())->flatten()->first();

            return ['ok' => false, 'message' => 'Not saved: ' . $msg, 'summary' => 'Change failed: ' . $msg];
        }
    }

    // ---------------------------------------------------------------- Tags

    private function tagLabel(Tag $tag): string
    {
        return trim($tag->emoji . ' ' . $tag->title);
    }

    private function findTag(User $user, mixed $id, bool $archived): ?Tag
    {
        if (!is_numeric($id)) {
            return null;
        }

        $q = $archived ? Tag::withTrashed()->where('user_id', $user->id) : $user->tags();

        return $q->find((int) $id);
    }

    /**
     * Validate the shared tag fields. $creating: title required.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function tagFields(User $user, array $args, ?Tag $tag): array
    {
        $out = [];

        if (array_key_exists('title', $args) && $args['title'] !== null) {
            $title = is_string($args['title']) ? mb_substr(trim($args['title']), 0, 255) : '';

            if ($title === '') {
                throw new InvalidArgumentException('title must not be empty');
            }
            $out['title'] = $title;
        } elseif ($tag === null) {
            throw new InvalidArgumentException('title is required');
        }

        if (array_key_exists('emoji', $args) && is_string($args['emoji']) && trim($args['emoji']) !== '') {
            $out['emoji'] = mb_substr(trim($args['emoji']), 0, 255);
        } elseif ($tag === null) {
            $out['emoji'] = AgentToolExecutor::DEFAULT_TAG_EMOJI;
        }

        if (array_key_exists('role', $args) && $args['role'] !== null) {
            if (!in_array($args['role'], Tag::ROLES, true)) {
                throw new InvalidArgumentException('role must be category or account');
            }
            $out['role'] = $args['role'];
        }

        if (array_key_exists('initial_balance', $args)) {
            if ($args['initial_balance'] !== null && !is_numeric($args['initial_balance'])) {
                throw new InvalidArgumentException('initial_balance must be a number');
            }
            $out['initial_balance'] = $args['initial_balance'] === null ? null : round((float) $args['initial_balance'], 2);
        }

        if (array_key_exists('parent_id', $args)) {
            if ($args['parent_id'] === null) {
                $out['parent_id'] = null;
            } else {
                $parent = is_numeric($args['parent_id']) ? $user->tags()->find((int) $args['parent_id']) : null;

                if (!$parent) {
                    throw new InvalidArgumentException('parent_id: unknown tag');
                }

                if ($tag && ((int) $parent->id === (int) $tag->id || $this->isDescendant($tag, $parent))) {
                    throw new InvalidArgumentException('A tag cannot be nested under itself or its descendants.');
                }
                $out['parent_id'] = (int) $parent->id;
            }
        }

        if (array_key_exists('default_transaction_type_id', $args)) {
            if ($args['default_transaction_type_id'] === null) {
                $out['default_transaction_type_id'] = null;
            } else {
                $type = is_numeric($args['default_transaction_type_id']) ? $user->transactionTypes()->find((int) $args['default_transaction_type_id']) : null;

                if (!$type) {
                    throw new InvalidArgumentException('default_transaction_type_id: unknown transaction type');
                }
                $out['default_transaction_type_id'] = (int) $type->id;
            }
        }

        return $out;
    }

    private function isDescendant(Tag $ancestor, Tag $candidate): bool
    {
        $current = $candidate;
        $guard = 0;

        while ($current && $current->parent_id !== null && $guard++ < 50) {
            if ((int) $current->parent_id === (int) $ancestor->id) {
                return true;
            }
            $current = Tag::withTrashed()->find((int) $current->parent_id);
        }

        return false;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function tagFieldsText(User $user, array $fields): string
    {
        $parts = [];
        $role = $fields['role'] ?? Tag::ROLE_CATEGORY;
        $parts[] = $role === Tag::ROLE_ACCOUNT ? 'Account' : 'Category';

        if (array_key_exists('initial_balance', $fields) && $fields['initial_balance'] !== null && $role === Tag::ROLE_ACCOUNT) {
            $parts[] = 'initial balance ' . UserFormatter::formatMoney($user, (float) $fields['initial_balance']);
        }

        if (!empty($fields['parent_id'])) {
            $parent = Tag::withTrashed()->find((int) $fields['parent_id']);
            $parts[] = 'under ' . ($parent ? $this->tagLabel($parent) : '#' . $fields['parent_id']);
        }

        if (!empty($fields['default_transaction_type_id'])) {
            $type = TransactionType::query()->find((int) $fields['default_transaction_type_id']);
            $parts[] = 'default type ' . ($type?->name ?? '#' . $fields['default_transaction_type_id']);
        }

        return implode(' · ', $parts);
    }

    private function prepareCreateTag(User $user, array $args): array
    {
        $fields = $this->tagFields($user, $args, null);
        $exists = $user->tags()->get()->contains(fn (Tag $t): bool => mb_strtolower(trim((string) $t->title)) === mb_strtolower($fields['title']));

        if ($exists) {
            throw new InvalidArgumentException('A tag named "' . $fields['title'] . '" already exists; use update_tag to change it.');
        }

        $label = trim($fields['emoji'] . ' ' . $fields['title']);

        return ['payload' => $fields, 'preview' => 'Create tag: ' . $label . "\n" . $this->tagFieldsText($user, $fields)];
    }

    private function prepareUpdateTag(User $user, array $args): array
    {
        $tag = $this->findTag($user, $args['id'] ?? null, false);

        if (!$tag) {
            throw new InvalidArgumentException('Unknown tag id; call list_tags first.');
        }

        $fields = $this->tagFields($user, $args, $tag);
        $lines = ['Update tag ' . $this->tagLabel($tag) . ':'];
        $changed = false;

        foreach (['title' => 'Title', 'emoji' => 'Emoji', 'role' => 'Role'] as $key => $name) {
            if (array_key_exists($key, $fields) && (string) $fields[$key] !== (string) $tag->{$key}) {
                $lines[] = "{$name}: " . ($tag->{$key} ?? '—') . ' → ' . $fields[$key];
                $changed = true;
            }
        }

        if (array_key_exists('initial_balance', $fields)) {
            $old = $tag->initial_balance !== null ? (float) $tag->initial_balance : null;

            if ($old !== $fields['initial_balance']) {
                $fmt = fn (?float $v): string => $v === null ? '—' : UserFormatter::formatMoney($user, $v);
                $lines[] = 'Initial balance: ' . $fmt($old) . ' → ' . $fmt($fields['initial_balance']);
                $changed = true;
            }
        }

        if (array_key_exists('parent_id', $fields) && (int) ($fields['parent_id'] ?? 0) !== (int) ($tag->parent_id ?? 0)) {
            $name = fn ($id): string => $id ? $this->tagLabel(Tag::withTrashed()->find((int) $id) ?? new Tag(['title' => '#' . $id])) : '—';
            $lines[] = 'Parent: ' . $name($tag->parent_id) . ' → ' . $name($fields['parent_id']);
            $changed = true;
        }

        if (array_key_exists('default_transaction_type_id', $fields) && (int) ($fields['default_transaction_type_id'] ?? 0) !== (int) ($tag->default_transaction_type_id ?? 0)) {
            $name = fn ($id): string => $id ? (string) (TransactionType::query()->find((int) $id)?->name ?? '#' . $id) : '—';
            $lines[] = 'Default type: ' . $name($tag->default_transaction_type_id) . ' → ' . $name($fields['default_transaction_type_id']);
            $changed = true;
        }

        if (!$changed) {
            throw new InvalidArgumentException('nothing to change: values equal the current tag');
        }

        return ['payload' => ['id' => (int) $tag->id, 'fields' => $fields], 'preview' => implode("\n", $lines)];
    }

    private function prepareTagState(User $user, array $args, bool $restore): array
    {
        $tag = $this->findTag($user, $args['id'] ?? null, $restore);

        if (!$tag || ($restore && !$tag->trashed())) {
            throw new InvalidArgumentException($restore ? 'Unknown archived tag id; call list_tags with include_archived=true.' : 'Unknown tag id; call list_tags first.');
        }

        if ($restore) {
            return ['payload' => ['id' => (int) $tag->id], 'preview' => 'Restore tag ' . $this->tagLabel($tag) . '.' . ($tag->parent_id && Tag::withTrashed()->find((int) $tag->parent_id)?->trashed() ? "\nIts parent is archived too; restore the parent as well if needed." : '')];
        }

        $children = $tag->children()->count();

        return ['payload' => ['id' => (int) $tag->id], 'preview' => 'Archive tag ' . $this->tagLabel($tag) . ($children ? " and its {$children} child tag(s)" : '') . ".\nOld transactions keep it; restore_tag brings it back."];
    }

    private function applyCreateTag(User $user, array $payload): array
    {
        $tag = $this->createTag->execute($user, array_intersect_key($payload, array_flip(['title', 'emoji', 'role', 'initial_balance', 'parent_id', 'default_transaction_type_id'])));
        $label = $this->tagLabel($tag);

        return ['ok' => true, 'message' => '✅ ' . ($tag->isAccount() ? 'Account' : 'Tag') . ' created: ' . $label, 'summary' => 'Tag created via agent confirm: ' . $label];
    }

    private function applyUpdateTag(User $user, array $payload): array
    {
        $tag = $this->findTag($user, $payload['id'] ?? null, false);

        if (!$tag) {
            return ['ok' => false, 'message' => 'That tag no longer exists.', 'summary' => 'Tag to update no longer exists.'];
        }

        $fields = is_array($payload['fields'] ?? null) ? $payload['fields'] : [];

        // PUT-style update needs title and emoji; keep the stored ones.
        $tag = $this->updateTag->execute($user, $tag, ['title' => $tag->title, 'emoji' => $tag->emoji, ...$fields]);
        $label = $this->tagLabel($tag);

        return ['ok' => true, 'message' => '✅ Tag updated: ' . $label, 'summary' => 'Tag updated via agent confirm: ' . $label];
    }

    private function applyTagState(User $user, string $action, array $payload): array
    {
        $restore = $action === 'restore_tag';
        $tag = $this->findTag($user, $payload['id'] ?? null, $restore);

        if (!$tag) {
            return ['ok' => false, 'message' => 'That tag no longer exists.', 'summary' => 'Tag no longer exists.'];
        }

        $label = $this->tagLabel($tag);

        if ($restore) {
            $this->restoreTag->execute($user, $tag);

            return ['ok' => true, 'message' => '✅ Tag restored: ' . $label, 'summary' => 'Tag restored via agent confirm: ' . $label];
        }

        $this->deleteTag->execute($user, $tag);

        return ['ok' => true, 'message' => '✅ Tag archived: ' . $label, 'summary' => 'Tag archived via agent confirm: ' . $label];
    }

    // ------------------------------------------------------------- Metrics

    private function findTracker(User $user, mixed $id): ?MetricTracker
    {
        return is_numeric($id) ? $user->metricTrackers()->find((int) $id) : null;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function trackerFields(User $user, array $args, ?MetricTracker $tracker): array
    {
        $out = [];

        foreach (['title' => 100, 'unit' => 24] as $key => $max) {
            if (array_key_exists($key, $args) && $args[$key] !== null) {
                $v = is_scalar($args[$key]) ? mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $args[$key]) ?? ''), 0, $max) : '';

                if ($v === '') {
                    throw new InvalidArgumentException("{$key} must not be empty");
                }
                $out[$key] = $v;
            } elseif ($tracker === null) {
                throw new InvalidArgumentException("{$key} is required");
            }
        }

        if (array_key_exists('mode', $args) && $args['mode'] !== null) {
            if (!in_array($args['mode'], MetricTracker::MODES, true)) {
                throw new InvalidArgumentException('mode must be meter or snapshot');
            }
            $out['mode'] = $args['mode'];
        }

        if (array_key_exists('tag_id', $args)) {
            if ($args['tag_id'] === null) {
                $out['tag_id'] = null;
            } else {
                $tag = is_numeric($args['tag_id']) ? $user->tags()->find((int) $args['tag_id']) : null;

                if (!$tag || $tag->isAccount()) {
                    throw new InvalidArgumentException('tag_id: pick one of your category tags');
                }
                $out['tag_id'] = (int) $tag->id;
            }
        }

        return $out;
    }

    private function trackerText(User $user, array $t): string
    {
        $parts = [$t['title'] . ' (' . $t['unit'] . ')', $t['mode'] === MetricTracker::MODE_METER ? 'meter' : 'snapshot'];

        if (!empty($t['tag_id'])) {
            $tag = Tag::withTrashed()->find((int) $t['tag_id']);
            $parts[] = 'cost from ' . ($tag ? $this->tagLabel($tag) : '#' . $t['tag_id']);
        }

        return implode(' · ', $parts);
    }

    private function prepareCreateTracker(User $user, array $args): array
    {
        $fields = $this->trackerFields($user, $args, null);
        $fields['mode'] ??= MetricTracker::MODE_SNAPSHOT;

        if ($user->metricTrackers()->count() >= MetricTracker::MAX_TRACKERS) {
            throw new InvalidArgumentException('At most ' . MetricTracker::MAX_TRACKERS . ' trackers; delete one first.');
        }

        $size = in_array($args['size'] ?? null, ['S', 'M', 'L'], true) ? $args['size'] : null;

        return [
            'payload' => [...$fields, 'size' => $size],
            'preview' => 'Create metric tracker: ' . $this->trackerText($user, $fields) . "\nA card for it is added to Analytics.",
        ];
    }

    private function prepareUpdateTracker(User $user, array $args): array
    {
        $tracker = $this->findTracker($user, $args['id'] ?? null);

        if (!$tracker) {
            throw new InvalidArgumentException('Unknown tracker id; call list_metric_trackers first.');
        }

        $fields = $this->trackerFields($user, $args, $tracker);
        $lines = ['Update metric tracker ' . $tracker->title . ':'];
        $changed = false;

        foreach (['title' => 'Title', 'unit' => 'Unit', 'mode' => 'Mode'] as $key => $name) {
            if (array_key_exists($key, $fields) && (string) $fields[$key] !== (string) $tracker->{$key}) {
                $lines[] = "{$name}: {$tracker->{$key}} → {$fields[$key]}";
                $changed = true;
            }
        }

        if (array_key_exists('tag_id', $fields) && (int) ($fields['tag_id'] ?? 0) !== (int) ($tracker->tag_id ?? 0)) {
            $name = fn ($id): string => $id ? $this->tagLabel(Tag::withTrashed()->find((int) $id) ?? new Tag(['title' => '#' . $id])) : '—';
            $lines[] = 'Cost tag: ' . $name($tracker->tag_id) . ' → ' . $name($fields['tag_id']);
            $changed = true;
        }

        if (!$changed) {
            throw new InvalidArgumentException('nothing to change: values equal the current tracker');
        }

        return ['payload' => ['id' => (int) $tracker->id, 'fields' => $fields], 'preview' => implode("\n", $lines)];
    }

    private function prepareDeleteTracker(User $user, array $args): array
    {
        $tracker = $this->findTracker($user, $args['id'] ?? null);

        if (!$tracker) {
            throw new InvalidArgumentException('Unknown tracker id; call list_metric_trackers first.');
        }

        $n = $tracker->readings()->count();

        return ['payload' => ['id' => (int) $tracker->id], 'preview' => 'Delete metric tracker ' . $tracker->title . " with {$n} reading(s) and its card."];
    }

    private function prepareAddReading(User $user, array $args): array
    {
        $tracker = $this->findTracker($user, $args['tracker_id'] ?? null);

        if (!$tracker) {
            throw new InvalidArgumentException('Unknown tracker_id; call list_metric_trackers first.');
        }

        if (!isset($args['value']) || !is_numeric($args['value'])) {
            throw new InvalidArgumentException('value must be a number');
        }

        $date = $user->todayDateString();

        if (isset($args['date']) && $args['date'] !== '') {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $args['date']);

            if (!$d || $d->format('Y-m-d') !== $args['date']) {
                throw new InvalidArgumentException('date must be YYYY-MM-DD');
            }
            $date = $d->format('Y-m-d');
        }

        $value = round((float) $args['value'], 4);
        $note = is_string($args['note'] ?? null) ? mb_substr(trim($args['note']), 0, 255) : null;

        return [
            'payload' => ['tracker_id' => (int) $tracker->id, 'value' => $value, 'recorded_at' => $date, 'note' => $note ?: null],
            'preview' => 'Log reading: ' . $tracker->title . ' ' . AgentToolExecutor::plainNumber($value) . ' ' . $tracker->unit . ' on ' . UserFormatter::formatDate($user, $date) . ($note ? "\nNote: {$note}" : ''),
        ];
    }

    private function prepareDeleteReading(User $user, array $args): array
    {
        $tracker = $this->findTracker($user, $args['tracker_id'] ?? null);
        $reading = $tracker && is_numeric($args['reading_id'] ?? null) ? $tracker->readings()->find((int) $args['reading_id']) : null;

        if (!$reading) {
            throw new InvalidArgumentException('Unknown reading; call list_metric_trackers first.');
        }

        $date = $reading->recorded_at instanceof \DateTimeInterface ? $reading->recorded_at->format('Y-m-d') : substr((string) $reading->recorded_at, 0, 10);

        return [
            'payload' => ['tracker_id' => (int) $tracker->id, 'reading_id' => (int) $reading->id],
            'preview' => 'Delete reading: ' . $tracker->title . ' ' . AgentToolExecutor::plainNumber((float) $reading->value) . ' ' . $tracker->unit . ' on ' . UserFormatter::formatDate($user, $date) . '.',
        ];
    }

    private function applyMetric(User $user, string $action, array $payload): array
    {
        if ($action === 'create_metric_tracker') {
            ['tracker' => $tracker] = $this->trackers->create($user, $payload, $payload['size'] ?? null);

            return ['ok' => true, 'message' => '✅ Metric tracker created: ' . $tracker->title, 'summary' => 'Metric tracker created via agent confirm: ' . $tracker->title];
        }

        $tracker = $this->findTracker($user, $payload['id'] ?? $payload['tracker_id'] ?? null);

        if (!$tracker) {
            return ['ok' => false, 'message' => 'That tracker no longer exists.', 'summary' => 'Metric tracker no longer exists.'];
        }

        switch ($action) {
            case 'update_metric_tracker':
                $tracker = $this->trackers->update($tracker, is_array($payload['fields'] ?? null) ? $payload['fields'] : []);

                return ['ok' => true, 'message' => '✅ Metric tracker updated: ' . $tracker->title, 'summary' => 'Metric tracker updated via agent confirm: ' . $tracker->title];

            case 'delete_metric_tracker':
                $title = $tracker->title;
                $this->trackers->delete($user, $tracker);

                return ['ok' => true, 'message' => '✅ Metric tracker deleted: ' . $title, 'summary' => 'Metric tracker deleted via agent confirm: ' . $title];

            case 'add_metric_reading':
                $reading = $this->trackers->addReading($tracker, $payload);

                return ['ok' => true, 'message' => '✅ Reading logged: ' . $tracker->title . ' ' . AgentToolExecutor::plainNumber((float) $reading->value) . ' ' . $tracker->unit, 'summary' => 'Metric reading logged via agent confirm: ' . $tracker->title];

            default:
                $reading = $tracker->readings()->find((int) ($payload['reading_id'] ?? 0));

                if (!$reading) {
                    return ['ok' => false, 'message' => 'That reading no longer exists.', 'summary' => 'Metric reading no longer exists.'];
                }
                $this->trackers->deleteReading($reading);

                return ['ok' => true, 'message' => '✅ Reading deleted from ' . $tracker->title, 'summary' => 'Metric reading deleted via agent confirm: ' . $tracker->title];
        }
    }
}
