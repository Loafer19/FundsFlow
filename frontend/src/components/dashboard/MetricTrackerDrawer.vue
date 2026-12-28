<template>
    <dialog id="metric_tracker_drawer" ref="dialogRef" class="modal modal-end" aria-labelledby="metric_tracker_drawer_title"
        @close="trackersStore.closeDrawer()" @cancel.prevent="requestClose" @click.capture="onClickCapture">
        <DrawerBox title-id="metric_tracker_drawer_title" :icon="History">
            <template #title>{{ tracker?.title ?? 'Tracker' }}</template>
            <template #status>
                <span v-if="dirty" class="ml-1 inline-flex items-center gap-1.5 text-xs font-normal text-warning" role="status">
                    <span class="size-2 rounded-full bg-warning" aria-hidden="true"></span>
                    Unsaved
                </span>
            </template>

            <div v-if="!tracker" class="flex flex-col gap-3">
                <div class="skeleton h-10 w-full"></div>
                <div class="skeleton h-32 w-full"></div>
            </div>

            <template v-else>
                <section class="mb-6" aria-labelledby="tracker_readings_title">
                    <div class="mb-2 flex items-center gap-2">
                        <h3 id="tracker_readings_title" class="text-xs uppercase tracking-wide text-base-content/60">
                            {{ tracker.mode === 'meter' ? 'Readings' : 'Values' }}
                        </h3>
                        <span class="badge badge-sm badge-ghost tabular-nums">{{ tracker.readings_count }}</span>
                    </div>

                    <form class="mb-3 grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] gap-2 items-end rounded-box bg-base-200/60 p-2.5"
                        aria-label="Log reading" @submit.prevent="addReading">
                        <label class="input input-sm w-full">
                            <input v-model="reading.value" type="number" step="any" inputmode="decimal" required
                                :aria-label="`Value, ${tracker.unit}`" placeholder="Value" class="tabular-nums" />
                            <span class="text-base-content/60">{{ tracker.unit }}</span>
                        </label>
                        <DateField v-model="reading.recorded_at" sm aria-label="Reading date" required />
                        <button type="submit" class="btn btn-primary btn-sm" :disabled="!canAdd">
                            <Plus :size="14" /> Add
                        </button>
                        <input v-model.trim="reading.note" type="text" maxlength="255" placeholder="Note (optional)" aria-label="Note"
                            class="input input-sm w-full col-span-3" />
                    </form>

                    <p v-if="!tracker.readings.length" class="text-sm text-base-content/60 rounded-box border border-dashed border-base-300 p-3">
                        No readings yet.
                    </p>
                    <ul v-else class="flex flex-col min-w-0">
                        <li v-for="row in tracker.readings" :key="row.id"
                            class="flex items-center gap-3 py-2 border-b border-base-300/60 last:border-b-0 min-w-0">
                            <span class="w-24 shrink-0 text-sm tabular-nums text-base-content/70">{{ dmy(row.recorded_at) }}</span>
                            <span class="min-w-0 flex-1">
                                <span class="block font-medium tabular-nums truncate">{{ metricValue(row.value, tracker.unit) }}</span>
                                <span v-if="row.note" class="block text-xs text-base-content/60 truncate">{{ row.note }}</span>
                            </span>
                            <span v-if="row.delta != null" class="badge badge-sm badge-soft tabular-nums shrink-0 tooltip tooltip-left"
                                :data-tip="tracker.mode === 'meter' ? 'Used since the reading before' : 'Change since the value before'">
                                {{ signedValue(row.delta, tracker.unit) }}
                            </span>
                            <button type="button" class="btn btn-ghost btn-xs btn-square text-error shrink-0"
                                :aria-label="`Delete reading of ${dmy(row.recorded_at)}`" :disabled="trackersStore.isSaving"
                                @click="deleteReading(row)">
                                <Trash2 :size="14" />
                            </button>
                        </li>
                    </ul>
                </section>

                <section aria-labelledby="tracker_settings_title">
                    <h3 id="tracker_settings_title" class="mb-2 text-xs uppercase tracking-wide text-base-content/60">Settings</h3>
                    <form id="tracker_settings_form" @submit.prevent="save">
                        <TrackerSettingsFields v-model="form" list-id="tracker-drawer-units" />
                    </form>
                </section>
            </template>

            <template #footer>
                <button v-if="tracker" type="button" class="btn btn-ghost mr-auto text-error" :disabled="trackersStore.isSaving"
                    @click="removeTracker">
                    <Trash2 :size="18" /> Delete
                </button>
                <span v-else class="mr-auto"></span>
                <button type="button" class="btn btn-outline border-base-300" @click="dialogRef?.close()">Close</button>
                <button type="submit" form="tracker_settings_form" class="btn btn-primary tg-primary" :disabled="!canSave">
                    <span v-if="trackersStore.isSaving" class="loading loading-spinner loading-sm"></span>
                    <Save v-else :size="20" />
                    Save
                </button>
            </template>
        </DrawerBox>
        <form method="dialog" class="modal-backdrop">
            <button>close</button>
        </form>
    </dialog>
