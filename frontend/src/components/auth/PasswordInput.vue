<template>
    <label class="input w-full pr-1" :class="{ 'input-error': invalid }">
        <input ref="input" v-model="model" :type="visible ? 'text' : 'password'" :placeholder="placeholder"
            :aria-label="placeholder" :autocomplete="autocomplete" class="grow" minlength="8" maxlength="255" required
            @input="$emit('input')" />
        <button type="button" class="btn btn-ghost btn-xs btn-square" :aria-label="visible ? 'Hide password' : 'Show password'"
            :aria-pressed="visible" @click="visible = !visible">
            <EyeOff v-if="visible" :size="16" />
            <Eye v-else :size="16" />
        </button>
    </label>
</template>

<script setup>
import { Eye, EyeOff } from '@lucide/vue'
import { ref } from 'vue'

defineProps({
    placeholder: { type: String, default: 'Password' },
    autocomplete: { type: String, default: 'current-password' },
    invalid: { type: Boolean, default: false },
})

defineEmits(['input'])

const model = defineModel({ type: String, default: '' })
const visible = ref(false)
const input = ref(null)

defineExpose({
    focus: () => input.value?.focus(),
    hide: () => {
        visible.value = false
    },
})
</script>
