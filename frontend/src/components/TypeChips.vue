<template>
    <fieldset v-if="choices.length" class="fieldset py-0 mb-4">
        <legend class="fieldset-legend pb-1" :id="labelId">Type</legend>
        <div class="grid grid-cols-3 gap-1.5" role="radiogroup" :aria-labelledby="labelId">
            <!-- Selected tile: filled with the type's colour and marked with a check in the corner (absolute, so it never shifts the layout). -->
            <button type="button" role="radio" class="relative flex cursor-pointer flex-col items-center gap-0.5 rounded-box border px-1.5 py-1.5"
                :aria-checked="model == null"
                :class="model == null ? 'border-transparent bg-neutral text-neutral-content' : 'border-base-300 bg-base-100'"
                @click="pick(null)">
                <span v-if="model == null" class="absolute right-1.5 top-1 text-[11px] font-bold leading-none" aria-hidden="true">✓</span>
                <Ban :size="20" class="my-0.5" />
                <span class="text-xs font-semibold">None</span>
            </button>
            <button v-for="type in choices" :key="type.id" type="button" role="radio"
                class="relative flex min-w-0 cursor-pointer flex-col items-center gap-0.5 rounded-box border px-1.5 py-1.5"
                :aria-checked="model === type.id"
                :class="[model === type.id ? 'border-transparent ring-2 ring-offset-1 ring-current' : 'border-base-300 bg-base-100', type.archived_at ? 'tooltip' : '']"
                :style="model === type.id ? tileStyle(type) : null"
                :data-tip="type.archived_at ? 'Archived type' : undefined" @click="pick(type.id)">
                <span v-if="model === type.id" class="absolute right-1.5 top-1 text-[11px] font-bold leading-none" aria-hidden="true">✓</span>
                <span class="text-xl leading-none">{{ type.emoji || '🧩' }}</span>
                <span class="max-w-full truncate text-xs font-semibold">{{ type.name }}</span>
            </button>
        </div>
    </fieldset>
</template>

<script setup>
import { Ban } from '@lucide/vue'
import { computed, useId } from 'vue'
import { haptic } from '../services/telegramWebApp.js'
import { useTransactionTypesStore } from '../services/transactionTypes.js'
import { readableTextOn } from '../services/typeFields.js'

const typesStore = useTransactionTypesStore()

const model = defineModel({ type: [Number, null], default: null })
const emit = defineEmits(['pick'])
const labelId = useId()

// Active types, plus an archived one the transaction already has (it can keep it).
const choices = computed(() => {
    const list = [...typesStore.active]
    const current = typesStore.byId(model.value)
    if (current?.archived_at) list.push(current)
    return list
})

const FALLBACK_COLOR = '#6b7280'
const tileStyle = (type) => {
    const color = type.color || FALLBACK_COLOR
    return { backgroundColor: color, color: readableTextOn(color) }
}

const pick = (id) => {
    if (id === model.value) return
    haptic.select()
    emit('pick', id)
}
</script>
