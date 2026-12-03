<template>
    <Transition enter-active-class="transition duration-200" enter-from-class="opacity-0 -translate-y-1"
        leave-active-class="transition duration-200" leave-to-class="opacity-0">
        <div v-if="message" role="alert" class="alert alert-error alert-soft mt-3 py-2 px-3 text-sm gap-2 items-start">
            <CircleAlert :size="16" class="shrink-0 mt-0.5" />
            <span class="min-w-0">{{ message }} <slot /></span>
        </div>
    </Transition>
</template>

<script setup>
import { CircleAlert } from '@lucide/vue'

defineProps({
    message: { type: String, default: '' },
})
</script>
