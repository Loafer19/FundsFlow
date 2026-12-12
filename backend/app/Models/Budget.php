<?php

namespace App\Models;

use App\Enums\BudgetType;
use App\Enums\GoalType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A spending limit (type limit, per week/month/year bucket) or a savings goal
 * (type goal: target = period amount, contributions = transactions with the
 * period's tags since the goal started; see CalculateGoalProgressAction).
 */
class Budget extends Model
{
    use HasFactory;

    /** Same text for the API (BudgetStoreRequest) and the agents' create/update tools. */
    public const DEADLINE_ERROR = 'The deadline must be today or later.';

    protected $fillable = [
        'title',
        'type',
        'goal_type',
        'goal_config',
        'target_date',
        'start_amount',
        'anchor_date',
        'monobank_jar_id',
        'monobank_jar_balance',
        'monobank_jar_balance_at_link',
        'monobank_jar_unlinked_at',
    ];

    protected $attributes = [
        'type' => 'limit',
        'goal_type' => 'savings',
    ];

    protected $casts = [
        'type' => BudgetType::class,
        'goal_type' => GoalType::class,
        'goal_config' => 'array',
        'target_date' => 'date',
        'start_amount' => 'decimal:2',
        'anchor_date' => 'date',
        'monobank_jar_balance' => 'decimal:2',
        'monobank_jar_balance_at_link' => 'decimal:2',
        'monobank_jar_unlinked_at' => 'datetime',
    ];

    public function isGoal(): bool
    {
        return $this->type === BudgetType::Goal;
    }

    /** Kind of goal (classic savings for limits and rows from before goal types). */
    public function goalType(): GoalType
    {
        return $this->goal_type instanceof GoalType ? $this->goal_type : (GoalType::tryFrom((string) $this->goal_type) ?? GoalType::Savings);
    }

    public function isSavingsGoal(): bool
    {
        return $this->isGoal() && $this->goalType() === GoalType::Savings;
    }

    /**
     * Per-kind settings with defaults filled (empty for classic savings goals).
     *
     * @return array<string, mixed>
     */
    public function goalConfig(): array
    {
        return $this->goalType()->normalizeConfig(is_array($this->goal_config) ? $this->goal_config : []) ?? [];
    }

    /** Progress comes from a monobank jar balance (live or last known after unlink). */
    public function isMonobankJar(): bool
    {
        return $this->isGoal() && $this->monobank_jar_id !== null;
    }

    public function monobankJarLinked(): bool
    {
        return $this->isMonobankJar() && $this->monobank_jar_unlinked_at === null;
    }

    /**
     * First day a goal counts contributions from: its earliest period's starts_at.
     */
    public function goalStartDate(): ?string
    {
        $first = $this->relationLoaded('periods')
            ? $this->periods->sortBy(fn (BudgetPeriod $p) => $p->starts_at?->toDateString())->first()
            : $this->periods()->reorder('starts_at')->first();

        return $first?->starts_at?->toDateString();
    }

    /**
     * Move a goal's start: the earliest period begins on $date, and any later
     * period that would now begin before it is clamped, so the earliest
     * starts_at (what progress counts from) is exactly $date.
     */
    public function moveGoalStart(string $date): void
    {
        $periods = $this->periods()->reorder('starts_at')->get();
        $first = $periods->shift();

        if (!$first) {
            return;
        }

        $first->update([
            'starts_at' => $date,
            'ends_at' => $first->ends_at && $first->ends_at->toDateString() < $date ? $date : $first->ends_at,
        ]);

        foreach ($periods as $period) {
            if ($period->starts_at->toDateString() < $date) {
                $period->update([
                    'starts_at' => $date,
                    'ends_at' => $period->ends_at && $period->ends_at->toDateString() < $date ? $date : $period->ends_at,
                ]);
            }
        }

        $this->unsetRelation('periods');
    }

    /**
     * Display name: title, else the tags of $period (default: the open one), else "Limit #id".
     */
    public function label(?BudgetPeriod $period = null): string
    {
        $period ??= $this->relationLoaded('periods')
            ? $this->periods->first(fn (BudgetPeriod $p) => $p->ends_at === null) ?? $this->periods->first()
            : $this->currentPeriod;

        return $this->title
            ?: $period?->tags->map(fn (Tag $tag) => trim($tag->emoji . ' ' . $tag->title))->filter()->implode(', ')
            ?: ($period?->scopeLabel() ?: null)
            ?: ($this->isGoal() && !$this->isSavingsGoal() ? $this->goalType()->label() . ' goal' : null)
            ?: ($this->isGoal() ? 'Goal #' : 'Limit #') . $this->id;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<BudgetPeriod, $this>
     */
    public function periods(): HasMany
    {
        return $this->hasMany(BudgetPeriod::class)->orderByDesc('starts_at');
    }

    /**
     * @return HasOne<BudgetPeriod, $this>
     */
    public function currentPeriod(): HasOne
    {
        return $this->hasOne(BudgetPeriod::class)->whereNull('ends_at');
    }
}