</template>

<script setup>
import { History, Plus, Save, Trash2 } from '@lucide/vue'
import { computed, onMounted, ref, watch } from 'vue'
import { today } from '../../services/clock.js'
import { askConfirm } from '../../services/confirmDialog.js'
import { useMetricTrackersStore } from '../../services/metricTrackers.js'
import DateField from '../DateField.vue'
import DrawerBox from '../DrawerBox.vue'
import { dmy } from './format.js'
import { metricValue, signedValue } from './metricFormat.js'
import TrackerSettingsFields from './TrackerSettingsFields.vue'

const trackersStore = useMetricTrackersStore()
const dialogRef = ref(null)

const tracker = computed(() => trackersStore.byId(trackersStore.drawerId))

// Settings: title, unit, mode, linked tag.
const fromTracker = (t) => ({
    title: t?.title ?? '',
    unit: t?.unit ?? '',
    mode: t?.mode ?? 'meter',
    tag_id: t?.tag_id ?? null,
})
const form = ref(fromTracker(tracker.value))
const signature = (f) => JSON.stringify([f.title.trim(), f.unit.trim(), f.mode, f.tag_id ?? null])
const dirty = computed(() => Boolean(tracker.value) && signature(form.value) !== signature(fromTracker(tracker.value)))
const canSave = computed(
    () => dirty.value && form.value.title.trim() !== '' && form.value.unit.trim() !== '' && !trackersStore.isSaving,
)

// The tracker arrives after the list loads (and changes after a save): refill unless the user is mid-edit.
watch(
    () => tracker.value?.id,
    () => {
        form.value = fromTracker(tracker.value)
    },
)

const requestClose = async () => {
    if (dirty.value) {
        const ok = await askConfirm({
            title: 'Discard changes?',
            message: "Your edits haven't been saved.",
            actionLabel: 'Discard',
            danger: true,
        })
        if (!ok) return
    }
    dialogRef.value?.close()
}

const onClickCapture = (event) => {
    if (!dirty.value) return
    if (!event.target.closest?.('[aria-label="Close"], .modal-backdrop button')) return
    event.preventDefault()
    event.stopPropagation()
    requestClose()
}

const save = async () => {
    if (!canSave.value) return
    const saved = await trackersStore.update(tracker.value.id, {
        title: form.value.title.trim(),
        unit: form.value.unit.trim(),
        mode: form.value.mode,
        tag_id: form.value.tag_id ?? null,
    })
    if (saved) form.value = fromTracker(saved)
}

const reading = ref({ value: '', recorded_at: today.value, note: '' })
const canAdd = computed(
    () =>
        reading.value.value !== '' &&
        Number.isFinite(Number(reading.value.value)) &&
        Boolean(reading.value.recorded_at) &&
        !trackersStore.isSaving,
)

const addReading = async () => {
    if (!canAdd.value) return
    const ok = await trackersStore.addReading(tracker.value.id, {
        value: Number(reading.value.value),
        recorded_at: reading.value.recorded_at,
        note: reading.value.note || null,
    })
    if (ok) reading.value = { value: '', recorded_at: reading.value.recorded_at, note: '' }
}

const deleteReading = async (row) => {
    const ok = await askConfirm({
        title: 'Delete reading?',
        message: `The reading of ${dmy(row.recorded_at)} (${metricValue(row.value, tracker.value.unit)}) will be deleted.`,
        actionLabel: 'Delete',
        danger: true,
    })
    if (ok) trackersStore.deleteReading(tracker.value.id, row.id)
}

const removeTracker = async () => {
    const ok = await askConfirm({
        title: 'Delete tracker?',
        message: `${tracker.value.title} and all its readings will be deleted, and its card leaves My cards. This cannot be undone.`,
        actionLabel: 'Delete',
        danger: true,
    })
    if (ok && (await trackersStore.remove(tracker.value.id))) dialogRef.value?.close()
}

onMounted(() => dialogRef.value?.showModal())
</script>
