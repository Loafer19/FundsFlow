<?php

namespace App\Actions\Memory;

use App\Models\Memory;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Long-term assistant memory (modeled on TaleLog): confirmed sentences (stated) and weighted guesses (inferred).
 * A guess starts at 0.30; each repeated support adds 0.25 up to 0.80. A removed note is kept as dismissed,
 * so the same guess is not written again. Stated memories win over a guess with the same text.
 */
class MemoryWriter
{
    public const MAX_LENGTH = 200;

    public const MAX_PER_USER = 100;

    public function ready(): bool
    {
        return Schema::hasTable('memories');
    }

    public static function key(string $body): string
    {
        $key = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $body) ?? ''));

        return mb_substr(trim($key, " .,!?:;\"'"), 0, self::MAX_LENGTH);
    }

    /** The user asked to remember this (or added it in Settings). */
    public function state(User $user, string $body): Memory
    {
        [$body, $key] = $this->clean($body);
        $existing = $this->active($user, $key);

        if ($existing) {
            $existing->fill(['kind' => Memory::STATED, 'body' => $body, 'weight' => 1, 'penalty' => 0, 'confirmed_at' => now()])->save();

            return $existing;
        }

        $this->guardCap($user);

        return $user->memories()->create([
            'kind' => Memory::STATED,
            'body' => $body,
            'claim_key' => $key,
            'weight' => 1,
            'supports' => 1,
            'confirmed_at' => now(),
        ]);
    }

    /** A guess noticed in chat. Refused when noticing is off or the note was removed before. */
    public function guess(User $user, string $body): Memory
    {
        if (!$user->wantsMemoryInferences()) {
            throw ValidationException::withMessages(['body' => 'Noticing patterns is turned off.']);
        }

        [$body, $key] = $this->clean($body);
        $existing = $this->active($user, $key);

        if ($existing?->kind === Memory::STATED) {
            return $existing;
        }

        if ($existing) {
            $existing->supports = min(255, $existing->supports + 1);
            $existing->weight = min(0.8, round(0.3 + 0.25 * ($existing->supports - 1) - $existing->penalty, 2));
            $existing->save();

            return $existing;
        }

        if ($this->dismissed($user, $key)) {
            throw ValidationException::withMessages(['body' => 'That note was removed by the user.']);
        }

        $this->guardCap($user);

        return $user->memories()->create([
            'kind' => Memory::INFERRED,
            'body' => $body,
            'claim_key' => $key,
            'weight' => 0.3,
            'supports' => 1,
        ]);
    }

    public function confirm(User $user, Memory $memory): Memory
    {
        return $this->state($user, $memory->body);
    }

    public function dismiss(Memory $memory): void
    {
        $memory->dismissed_at = now();
        $memory->save();
    }

    /**
     * Lines for the system prompt.
     *
     * @return list<string>
     */
    public function promptLines(User $user): array
    {
        if (!$this->ready()) {
            return [];
        }

        $stated = $user->memories()->where('kind', Memory::STATED)->whereNull('dismissed_at')->latest('id')->limit(20)->pluck('body');
        $guesses = $user->wantsMemoryInferences()
            ? $user->memories()->where('kind', Memory::INFERRED)->whereNull('dismissed_at')->where('weight', '>=', 0.3)->orderByDesc('weight')->limit(10)->pluck('body')
            : collect();
        $lines = [];

        if ($stated->isNotEmpty()) {
            $lines[] = 'Remembered about the user (told by them): ' . $stated->map(fn ($b) => '"' . $b . '"')->implode('; ') . '.';
        }

        if ($guesses->isNotEmpty()) {
            $lines[] = 'Guesses about the user (not confirmed, use lightly): ' . $guesses->map(fn ($b) => '"' . $b . '"')->implode('; ') . '.';
        }

        return $lines;
    }

    /** @return array{0: string, 1: string} */
    private function clean(string $body): array
    {
        $body = trim(preg_replace('/\s+/u', ' ', $body) ?? '');

        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'Write what to remember.']);
        }

        return [mb_substr($body, 0, self::MAX_LENGTH), self::key($body)];
    }

    private function active(User $user, string $key): ?Memory
    {
        return $user->memories()->where('claim_key', $key)->whereNull('dismissed_at')->latest('id')->first();
    }

    private function dismissed(User $user, string $key): bool
    {
        return $user->memories()->where('claim_key', $key)->whereNotNull('dismissed_at')->exists();
    }

    private function guardCap(User $user): void
    {
        if ($user->memories()->whereNull('dismissed_at')->count() >= self::MAX_PER_USER) {
            throw ValidationException::withMessages(['body' => 'Memory is full (' . self::MAX_PER_USER . ' notes). Remove some in Settings first.']);
        }
    }
}
