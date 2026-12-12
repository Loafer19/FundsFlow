<template>
    <!-- Readings of the metric trackers linked to the picked tags, logged together with the transaction, and a quick way
         to start tracking a new one. Blank inputs log nothing. -->
    <section v-if="tags.length" aria-label="Metric readings" class="min-w-0">
        <div v-if="trackers.length || creating" class="rounded-box border border-base-300 bg-base-100">
            <div class="flex items-center gap-2 px-3 pt-2.5 pb-1">
                <Gauge :size="16" class="shrink-0 opacity-70" aria-hidden="true" />
                <span class="text-sm font-semibold">Readings</span>
                <span class="text-xs text-base-content/50">Optional</span>
            </div>

            <ul v-if="trackers.length" class="px-3 pb-1">
                <li v-for="tracker in trackers" :key="tracker.id"
                    class="flex items-start gap-3 border-t border-base-300/60 py-2.5 first:border-t-0">
                    <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-base-200 text-base leading-none" aria-hidden="true">
                        <template v-if="trackerEmoji(tracker)">{{ trackerEmoji(tracker) }}</template>
                        <component :is="tracker.mode === 'meter' ? Gauge : TrendingUp" v-else :size="16" class="opacity-70" />
                    </span>

                    <div class="min-w-0 flex-1">
                        <div class="flex min-w-0 items-center gap-1.5">
                            <label :for="inputId(tracker)" class="truncate text-sm font-medium">{{ tracker.title }}</label>
                            <span class="badge badge-xs badge-outline shrink-0 border-base-300 text-base-content/70">{{ tracker.unit }}</span>
                        </div>
                        <p class="mt-0.5 text-xs text-base-content/60">
                            <template v-if="latestReading(tracker)">
                                Last: <span class="tabular-nums">{{ metricValue(latestReading(tracker).value, tracker.unit) }}</span>
                                · {{ formatDate(parseLocalDate(latestReading(tracker).recorded_at)) }}
                            </template>
                            <template v-else>No readings yet</template>
                        </p>
                        <p v-if="invalid(tracker)" class="mt-0.5 text-xs text-error" role="status">Enter a number</p>
                        <p v-else-if="preview(tracker)" class="mt-0.5 text-xs tabular-nums" :class="preview(tracker).class" role="status">
                            {{ preview(tracker).text }}
                        </p>
                        <p v-else-if="alreadyLogged(tracker)" class="mt-0.5 text-xs text-base-content/60">
                            Already logged this day: <span class="tabular-nums">{{ alreadyLogged(tracker) }}</span>
                        </p>
                    </div>

                    <label class="input input-sm w-32 shrink-0" :class="invalid(tracker) && 'input-error'">
                        <input :id="inputId(tracker)" :ref="(el) => setInput(tracker.id, el)" type="text" inputmode="decimal"
                            autocomplete="off" placeholder="Reading" :value="values[tracker.id] ?? ''"
                            :aria-label="`${tracker.title} reading, ${tracker.unit}`" :aria-invalid="invalid(tracker)"
                            class="tabular-nums" @input="setValue(tracker.id, $event.target.value)" />
                    </label>
                </li>
            </ul>

            <form v-if="creating" class="flex flex-col gap-2.5 border-t border-base-300/60 bg-base-200/40 p-3"
                :class="trackers.length ? '' : 'border-t-0 pt-1'" aria-label="New metric tracker" @submit.prevent="create"
                @keydown.enter.prevent="create">
                <div class="flex flex-wrap gap-1">
                    <button v-for="preset in presets" :key="preset.key" type="button"
                        class="btn btn-xs btn-ghost border-base-300" @click="applyPreset(preset)">
                        {{ preset.label }}
                    </button>
                </div>

                <div class="grid grid-cols-[minmax(0,1fr)_6.5rem] gap-2">
                    <input ref="nameInput" v-model="draft.title" type="text" maxlength="100" placeholder="Name, e.g. Electricity"
                        aria-label="Metric name" class="input input-sm w-full" />
                    <input v-model="draft.unit" type="text" maxlength="24" placeholder="Unit" aria-label="Unit"
                        class="input input-sm w-full" list="tx-metric-units" />
                    <datalist id="tx-metric-units">
                        <option v-for="unit in UNIT_SUGGESTIONS" :key="unit" :value="unit" />
                    </datalist>
                </div>

                <div>
                    <SegmentedControl v-model="draft.mode" block size="sm" label="Metric mode" :options="MODES" />
                    <p class="mt-1 text-xs text-base-content/60">{{ modeHint }}</p>
                </div>

                <label v-if="tags.length > 1" class="flex items-center gap-2 text-xs">
                    <span class="shrink-0 font-semibold">Linked tag</span>
                    <select v-model="draft.tag_id" aria-label="Linked tag" class="select select-sm min-w-0 flex-1">
                        <option v-for="tag in tags" :key="tag.id" :value="tag.id">{{ tag.emoji }} {{ tag.title }}</option>
                    </select>
                </label>
                <p v-else class="truncate text-xs text-base-content/60">
                    Linked to <span class="font-medium text-base-content/80">{{ tags[0].emoji }} {{ tags[0].title }}</span>
                </p>

                <div class="flex justify-end gap-1.5">
                    <button type="button" class="btn btn-ghost btn-sm" @click="creating = false">Cancel</button>
                    <button type="button" class="btn btn-primary btn-sm" :disabled="!canCreate" @click="create">
                        <span v-if="store.isSaving" class="loading loading-spinner loading-xs"></span>
                        <Plus v-else :size="14" />
                        Track
                    </button>
                </div>
            </form>

            <div v-if="!creating" class="border-t border-base-300/60 px-2 py-1">
                <button type="button" class="btn btn-ghost btn-xs gap-1 text-base-content/70" @click="openCreate">
                    <Plus :size="14" /> Track a metric
                </button>
            </div>
        </div>

        <button v-else type="button" class="btn btn-ghost btn-xs -ml-1 gap-1 text-base-content/60" @click="openCreate">
            <Plus :size="14" /> Track a metric
        </button>
    </section>
