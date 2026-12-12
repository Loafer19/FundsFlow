<template>
    <!-- A positive money amount in the user's number format ("1 500,50", "120+35"); the model is a number or null. -->
    <input type="text" inputmode="decimal" autocomplete="off" :value="display" :placeholder="placeholder"
        :aria-label="label" :aria-invalid="Boolean(error)" class="input tabular-nums" :class="error && 'input-error'"
        :title="error || undefined" @input="onInput" @blur="onBlur" />
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { parseAmountInput, toEditableAmount } from '../services/amountInput.js'
import settings from '../services/settings.js'

defineProps({
    label: { type: String, required: true },
    placeholder: { type: String, default: '' },
})

const model = defineModel({ type: Number, default: null })

const display = ref(model.value == null ? '' : toEditableAmount(model.value, settings.moneyFormat))
const parsed = computed(() => parseAmountInput(display.value, settings.moneyFormat))
const error = computed(() => (parsed.value.empty || parsed.value.incomplete ? null : parsed.value.error))

const onInput = (event) => {
    display.value = event.target.value
    const result = parsed.value
    if (result.empty) model.value = null
    else if (result.value != null) model.value = result.value
}

// "120+35" reads back as 155 once the field is left.
const onBlur = () => {
    if (parsed.value.value != null) display.value = toEditableAmount(parsed.value.value, settings.moneyFormat)
}

// A value set from outside (Fill remaining, a reloaded form) replaces the text.
watch(model, (value) => {
    const current = parsed.value.empty ? null : parsed.value.value
    if (value === current) return
    display.value = value == null ? '' : toEditableAmount(value, settings.moneyFormat)
})
</script>
