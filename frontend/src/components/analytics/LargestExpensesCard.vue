<template>
    <div class="card card-border border-base-300 bg-base-100 min-w-0 h-full">
        <div class="card-body p-4 gap-2 min-w-0">
            <h2 class="card-title text-base sm:text-lg min-w-0">
                <slot name="handle" />
                <Flame :size="22" class="text-error shrink-0" />
                <span class="truncate">Largest expenses</span>
                <button type="button" class="btn btn-ghost btn-xs ml-auto report-hide font-normal"
                    @click="jumpToList()">
                    See all
                    <ChevronRight :size="14" />
                </button>
                <slot name="menu" />
            </h2>
            <ul class="flex flex-col min-w-0">
                <li v-for="t in largestExpenses" :key="t.id" class="border-b border-base-300/60 last:border-b-0">
                    <button type="button"
                        class="w-full text-left py-2 flex items-center gap-3 min-w-0 rounded-field hover:bg-base-200/60 px-1 -mx-1 cursor-pointer"
                        @click="jumpToList()">
                        <span class="badge badge-soft badge-info shrink-0 text-lg py-4 px-2 w-10 justify-center">
                            {{ t.emoji || '🏷️' }}
                        </span>
                        <span class="flex flex-col min-w-0 flex-1">
                            <span class="truncate">{{ t.label }}</span>
                            <span class="text-xs text-base-content/60 flex items-center gap-1.5 min-w-0">
                                <span class="shrink-0">{{ formatDate(t.at) }}</span>
                                <TypeSegments :transaction="t.transaction" size="xs" />
                            </span>
                        </span>
                        <span class="flex flex-col items-end shrink-0">
                            <span class="font-semibold tabular-nums">{{ formatMoney(t.amount) }}</span>
                            <span class="text-xs text-base-content/60 tabular-nums">{{ formatPercentage(t.share) }} of spend</span>
                        </span>
                    </button>
                </li>
            </ul>
        </div>
    </div>
</template>

<script setup>
import { ChevronRight, Flame } from '@lucide/vue'
import { inject } from 'vue'
import TypeSegments from '../TypeSegments.vue'
import { ANALYTICS } from './useAnalytics.js'

// Built-in Analytics widget. Slots: handle (drag handle) and menu (⋮), filled by My cards.
const { largestExpenses, jumpToList } = inject(ANALYTICS)
const formatMoney = inject('formatMoney')
const formatPercentage = inject('formatPercentage')
const formatDate = inject('formatDate')
</script>
