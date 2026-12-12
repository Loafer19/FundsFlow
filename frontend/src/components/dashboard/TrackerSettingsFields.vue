<template>
    <div class="flex flex-col gap-3 min-w-0">
        <label class="block">
            <span class="mb-1.5 block text-xs font-semibold">Title</span>
            <input v-model="form.title" type="text" maxlength="100" required placeholder="e.g. Electricity" aria-label="Title"
                class="input w-full" :class="{ 'input-sm': sm }" />
        </label>

        <label class="block">
            <span class="mb-1.5 block text-xs font-semibold">Unit</span>
            <input v-model="form.unit" type="text" maxlength="24" required placeholder="e.g. kWh, km, $" aria-label="Unit"
                class="input w-full" :class="{ 'input-sm': sm }" :list="listId" />
            <datalist :id="listId">
                <option v-for="unit in UNIT_SUGGESTIONS" :key="unit" :value="unit" />
            </datalist>
        </label>

        <div>
            <div class="mb-1.5 text-xs font-semibold">Mode</div>
            <SegmentedControl v-model="form.mode" block size="sm" label="Tracker mode" :options="TRACKER_MODES" />
            <p class="mt-1.5 text-xs text-base-content/60">{{ modeHint }}</p>
        </div>

        <label class="block">
            <span class="mb-1.5 block text-xs font-semibold">Linked tag</span>
            <select v-model="tagId" aria-label="Linked tag" class="select w-full" :class="{ 'select-sm': sm }">
                <option :value="null">None</option>
                <option v-for="tag in tagOptions" :key="tag.id" :value="tag.id">
                    {{ '\u00a0\u00a0'.repeat(tag.depth ?? 0) }}{{ tag.emoji }} {{ tag.title }}{{ tag.archived_at ? ' (archived)' : '' }}
                </option>
            </select>
            <span class="mt-1.5 block text-xs text-base-content/60">
                {{ form.mode === 'meter'
                    ? 'Link a category tag to calculate cost per unit.'
                    : 'Link a category tag to calculate cost per unit (meter mode only).' }}
            </span>
        </label>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { useTagsStore } from '../../services/tags.js'
import SegmentedControl from '../SegmentedControl.vue'
import { TRACKER_MODES, UNIT_SUGGESTIONS } from './metricFormat.js'

defineProps({
    sm: { type: Boolean, default: false },
    listId: { type: String, default: 'tracker-units' },
})

// { title, unit, mode: 'meter' | 'snapshot', tag_id }
const form = defineModel({ type: Object, required: true })
const tagsStore = useTagsStore()

const modeHint = computed(() => TRACKER_MODES.find((m) => m.value === form.value.mode)?.hint ?? '')

// Category tags in tree order; an archived tag the tracker already has stays listed.
const tagOptions = computed(() => {
    const list = tagsStore.list().filter((tag) => tag.role !== 'account')
    const current = tagsStore.tags.find((tag) => tag.id === form.value.tag_id)
    return current?.archived_at ? [...list, current] : list
})
const tagId = computed({
    get: () => form.value.tag_id ?? null,
    set: (value) => {
        form.value.tag_id = value == null ? null : Number(value)
    },
})
</script>
