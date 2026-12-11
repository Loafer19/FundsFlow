<template>
    <section v-if="type && fields.length" :class="bare ? 'flex flex-col gap-3' : 'mb-4 overflow-hidden rounded-box border border-base-300'"
        :aria-label="`${type.name} fields`">
        <header v-if="!bare" class="flex items-center gap-2 border-b border-base-300 px-3 py-2"
            :style="{ backgroundColor: `${color}1a` }">
            <span class="grid size-7 place-items-center rounded-field text-base" :style="{ backgroundColor: `${color}33` }">{{ type.emoji || '🧩' }}</span>
            <span class="flex-1 truncate text-sm font-semibold">{{ type.name }}</span>
            <span class="text-xs tabular-nums text-base-content/60">{{ filledCount }}/{{ fillable.length }} filled</span>
        </header>
        <div :class="bare ? 'contents' : 'grid grid-cols-2 gap-x-3 gap-y-3 p-3'">
            <FieldInput v-for="field in fields" :key="field.key" :field="field" :model-value="data[field.key] ?? null"
                :computed-text="field.type === 'computed' ? computedText(field) : ''"
                :locked="!!autoFields[field.key]" :hint="autoFields[field.key]?.hint ?? ''"
                :locked-text="autoFields[field.key]?.display ?? ''"
                :class="bare || WIDE.includes(field.type) ? 'col-span-2' : 'col-span-2 sm:col-span-1'"
                @update:model-value="(value) => set(field.key, value)" />
        </div>
    </section>
</template>

<script setup>
import { computed } from 'vue'
import { displayValue, evaluateFormula, numericValues, visibleFields } from '../services/typeFields.js'
import FieldInput from './FieldInput.vue'

const props = defineProps({
    type: { type: Object, default: null },
    /** No frame or title (the Manage Types preview). */
    bare: { type: Boolean, default: false },
    /** field key → { hint, display? } for auto-filled, read-only fields. */
    autoFields: { type: Object, default: () => ({}) },
})

const data = defineModel('data', { type: Object, default: () => ({}) })

const FALLBACK_COLOR = '#6b7280'
// Chip rows and rating scales need the full width; short inputs sit two to a row.
const WIDE = ['select', 'multiselect', 'rating', 'boolean']

const color = computed(() => props.type?.color || FALLBACK_COLOR)
const fields = computed(() => visibleFields(props.type))
const inputs = computed(() => numericValues(props.type, data.value))

// Computed fields fill themselves, so they do not count towards "n/m filled".
const fillable = computed(() => fields.value.filter((field) => field.type !== 'computed'))
const filledCount = computed(
    () => fillable.value.filter((field) => ![undefined, null, ''].includes(data.value[field.key])).length,
)

const computedText = (field) => {
    const value = evaluateFormula(field.formula, inputs.value)
    return value === null ? '' : displayValue(field, value)
}

const set = (key, value) => {
    data.value = { ...data.value, [key]: value }
}
</script>