</template>

<script setup>
import { Gauge, Plus, TrendingUp } from '@lucide/vue'
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { formatDate, parseLocalDate } from '../services/formatters.js'
import { useMetricTrackersStore } from '../services/metricTrackers.js'
import { latestReading, loggedOn, parseReading, previewReading } from '../services/txMetrics.js'
import {
    metricNumber,
    metricValue,
    signedValue,
    TRACKER_PRESETS,
    trackerEmoji,
    UNIT_SUGGESTIONS,
} from './dashboard/metricFormat.js'
import SegmentedControl from './SegmentedControl.vue'

const props = defineProps({
    /** The picked non-account tags (a new tracker links to one of them). */
    tags: { type: Array, required: true },
    /** Trackers linked to those tags (or to their parents). */
    trackers: { type: Array, required: true },
    /** The transaction's day (Y-m-d): readings are dated with it. */
    date: { type: String, required: true },
    /** |amount| of the transaction, for the cost per unit preview. */
    total: { type: Number, default: 0 },
    /** { [tagId]: part } while the amount is split, else null. */
    splits: { type: Object, default: null },
})

/** { [trackerId]: text typed } */
const values = defineModel({ type: Object, required: true })

const store = useMetricTrackersStore()
const inputs = new Map()
const setInput = (id, el) => {
    if (el) inputs.set(id, el)
    else inputs.delete(id)
}
const inputId = (tracker) => `tx_metric_${tracker.id}`
const setValue = (id, text) => {
    values.value = { ...values.value, [id]: text }
}

const typed = (tracker) => parseReading(values.value[tracker.id])
const invalid = (tracker) => Number.isNaN(typed(tracker))

// The amount behind a reading's cost: the tracker tag's part when the amount is split, else all of it, but only
// while no other meter is shown (the amount of one bill cannot be shared between two meters).
const meters = computed(() => props.trackers.filter((tracker) => tracker.mode === 'meter').length)
const amountFor = (tracker) => {
    const part = Number(props.splits?.[tracker.tag_id])

    if (part > 0) return part

    return meters.value === 1 ? props.total : 0
}

const preview = (tracker) => {
    const value = typed(tracker)
    if (value == null || Number.isNaN(value)) return null

    const result = previewReading(tracker, value, props.date, amountFor(tracker))

    if (result.first) return { text: 'First reading, the starting point', class: 'text-base-content/60' }
    if (result.below) return { text: 'Lower than the previous reading', class: 'text-warning' }

    const unit = tracker.unit
    const change = signedValue(result.delta, unit)
    const cost = result.cost ? ` · ≈ ${metricNumber(result.cost)} / ${unit}` : ''

    return { text: change + cost, class: 'text-success' }
}

const alreadyLogged = (tracker) => {
    const rows = loggedOn(tracker, props.date)

    return rows.length ? metricValue(rows[0].value, tracker.unit) : ''
}

// New tracker, inline.
const creating = ref(false)
const nameInput = ref(null)
const draft = reactive({ title: '', unit: '', mode: 'meter', tag_id: null })
const MODES = [
    { value: 'meter', label: 'Meter' },
    { value: 'snapshot', label: 'Snapshot' },
]
const modeHint = computed(() =>
    draft.mode === 'meter'
        ? 'A running counter (kWh, km): shows what was used between readings.'
        : 'A value at a date (savings, weight): shows the latest and its change.',
)
const presets = TRACKER_PRESETS.filter((preset) => preset.mode === 'meter')
const canCreate = computed(() => draft.title.trim() !== '' && draft.unit.trim() !== '' && !store.isSaving)

const applyPreset = (preset) => {
    draft.title = preset.title
    draft.unit = preset.unit
    draft.mode = preset.mode
}

const openCreate = async () => {
    draft.tag_id = props.tags.some((tag) => tag.id === draft.tag_id) ? draft.tag_id : (props.tags[0]?.id ?? null)
    creating.value = true
    await nextTick()
    nameInput.value?.focus()
}

// The linked tag follows the picked tags.
watch(
    () => props.tags.map((tag) => tag.id).join(),
    () => {
        if (!props.tags.some((tag) => tag.id === draft.tag_id)) draft.tag_id = props.tags[0]?.id ?? null
        if (!props.tags.length) creating.value = false
    },
)

// The new tracker joins `trackers` once the store has it: then its input takes the focus.
let focusId = null
watch(
    () => props.trackers.map((tracker) => tracker.id).join(),
    async () => {
        if (focusId == null) return
        await nextTick()
        const input = inputs.get(focusId)
        if (!input) return
        focusId = null
        input.focus()
    },
)

const create = async () => {
    if (!canCreate.value) return
    const tracker = await store.create({
        title: draft.title.trim(),
        unit: draft.unit.trim(),
        mode: draft.mode,
        tag_id: draft.tag_id,
    })
    if (!tracker) return

    focusId = tracker.id
    creating.value = false
    draft.title = ''
    draft.unit = ''
    // The tracker may already be listed: focus right away.
    await nextTick()
    const input = inputs.get(tracker.id)
    if (input) {
        focusId = null
        input.focus()
    }
}
</script>
