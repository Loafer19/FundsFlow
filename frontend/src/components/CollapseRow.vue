<template>
    <!-- A form section that starts closed and shows a one-line summary of its value (tags, files, place). -->
    <section class="rounded-box border border-base-300 bg-base-100 overflow-hidden">
        <button type="button" class="flex items-center gap-2 px-3 py-2 min-h-11 w-full text-left hover:bg-base-200/70"
            :aria-expanded="open" @click="$emit('toggle')">
            <component :is="icon" :size="16" class="shrink-0 opacity-70" />
            <span class="font-semibold text-sm shrink-0">{{ label }}</span>
            <span v-show="!open" class="flex flex-wrap gap-1 flex-1 min-w-0 items-center">
                <slot name="summary">
                    <span class="text-sm min-w-0 truncate" :class="filled ? 'text-base-content/70' : 'text-base-content/50'">{{ summary }}</span>
                </slot>
            </span>
            <ChevronDown :size="16" class="shrink-0 opacity-50 transition-transform duration-200 ml-auto"
                :class="open ? 'rotate-180' : ''" />
        </button>
        <div class="grid transition-[grid-template-rows] duration-200" :class="open ? 'grid-rows-[1fr]' : 'grid-rows-[0fr]'">
            <div class="overflow-hidden">
                <div v-if="mounted" class="px-3 pb-3 pt-0.5">
                    <slot />
                </div>
            </div>
        </div>
    </section>
</template>

<script setup>
import { ChevronDown } from '@lucide/vue'
import { ref, watch } from 'vue'

const props = defineProps({
    open: { type: Boolean, default: false },
    icon: { type: [Object, Function], required: true },
    label: { type: String, required: true },
    summary: { type: String, default: '' },
    filled: { type: Boolean, default: false },
    // Keep the content mounted while closed (e.g. attachments, so pasted files can be added to it).
    keepMounted: { type: Boolean, default: false },
})
defineEmits(['toggle'])

// Content mounts on the first open and stays, so a closing row keeps its height animation.
const mounted = ref(props.open || props.keepMounted)
watch(
    () => props.open,
    (value) => {
        if (value) mounted.value = true
    },
)
</script>
