<template>
    <div class="card card-border border-base-300 bg-base-100 min-w-0 h-full">
        <div class="card-body p-4 gap-2 min-w-0">
            <h2 class="card-title text-base sm:text-lg min-w-0">
                <slot name="handle" />
                <Lightbulb :size="22" class="text-warning shrink-0" />
                Insights
                <span class="ml-auto flex shrink-0"><slot name="menu" /></span>
            </h2>
            <ul class="flex flex-col gap-1.5 text-sm min-w-0">
                <li v-for="insight in insights" :key="insight.key" class="flex gap-2 min-w-0">
                    <span class="shrink-0 w-5 text-center">{{ insight.icon }}</span>
                    <span class="min-w-0">{{ insight.text }}</span>
                </li>
            </ul>
        </div>
    </div>
</template>

<script setup>
import { Lightbulb } from '@lucide/vue'
import { inject } from 'vue'
import { ANALYTICS } from './useAnalytics.js'

// Built-in Analytics widget. Slots: handle (drag handle) and menu (⋮), filled by My cards.
const { insights } = inject(ANALYTICS)
</script>
