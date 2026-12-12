<template>
    <div class="card card-border border-base-300 bg-base-100 min-w-0 h-full">
        <div class="card-body p-4 gap-3 min-w-0 h-full">
            <h2 class="card-title text-base sm:text-lg min-w-0">
                <slot name="handle" />
                <Repeat :size="22" class="text-primary shrink-0" />
                <span class="truncate">Recurring</span>
                <span class="tooltip tooltip-bottom before:max-w-52 sm:before:max-w-64 font-normal text-sm"
                    data-tip="Active expense recurring rules, normalized to a month. Daily × 365/12, weekly × 52/12, yearly ÷ 12. Bars are grouped by type. View all opens Recurring; click a type to filter."
                    @click.stop>
                    <Info :size="16" class="opacity-60" />
                </span>
                <button type="button" class="btn btn-ghost btn-xs ml-auto font-normal"
                    @click="recurringStore.openAll()">
                    View all
                    <ChevronRight :size="14" />
                </button>
                <slot name="menu" />
            </h2>
            <div class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5 min-w-0">
                <span class="text-lg font-semibold tabular-nums">≈ {{ formatMoney(recurring.monthly) }}</span>
                <span class="text-sm text-base-content/60">/ month</span>
                <span class="text-base-content/30">·</span>
                <span class="text-base font-semibold tabular-nums">{{ formatMoney(recurring.yearly) }}</span>
                <span class="text-sm text-base-content/60">/ year</span>
            </div>
            <div class="text-xs text-base-content/60 -mt-1">
                {{ recurring.count }} active · next {{ formatDate(recurring.nextDate) }} · {{ recurring.nextName }}
            </div>
            <ul class="flex flex-col gap-2 min-w-0">
                <li v-for="group in recurring.groups" :key="group.id" class="min-w-0">
                    <button type="button" class="w-full text-left min-w-0 rounded-field hover:bg-base-200/60 px-1 -mx-1 cursor-pointer"
                        :aria-label="`Open Recurring, filtered to ${group.name}`"
                        @click="recurringStore.openFiltered(group.typeId)">
                        <div class="flex items-center justify-between gap-2 min-w-0">
                            <span class="flex items-center gap-2 min-w-0">
                                <span v-if="group.emoji" class="shrink-0 text-lg leading-none">{{ group.emoji }}</span>
                                <span class="truncate">{{ group.name }}</span>
                                <span class="text-xs text-base-content/50 tabular-nums shrink-0">{{ group.count }}</span>
                            </span>
                            <span class="font-semibold tabular-nums shrink-0">{{ formatMoney(group.monthly) }}</span>
                        </div>
                        <p v-if="group.preview" class="text-xs text-base-content/50 truncate mt-0.5">{{ group.preview }}</p>
                        <div class="flex items-center gap-2 min-w-0 mt-1">
                            <span class="h-1.5 flex-1 rounded-full bg-base-300 overflow-hidden">
                                <span class="block h-full rounded-full" :style="{ width: group.share + '%', backgroundColor: group.color || 'var(--color-primary)' }"></span>
                            </span>
                            <span class="text-xs text-base-content/60 tabular-nums w-12 text-right">{{ formatPercentage(group.share) }}</span>
                        </div>
                    </button>
                </li>
            </ul>
        </div>
    </div>
</template>

<script setup>
import { ChevronRight, Info, Repeat } from '@lucide/vue'
import { inject } from 'vue'
import { ANALYTICS } from './useAnalytics.js'

// Built-in Analytics widget. Slots: handle (drag handle) and menu (⋮), filled by My cards.
const { recurring, recurringStore } = inject(ANALYTICS)
const formatMoney = inject('formatMoney')
const formatPercentage = inject('formatPercentage')
const formatDate = inject('formatDate')
</script>
