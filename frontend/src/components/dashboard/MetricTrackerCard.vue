<template>
    <div class="card card-border border-base-300 bg-base-100 min-w-0 h-full dash-card"
        :class="{ 'opacity-60 ring-2 ring-primary/50 shadow-lg': dragging }">
        <div class="card-body p-4 gap-2 min-w-0">
            <div class="flex items-start gap-1.5 min-w-0">
                <button v-if="!preview" type="button"
                    class="btn btn-ghost btn-xs btn-square -ml-1.5 shrink-0 cursor-grab active:cursor-grabbing touch-none report-hide text-base-content/40 tooltip tooltip-right"
                    data-tip="Drag to reorder" aria-label="Drag to reorder" @pointerdown="$emit('drag-start', $event)">
                    <GripVertical :size="16" />
                </button>
                <div class="min-w-0 flex-1">
                    <h3 class="font-semibold text-sm leading-5 flex items-center gap-1.5 min-w-0">
                        <component :is="modeIcon" :size="15" class="shrink-0 text-primary" aria-hidden="true" />
                        <span class="truncate">{{ title }}</span>
                    </h3>
                    <div class="flex flex-wrap gap-1 mt-1 min-w-0">
                        <span class="badge badge-sm badge-soft badge-neutral whitespace-nowrap" :aria-label="`Unit: ${unit}`">{{ unit }}</span>
                        <span class="badge badge-sm badge-ghost whitespace-nowrap">{{ isMeter ? 'Meter' : 'Snapshot' }}</span>
                        <span v-if="tracker?.tag" class="badge badge-sm badge-soft badge-info max-w-full whitespace-nowrap truncate">
                            {{ tracker.tag.emoji }} {{ tracker.tag.title }}
                        </span>
                    </div>
                </div>

                <PopoverMenu v-if="!preview" v-model="logOpen" label="Log reading" panel-class="w-72 p-3"
                    root-class="inline-flex shrink-0 report-hide">
                    <template #trigger="{ toggle }">
                        <button type="button" class="btn btn-ghost btn-xs btn-square tooltip tooltip-bottom" data-tip="Log reading"
                            aria-label="Log reading" :aria-expanded="logOpen" @click="openLog(toggle)">
                            <Plus :size="16" />
                        </button>
                    </template>
                    <form class="flex flex-col gap-2" @submit.prevent="saveReading">
                        <div class="text-sm font-semibold">Log {{ isMeter ? 'reading' : 'value' }}</div>
                        <label class="input input-sm w-full">
                            <input ref="valueInput" v-model="draft.value" type="number" step="any" inputmode="decimal" required
                                :aria-label="`Value, ${unit}`" :placeholder="lastReading ? metricNumber(lastReading.value) : '0'"
                                class="tabular-nums" />
                            <span class="text-base-content/60">{{ unit }}</span>
                        </label>
                        <DateField v-model="draft.recorded_at" sm aria-label="Reading date" required />
                        <input v-model.trim="draft.note" type="text" maxlength="255" placeholder="Note (optional)" aria-label="Note"
                            class="input input-sm w-full" />
                        <p v-if="lastReading" class="text-xs text-base-content/60">
                            Last: {{ metricValue(lastReading.value, unit) }} · {{ dmy(lastReading.date) }}
                        </p>
                        <button type="submit" class="btn btn-primary btn-sm" :disabled="!canLog">
                            <span v-if="trackersStore.isSaving" class="loading loading-spinner loading-xs"></span>
                            <Save v-else :size="14" /> Save
                        </button>
                    </form>
                </PopoverMenu>

                <PopoverMenu v-if="!preview" v-model="menuOpen" label="Card menu" panel-class="w-48 p-2" root-class="inline-flex shrink-0 report-hide">
                    <template #trigger="{ toggle }">
                        <button type="button" class="btn btn-ghost btn-xs btn-square -mr-1.5" aria-label="Card menu"
                            :aria-expanded="menuOpen" @click="toggle">
                            <EllipsisVertical :size="16" />
                        </button>
                    </template>
                    <div class="px-1 pb-1 text-xs uppercase tracking-wide text-base-content/60">Size</div>
                    <div class="join w-full mb-2" role="radiogroup" aria-label="Card size">
                        <button v-for="option in SIZES" :key="option.value" type="button" role="radio"
                            class="join-item btn btn-sm flex-1 tooltip tooltip-bottom"
                            :class="card.size === option.value ? 'btn-primary' : 'btn-ghost border-base-300'"
                            :data-tip="option.tip" :aria-checked="card.size === option.value"
                            @click="$emit('resize', option.value)">
                            {{ option.value }}
                        </button>
                    </div>
                    <ul class="menu menu-sm p-0 w-full">
                        <li><button type="button" @click="openHistory"><History :size="14" /> History / Edit</button></li>
                        <li><button type="button" class="text-error" @click="remove"><Trash2 :size="14" /> Remove</button></li>
                    </ul>
                </PopoverMenu>
            </div>

            <div v-if="!data" class="skeleton h-16 w-full"></div>

            <!-- No reading yet / a meter with one reading: nothing to compare. -->
            <div v-else-if="data.value == null" class="flex-1 flex flex-col items-start justify-center gap-2 py-2 min-w-0">
                <template v-if="data.reading">
                    <div class="text-2xl font-semibold tabular-nums truncate max-w-full">{{ metricValue(data.reading.value, unit) }}</div>
                    <p class="text-xs text-base-content/60">
                        First reading · {{ dmy(data.reading.date) }}. Log one more to see what was used.
                    </p>
                </template>
                <p v-else class="text-sm text-base-content/60">No readings yet.</p>
                <button v-if="!preview" type="button" class="btn btn-soft btn-primary btn-xs" @click="openLogFromBody">
                    <Plus :size="14" /> {{ data.reading ? 'Log reading' : 'Log first reading' }}
                </button>
            </div>

            <template v-else>
                <div class="flex flex-wrap items-end gap-x-3 gap-y-1 min-w-0">
                    <div class="text-2xl font-semibold tabular-nums truncate max-w-full" :aria-label="`${title}: ${metricValue(data.value, unit)}`">
                        {{ metricValue(data.value, unit) }}
                    </div>
                    <span class="text-xs text-base-content/60 pb-1">{{ valueCaption }}</span>
                </div>
                <div class="flex flex-wrap items-center gap-1.5 text-xs min-w-0">
                    <span v-if="data.change != null" class="badge badge-sm tabular-nums tooltip tooltip-bottom"
                        :class="changeClass" :data-tip="previousTip">
                        {{ signedValue(data.change, unit) }}<template v-if="data.change_pct != null"> · {{ pct(data.change_pct) }}</template>
                    </span>
                    <span v-if="data.cost" class="badge badge-sm badge-outline border-base-300 font-medium tabular-nums tooltip tooltip-bottom"
                        :data-tip="costTip">
                        Cost {{ costText(data.cost, unit) }}
                    </span>
                    <span v-if="isMeter && data.reading" class="text-base-content/60 tabular-nums">
                        Reading {{ metricValue(data.reading.value, unit) }}
                    </span>
                </div>
                <div v-if="data.series.length > 1" :class="chartHeight" class="mt-auto">
                    <CardSeriesChart :buckets="buckets" :series="series" :kind="isMeter ? 'bar' : 'line'" bucket="day"
                        :format="(value) => metricValue(value, unit)" />
                </div>
            </template>
        </div>
    </div>
