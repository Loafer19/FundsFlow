<template>
    <!-- Linked tags / accounts and kind badges -->
    <div v-if="pills.length || badges.length" class="flex items-center gap-1.5 flex-wrap">
        <button v-for="tag in pills" :key="tag.id" type="button"
            class="badge badge-sm badge-ghost gap-1 cursor-pointer hover:bg-base-300 goal-kind__pill"
            @click="$emit('view-tags', pills)">
            {{ tag.emoji }} {{ tag.title }}
        </button>
        <span v-for="badge in badges" :key="badge.text" class="badge badge-sm gap-1" :class="badge.class">
            {{ badge.text }}
        </span>
    </div>

    <div>
        <div class="flex items-baseline justify-between gap-2">
            <span class="text-sm min-w-0">
                <template v-if="kind === 'runway'">
                    <span class="text-lg font-semibold tabular-nums">{{ months(progress.currentMonths) }}</span>
                    <span class="text-base-content/60 tabular-nums"> / {{ months(progress.targetMonths) }} mo</span>
                </template>
                <template v-else-if="kind === 'streak'">
                    <span class="text-lg font-semibold tabular-nums">{{ progress.currentStreak }}</span>
                    <span class="text-base-content/60 tabular-nums"> / {{ progress.targetDays }} days</span>
                </template>
                <template v-else-if="kind === 'debt'">
                    <template v-if="progress.completed">
                        <span class="text-lg font-semibold text-success">Paid off</span>
                    </template>
                    <template v-else>
                        <span class="text-lg font-semibold tabular-nums">{{ formatMoney(progress.remainingAmount) }}</span>
                        <span class="text-base-content/60"> left</span>
                    </template>
                </template>
                <template v-else>
                    <span class="text-lg font-semibold tabular-nums"
                        :class="{ 'text-success': progress.status === 'on_track' }">{{ pct(progress.currentRate) }}%</span>
                    <span class="text-base-content/60 tabular-nums"> / {{ pct(progress.targetRate) }}%</span>
                </template>
            </span>
            <span class="text-sm font-semibold tabular-nums shrink-0" :class="{ 'text-success': progress.completed }">
                {{ kind === 'debt' ? progress.percent + '% paid' : progress.percent + '%' }}
            </span>
        </div>
        <div class="goal-bar tooltip tooltip-bottom w-full mt-1.5" role="progressbar"
            :aria-valuenow="progress.percent" aria-valuemin="0" aria-valuemax="100" :aria-label="barLabel"
            :data-tip="barLabel">
            <div class="goal-bar__fill" :class="barClass" :style="{ width: Math.min(progress.progressPercent, 100) + '%' }"></div>
        </div>
    </div>

    <!-- Streak: one dot per day (green = within the cap, red = over it, muted = still ahead) -->
    <div v-if="kind === 'streak'" class="flex flex-wrap gap-1" role="list" aria-label="Days of the challenge">
        <span v-for="day in progress.recentDays" :key="day.date" role="listitem"
            class="goal-dot tooltip tooltip-bottom" :class="'goal-dot--' + day.status"
            :data-tip="dayTip(day)" :aria-label="dayTip(day)"></span>
    </div>

    <!-- Savings rate: the last 6 months, hit or missed -->
    <div v-if="kind === 'savings_rate'" class="grid grid-cols-6 gap-1" role="list" aria-label="Last 6 months">
        <span v-for="month in progress.history" :key="month.month" role="listitem"
            class="badge badge-sm w-full gap-0.5 px-1 tabular-nums tooltip tooltip-bottom"
            :class="month.hit ? 'badge-success badge-soft' : month.income > 0 ? 'badge-error badge-soft' : 'badge-ghost'"
            :data-tip="month.income > 0 ? `${month.label}: ${pct(month.rate)}% saved` : `${month.label}: no income`">
            <Check v-if="month.hit" :size="11" />
            <X v-else-if="month.income > 0" :size="11" />
            {{ month.label }}
        </span>
    </div>

    <div class="text-sm text-base-content/70 flex flex-col gap-0.5">
        <template v-if="kind === 'runway'">
            <span v-if="progress.monthlyBurn > 0" class="tabular-nums">
                Burn ~{{ formatMoney(Math.round(progress.monthlyBurn)) }}/mo · Target {{ formatMoney(Math.round(progress.targetAmount)) }}
            </span>
            <span v-else>No expenses in the last {{ progress.lookbackMonths }} months to measure the burn yet</span>
            <span class="text-xs text-base-content/60 tabular-nums">
                Balance {{ formatMoney(progress.currentAmount) }}<template v-if="progress.completed"> · covered — well done! 🎉</template>
                <template v-else-if="progress.remaining > 0"> · {{ formatMoney(Math.round(progress.remaining)) }} to go</template>
            </span>
        </template>
        <template v-else-if="kind === 'streak'">
            <span v-if="progress.completed" class="text-success font-medium">Challenge complete — {{ progress.bestStreak }} days in a row! 🎉</span>
            <span v-else-if="progress.status === 'broken'" class="text-warning">Over the cap today — the streak restarts tomorrow</span>
            <span v-else>{{ progress.targetDays - progress.currentStreak }} {{ progress.targetDays - progress.currentStreak === 1 ? 'day' : 'days' }} to go</span>
            <span class="text-xs text-base-content/60">Best {{ progress.bestStreak }} · {{ progress.daysPassed }} of {{ progress.daysElapsed }} days within the cap</span>
        </template>
        <template v-else-if="kind === 'debt'">
            <span class="tabular-nums">
                {{ formatMoney(progress.paidAmount) }} / {{ formatMoney(progress.target) }}<template
                    v-if="progress.projectedDate"> · Est. {{ formatDate(progress.projectedDate) }}</template>
            </span>
            <span v-if="!progress.completed && progress.monthlyPace > 0" class="text-xs text-base-content/60 tabular-nums">
                Pace ~{{ formatMoney(Math.round(progress.monthlyPace)) }}/mo<template v-if="progress.requiredAmount"> · need ~{{ formatMoney(Math.ceil(progress.requiredAmount)) }}/{{ progress.requiredPer }}</template>
            </span>
            <span v-else-if="!progress.completed" class="text-xs text-base-content/60">No payments in the last 3 months to project a date yet</span>
        </template>
        <template v-else>
            <span v-if="progress.income <= 0">No income this month yet</span>
            <span v-else-if="progress.headroomOrGap >= 0" class="tabular-nums">
                <span class="font-medium text-base-content">{{ formatMoney(Math.floor(progress.headroomOrGap)) }}</span> headroom this month
            </span>
            <span v-else class="tabular-nums">
                <span class="font-medium text-warning">{{ formatMoney(Math.ceil(-progress.headroomOrGap)) }}</span> over — cut back to hit {{ pct(progress.targetRate) }}%
            </span>
            <span class="text-xs text-base-content/60">Hit {{ progress.monthsHit }} of the last {{ progress.history.length }} months</span>
        </template>
    </div>

    <div class="text-xs text-base-content/50 tabular-nums">
        <template v-if="kind === 'runway'">Average of the last {{ progress.lookbackMonths }} months · transfers excluded</template>
        <template v-else-if="kind === 'streak'">Since {{ formatDate(progress.startedAt) }}</template>
        <template v-else-if="kind === 'debt'">
            Since {{ formatDate(progress.startedAt) }}<template v-if="progress.startAmount > 0"> · {{ formatMoney(progress.startAmount) }} paid before</template><template
                v-if="progress.targetDate"> · deadline {{ formatDate(progress.targetDate) }}</template>
        </template>
        <template v-else>Income − expenses this month · transfers excluded</template>
    </div>
