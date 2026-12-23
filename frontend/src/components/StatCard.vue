<template>
    <div class="card card-border border-base-300 bg-base-100 min-w-0">
        <div class="card-body min-w-0" :class="compact ? 'p-2.5 gap-0.5 sm:p-4 sm:gap-1' : 'p-4 gap-1'">
            <div class="flex items-center gap-2 min-w-0">
                <span v-if="iconMeta" class="shrink-0 rounded-lg p-1.5" :class="iconMeta.class">
                    <component :is="iconMeta.component" :size="16" />
                </span>
                <div class="text-xs uppercase tracking-wide text-base-content/60 flex items-center gap-1 min-w-0">
                    <span class="truncate" :class="shortLabel && 'max-sm:hidden'">{{ label }}</span>
                    <span v-if="shortLabel" class="truncate sm:hidden">{{ shortLabel }}</span>
                    <span v-if="hint" class="tooltip shrink-0 normal-case tracking-normal report-hide" :class="hintPlacement" :data-tip="hint">
                        <Info :size="12" class="opacity-60" />
                    </span>
                </div>
            </div>
            <div class="flex flex-wrap items-baseline gap-x-2 min-w-0">
                <span class="font-semibold tabular-nums" :class="[compact ? 'text-base sm:text-lg' : 'text-lg', valueClass]">{{ value || display(current) }}</span>
                <span v-if="note" class="text-xs text-base-content/60">{{ note }}</span>
            </div>
            <div v-if="compare" class="flex flex-wrap items-center gap-2 text-xs">
                <span class="text-base-content/60">
                    vs {{ display(previous) }}<template v-if="previousNote"> · {{ previousNote }}</template>
                </span>
                <span v-if="diff.delta !== null" class="badge badge-sm tabular-nums" :class="diff.badge">
                    {{ diff.delta >= 0 ? '+' : '' }}{{ displayDelta(diff.delta) }}
                    <template v-if="diff.pct !== null"> ({{ formatDeltaPct(diff.pct) }})</template>
                </span>
            </div>
        </div>
    </div>
</template>

<script setup>
import {
    ArrowDownToLine,
    ArrowUpToLine,
    CalendarDays,
    Flag,
    Gauge,
    Info,
    PiggyBank,
    Receipt,
    Scale,
    Target,
    Telescope,
    TrendingDown,
    TrendingUp,
} from '@lucide/vue'
import { computed } from 'vue'
import { compareValues } from '../services/comparison.js'
import { formatMoney, formatPercentage } from '../services/formatters.js'
import settings from '../services/settings.js'

const props = defineProps({
    label: { type: String, required: true },
    // Shorter label for narrow phone cards (falls back to label).
    shortLabel: { type: String, default: '' },
    // null renders as "—" (e.g. a savings rate without income).
    current: { type: [Number, null], default: null },
    previous: { type: [Number, null], default: null },
    // Preformatted main value (e.g. a date range). When set, `current` is not formatted.
    value: { type: String, default: '' },
    valueClass: { type: String, default: '' },
    // Override the named `icon` with a custom Lucide component + tile class.
    iconComponent: { type: [Object, Function], default: null },
    iconClass: { type: String, default: '' },
    // Optional context next to the value / previous value (e.g. the date of a peak).
    note: { type: String, default: '' },
    previousNote: { type: String, default: '' },
    // Hide the "vs previous" line when the period comparison is switched off.
    compare: { type: Boolean, default: true },
    // money (default) · percent (delta in percentage points) · count (integer).
    format: { type: String, default: 'money' },
    // Colour of the delta pill: a drop is good (expenses shown as positive numbers).
    lowerIsBetter: { type: Boolean, default: false },
    // Neither direction is good or bad (e.g. transaction count): grey pill.
    neutral: { type: Boolean, default: false },
    compact: { type: Boolean, default: false },
    hint: { type: String, default: '' },
    // Tooltip placement classes for the hint. DaisyUI lays the tooltip bubble out even while hidden, so a card in the
    // last grid column must open it inwards (tooltip-left) or the bubble widens the whole page.
    hintPlacement: { type: String, default: 'tooltip-bottom before:max-w-44' },
    // income · expenses · net · avg · savings · count · daily · goal · done · low · peak · forecast
    // (unknown → no icon).
    icon: { type: String, default: '' },
})

const ICONS = {
    income: { component: TrendingUp, class: 'bg-success/15 text-success' },
    expenses: { component: TrendingDown, class: 'bg-error/15 text-error' },
    net: { component: Scale, class: 'bg-primary/15 text-primary' },
    avg: { component: Gauge, class: 'bg-info/15 text-info' },
    savings: { component: PiggyBank, class: 'bg-secondary/15 text-secondary' },
    count: { component: Receipt, class: 'bg-base-content/10 text-base-content/70' },
    daily: { component: CalendarDays, class: 'bg-warning/15 text-warning' },
    goal: { component: Target, class: 'bg-primary/15 text-primary' },
    done: { component: Flag, class: 'bg-success/15 text-success' },
    low: { component: ArrowDownToLine, class: 'bg-error/15 text-error' },
    peak: { component: ArrowUpToLine, class: 'bg-success/15 text-success' },
    forecast: { component: Telescope, class: 'bg-info/15 text-info' },
}

const iconMeta = computed(() => {
    if (props.iconComponent) {
        return { component: props.iconComponent, class: props.iconClass || 'bg-base-content/10 text-base-content/70' }
    }
    const named = ICONS[props.icon]
    if (!named) return null
    return props.iconClass ? { ...named, class: props.iconClass } : named
})

const integer = computed(() => new Intl.NumberFormat(settings.moneyFormat, { maximumFractionDigits: 0 }))

const display = (value) => {
    if (value == null || !Number.isFinite(value)) return '—'
    if (props.format === 'percent') return formatPercentage(value)
    if (props.format === 'count') return integer.value.format(value)
    return formatMoney(value)
}

const displayDelta = (value) => {
    if (props.format === 'percent') return `${value.toFixed(1)} pp`
    if (props.format === 'count') return integer.value.format(value)
    return formatMoney(value)
}

// Extreme changes against a tiny previous value read as noise ("+124 731.2%"): cap them.
const formatDeltaPct = (pct) => {
    if (!Number.isFinite(pct)) return formatPercentage(pct)
    if (Math.abs(pct) > 999) return (pct > 0 ? '+' : '−') + '>999%'
    return (pct >= 0 ? '+' : '') + formatPercentage(pct)
}

const diff = computed(() =>
    compareValues(props.current, props.previous, {
        lowerIsBetter: props.lowerIsBetter,
        neutral: props.neutral,
        relative: props.format !== 'percent',
    }),
)
</script>