</template>

<script setup>
import { EllipsisVertical, GripVertical, History, Plus, Save, Trash2 } from '@lucide/vue'
import { computed, defineAsyncComponent, nextTick, ref } from 'vue'
import { today } from '../../services/clock.js'
import { askConfirm } from '../../services/confirmDialog.js'
import { formatPercentage } from '../../services/formatters.js'
import { useMetricTrackersStore } from '../../services/metricTrackers.js'
import DateField from '../DateField.vue'
import PopoverMenu from '../PopoverMenu.vue'
import { dmy } from './format.js'
import { costText, metricNumber, metricValue, signedValue, TRACKER_MODES } from './metricFormat.js'

// Chart.js stays out of the main bundle.
const CardSeriesChart = defineAsyncComponent(() => import('../charts/CardSeriesChart.vue'))

const props = defineProps({
    card: { type: Object, required: true },
    // Add card editor: example numbers, no handle and no menus.
    preview: { type: Boolean, default: false },
    dragging: { type: Boolean, default: false },
})

defineEmits(['drag-start', 'resize'])

const SIZES = [
    { value: 'S', tip: 'Small · 1 column' },
    { value: 'M', tip: 'Medium · 2 columns' },
    { value: 'L', tip: 'Large · full width' },
]
const METER_COLOR = '#f59e0b'
const SNAPSHOT_COLOR = '#3b82f6'