</template>

<script setup>
import { Check, X } from '@lucide/vue'
import { computed } from 'vue'
import { formatDate, formatMoney } from '../../services/formatters.js'

const props = defineProps({
    budget: { type: Object, required: true },
    // goalKindProgress() result (services/goalKinds.js).
    progress: { type: Object, required: true },
})

defineEmits(['view-tags'])

const kind = computed(() => props.progress.kind)

const months = (value) => (Number(value) || 0).toFixed(1)
const pct = (value) => {
    const n = Number(value) || 0
    return Number.isInteger(n) ? String(n) : n.toFixed(1)
}

const pills = computed(() => {
    if (kind.value === 'runway') return props.progress.accountTags ?? []
    if (kind.value === 'savings_rate') return []
    return props.progress.tags ?? []
})

const badges = computed(() => {
    if (kind.value === 'runway' && props.progress.allAccounts) return [{ text: 'All accounts', class: 'badge-outline' }]
    if (kind.value === 'streak') {
        const cap = props.progress.dailyLimit
        return [{ text: cap > 0 ? `Cap ${formatMoney(cap)}/day` : 'No spending', class: 'badge-outline' }]
    }
    return []
})

const barClass = computed(
    () =>
        ({
            completed: 'bg-success',
            on_track: 'bg-success',
            behind: 'bg-warning',
            broken: 'bg-warning',
            paused: 'bg-base-content/40',
            no_data: 'bg-base-content/40',
        })[props.progress.status] ?? 'bg-primary',
)

const barLabel = computed(() => {
    const p = props.progress
    if (kind.value === 'runway') return `${months(p.currentMonths)} of ${months(p.targetMonths)} months covered`
    if (kind.value === 'streak') return `${p.currentStreak} of ${p.targetDays} days in a row`
    if (kind.value === 'debt') return `${p.percent}% of the debt paid`
    return `${pct(p.currentRate)}% of income saved this month (target ${pct(p.targetRate)}%)`
})

const dayTip = (day) => {
    if (day.status === 'future') return `${formatDate(day.date)} · ahead`
    if (day.spent > 0) return `${formatDate(day.date)} · spent ${formatMoney(day.spent)}`
    return `${formatDate(day.date)} · no spending`
}
</script>

<style scoped>
.goal-bar {
    position: relative;
    display: block;
    height: 0.5rem;
    border-radius: 9999px;
    background: color-mix(in oklab, var(--color-base-content) 14%, transparent);
}

.goal-bar__fill {
    position: absolute;
    inset: 0 auto 0 0;
    border-radius: inherit;
    transition: width 0.2s ease;
}

.goal-dot {
    display: block;
    width: 0.75rem;
    height: 0.75rem;
    border-radius: 9999px;
    transition: transform 0.2s ease;
}

.goal-dot:hover {
    transform: scale(1.25);
}

.goal-dot--pass {
    background: var(--color-success);
}

.goal-dot--fail {
    background: var(--color-error);
}

.goal-dot--future {
    background: color-mix(in oklab, var(--color-base-content) 14%, transparent);
}
</style>
