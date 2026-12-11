<template>
    <!-- Panel of a right-hand drawer (a <dialog class="modal modal-end">): header with icon + title + close,
         a scrolling body and a footer for the actions. The same layout as the event drawer in TaleLog. -->
    <div class="modal-box flex h-dvh w-full max-w-xl flex-col gap-0 overflow-hidden rounded-none p-0">
        <div class="flex shrink-0 items-center gap-2 border-b border-base-300 px-5 py-4">
            <h2 :id="titleId" class="card-title min-w-0 flex-1">
                <component :is="icon" v-if="icon" :size="22" class="shrink-0" />
                <span class="truncate"><slot name="title">{{ title }}</slot></span>
                <slot name="status" />
            </h2>
            <button type="button" class="btn btn-ghost btn-sm btn-square" aria-label="Close" @click="close">
                <X :size="18" />
            </button>
        </div>

        <div class="min-h-0 min-w-0 flex-1 overflow-y-auto overflow-x-hidden px-5 py-4">
            <slot />
        </div>

        <div v-if="$slots.footer" class="flex min-w-0 shrink-0 flex-wrap items-center gap-2 border-t border-base-300 px-5 py-3">
            <slot name="footer" />
        </div>
    </div>
</template>

<script setup>
import { X } from '@lucide/vue'

defineProps({
    titleId: { type: String, required: true },
    title: { type: String, default: '' },
    // Lucide component, rendered at 22px to the left of the title.
    icon: { type: [Object, Function], default: null },
})

const close = (event) => {
    event.currentTarget.closest('dialog')?.close()
}
</script>