const trackersStore = useMetricTrackersStore()
const menuOpen = ref(false)
const logOpen = ref(false)
const valueInput = ref(null)

const data = computed(() => props.card.data ?? null)
const tracker = computed(() => data.value?.tracker ?? null)
const trackerId = computed(() => tracker.value?.id ?? props.card.config?.tracker_id ?? null)
const title = computed(() => tracker.value?.title || props.card.label || 'Metric tracker')
const unit = computed(() => tracker.value?.unit ?? '')
const isMeter = computed(() => (tracker.value?.mode ?? 'meter') === 'meter')
const modeIcon = computed(() => TRACKER_MODES.find((m) => m.value === (isMeter.value ? 'meter' : 'snapshot')).icon)
const lastReading = computed(() => data.value?.reading ?? null)

const pct = (value) => `${value >= 0 ? '+' : ''}${formatPercentage(value)}`

const valueCaption = computed(() => {
    const d = data.value
    if (!d?.date) return ''
    return isMeter.value ? `used ${dmy(d.from)} – ${dmy(d.date)}` : `on ${dmy(d.date)}`
})

// Using less (meter) reads as good; a snapshot growing (savings) reads as good.
const changeClass = computed(() => {
    const change = data.value?.change ?? 0
    if (change === 0) return 'badge-ghost'
    const good = isMeter.value ? change < 0 : change > 0
    return good ? 'badge-success badge-soft' : isMeter.value ? 'badge-warning badge-soft' : 'badge-error badge-soft'
})

const previousTip = computed(() => {
    const d = data.value
    if (d?.previous == null) return ''
    return `Previous: ${metricValue(d.previous, unit.value)} · ${dmy(d.previous_date)}`
})

const costTip = computed(() => {
    const cost = data.value?.cost
    if (!cost) return ''
    const tag = tracker.value?.tag?.title ?? 'the tag'
    return `${metricNumber(cost.spent)} spent on ${tag} ÷ ${metricValue(cost.units, unit.value)} · ${dmy(cost.from)} – ${dmy(cost.to)}`
})

const buckets = computed(() => (data.value?.series ?? []).map((p) => p.date))
const series = computed(() => [
    {
        label: title.value,
        color: isMeter.value ? METER_COLOR : SNAPSHOT_COLOR,
        points: (data.value?.series ?? []).map((p) => p.value),
    },
])
const chartHeight = computed(() => (props.card.size === 'L' ? 'h-48' : props.card.size === 'S' ? 'h-24' : 'h-36'))

// Log a reading: value, date (today by default), optional note.
const blankDraft = () => ({ value: '', recorded_at: today.value, note: '' })
const draft = ref(blankDraft())
const canLog = computed(
    () =>
        draft.value.value !== '' &&
        Number.isFinite(Number(draft.value.value)) &&
        Boolean(draft.value.recorded_at) &&
        !trackersStore.isSaving,
)

const openLog = (toggle) => {
    if (!logOpen.value) draft.value = blankDraft()
    toggle()
    nextTick(() => valueInput.value?.focus())
}
const openLogFromBody = () => {
    draft.value = blankDraft()
    logOpen.value = true
    nextTick(() => valueInput.value?.focus())
}

const saveReading = async () => {
    if (!canLog.value || trackerId.value == null) return
    const ok = await trackersStore.addReading(trackerId.value, {
        value: Number(draft.value.value),
        recorded_at: draft.value.recorded_at,
        note: draft.value.note || null,
    })
    if (ok) {
        logOpen.value = false
        draft.value = blankDraft()
    }
}

const openHistory = () => {
    menuOpen.value = false
    if (trackerId.value != null) trackersStore.openDrawer(trackerId.value)
}

const remove = async () => {
    menuOpen.value = false
    const ok = await askConfirm({
        title: 'Remove tracker?',
        message: `${title.value} and all its readings will be deleted. This cannot be undone.`,
        actionLabel: 'Remove',
        danger: true,
    })
    if (ok && trackerId.value != null) trackersStore.remove(trackerId.value)
}
</script>

<style scoped>
.dash-card {
    transition:
        opacity 0.2s,
        box-shadow 0.2s,
        transform 0.2s;
}
</style>
