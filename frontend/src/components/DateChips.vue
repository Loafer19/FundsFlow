<template>
    <div class="flex gap-2 mb-4 flex-wrap" role="radiogroup" :aria-label="label">
        <button v-for="chip in chips" :key="chip.label" type="button" role="radio" class="btn btn-sm"
            :class="chipClass(value === chip.value)" :aria-checked="value === chip.value" @click="pick(chip.value)">
            {{ chip.label }}
        </button>

        <label role="radio" class="btn btn-sm relative" :class="chipClass(isOther)" :aria-checked="isOther">
            <CalendarDays :size="16" />
            {{ isOther ? formatDate(parseLocalDate(value)) : 'Other date' }}
            <!-- Invisible native picker over the chip: a tap opens the OS date sheet on mobile. -->
            <input type="date" class="absolute inset-0 opacity-0 cursor-pointer" :value="value"
                aria-label="Pick a date" @click="openPicker" @change="pick($event.target.value)" />
        </label>
    </div>
</template>

<script setup>
import { CalendarDays } from '@lucide/vue'
import { computed } from 'vue'
import { today } from '../services/clock.js'
import { formatDate, parseLocalDate, toLocalDateStr } from '../services/formatters.js'
import { haptic } from '../services/telegramWebApp.js'

const props = defineProps({
    // Quick picks [{ label, value: 'YYYY-MM-DD' }]; default Today / Yesterday.
    presets: { type: Array, default: null },
    label: { type: String, default: 'Date' },
})

// Empty until the parent fills it (e.g. the Edit modal before a row is picked).
const model = defineModel({ type: String, default: '' })

// The API sends ISO datetimes ("2026-12-05T00:00:00.000000Z"); chips compare plain Y-m-d.
const value = computed(() => toLocalDateStr(model.value))

const yesterday = computed(() => {
    const date = parseLocalDate(today.value)
    date.setDate(date.getDate() - 1)

    return toLocalDateStr(date)
})

const chips = computed(
    () =>
        props.presets ?? [
            { label: 'Today', value: today.value },
            { label: 'Yesterday', value: yesterday.value },
        ],
)

const isOther = computed(() => Boolean(value.value) && !chips.value.some((chip) => chip.value === value.value))

const chipClass = (active) => (active ? 'btn-primary' : 'btn-ghost border-base-300')

const pick = (next) => {
    if (!next || next === value.value) return

    model.value = next
    haptic.select()
}

// Desktop browsers only open the calendar from its tiny icon; open it from anywhere on the chip.
const openPicker = (event) => {
    try {
        event.target.showPicker?.()
    } catch {
        // Not allowed here (e.g. cross-origin iframe) — the native input still works.
    }
}
</script>
