<template>
    <div class="card card-border border-base-300 bg-base-100 min-w-0 h-full">
        <div class="card-body p-4 gap-3 min-w-0">
            <h2 class="card-title text-base sm:text-lg min-w-0">
                <slot name="handle" />
                <Telescope :size="22" class="text-accent shrink-0" />
                <span class="truncate">Forecast · end of {{ periodName }}</span>
                <span class="tooltip tooltip-left sm:tooltip-bottom before:max-w-52 sm:before:max-w-64 font-normal text-sm report-hide" :data-tip="forecast.explanation">
                    <Info :size="16" class="opacity-60" />
                </span>
                <span class="ml-auto flex shrink-0"><slot name="menu" /></span>
            </h2>
            <div class="grid grid-cols-3 gap-2 min-w-0">
                <div v-for="item in forecast.items" :key="item.label" class="min-w-0">
                    <div class="text-xs uppercase tracking-wide text-base-content/60 truncate">{{ item.label }}</div>
                    <div class="text-base sm:text-lg font-semibold tabular-nums" :class="item.class">
                        {{ formatMoney(item.value) }}
                    </div>
                </div>
            </div>
            <p class="text-xs text-base-content/60">
                {{ forecast.summary }}
            </p>
        </div>
    </div>
</template>

<script setup>
import { Info, Telescope } from '@lucide/vue'
import { inject } from 'vue'
import { ANALYTICS } from './useAnalytics.js'

// Built-in Analytics widget. Slots: handle (drag handle) and menu (⋮), filled by My cards.
const { forecast, periodName } = inject(ANALYTICS)
const formatMoney = inject('formatMoney')
</script>
