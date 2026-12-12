<template>
    <div class="card card-border border-base-300 bg-base-100 min-w-0 h-full">
        <div class="card-body p-4 gap-2 min-w-0">
            <h2 class="card-title text-base sm:text-lg min-w-0">
                <slot name="handle" />
                <ChartPie :size="22" class="text-primary shrink-0" />
                <span class="truncate">Top spending tags</span>
                <span class="tooltip tooltip-left sm:tooltip-bottom before:max-w-52 sm:before:max-w-64 font-normal text-sm report-hide" :data-tip="topTagsHint">
                    <Info :size="16" class="opacity-60" />
                </span>
                <span class="ml-auto flex shrink-0"><slot name="menu" /></span>
            </h2>
            <ul class="flex flex-col min-w-0">
                <li v-for="row in topTags" :key="row.key" class="border-b border-base-300/60 last:border-b-0">
                    <button type="button"
                        class="w-full text-left py-2 flex flex-col gap-1 min-w-0 rounded-field hover:bg-base-200/60 px-1 -mx-1 cursor-pointer"
                        :class="{ 'bg-info/10': row.active }" :aria-pressed="row.active"
                        :aria-label="`Filter by ${row.title}`" @click="toggleTagFilter(row)">
                        <span class="flex items-center justify-between gap-2 min-w-0">
                            <span class="flex items-center gap-2 min-w-0">
                                <span class="shrink-0 text-lg leading-none">{{ row.emoji }}</span>
                                <span class="truncate">{{ row.title }}</span>
                            </span>
                            <span class="flex items-center gap-2 shrink-0">
                                <span v-if="row.diff.label" class="badge badge-sm tabular-nums"
                                    :class="row.diff.badge">
                                    {{ row.diff.label }}
                                </span>
                                <span class="font-semibold tabular-nums">{{ formatMoney(row.amount) }}</span>
                            </span>
                        </span>
                        <span class="flex items-center gap-2 min-w-0">
                            <progress class="progress progress-primary h-1.5 flex-1" :value="row.share" max="100"></progress>
                            <span class="text-xs text-base-content/60 tabular-nums w-12 text-right">{{ formatPercentage(row.share) }}</span>
                        </span>
                    </button>
                </li>
            </ul>
        </div>
    </div>
</template>

<script setup>
import { ChartPie, Info } from '@lucide/vue'
import { inject } from 'vue'
import { ANALYTICS } from './useAnalytics.js'

// Built-in Analytics widget. Slots: handle (drag handle) and menu (⋮), filled by My cards.
const { topTags, topTagsHint, toggleTagFilter } = inject(ANALYTICS)
const formatMoney = inject('formatMoney')
const formatPercentage = inject('formatPercentage')
</script>
