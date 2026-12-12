<template>
    <div class="card card-border border-base-300 bg-base-100 min-w-0 h-full @container">
        <div class="card-body p-4 gap-3 min-w-0">
            <div class="flex flex-wrap items-center gap-2 min-w-0">
                <slot name="handle" />
                <button type="button" class="card-title text-base sm:text-lg min-w-0 cursor-pointer rounded-field px-1 -mx-1 hover:bg-base-200 disabled:hover:bg-transparent"
                    :aria-expanded="balancesOpen" aria-controls="analytics-tag-balances"
                    :disabled="inReport" @click="toggleBalances">
                    <ChevronDown :size="20" class="shrink-0 transition-transform report-hide"
                        :class="{ '-rotate-90': !balancesOpen }" />
                    <span class="tooltip tooltip-bottom before:max-w-52 font-semibold"
                        data-tip="Parent tags include child tags">
                        Balances Per Tag
                    </span>
                    <span v-if="inReport" class="text-sm font-normal text-base-content/60">
                        · {{ balancesScope === 'period' ? 'this period' : 'all time' }}
                    </span>
                </button>
                <div class="join ml-auto report-hide" role="radiogroup" aria-label="Balances scope">
                    <button v-for="option in balanceScopes" :key="option.value" type="button" role="radio"
                        class="join-item btn btn-xs" :class="balancesScope === option.value ? 'btn-primary' : 'btn-ghost border-base-300'"
                        :aria-checked="balancesScope === option.value" @click="setBalancesScope(option.value)">
                        {{ option.label }}
                    </button>
                </div>
                <slot name="menu" />
            </div>
            <!-- Two columns once the card itself is wide enough (it can be resized to half width). -->
            <div v-show="balancesOpen" id="analytics-tag-balances"
                class="grid grid-cols-1 @lg:grid-cols-2 gap-x-4 @lg:gap-x-8 gap-y-0 min-w-0">
                <div v-for="tag in balancesByTags" :key="tag.id"
                    class="flex items-center justify-between gap-2 min-w-0 py-2.5 border-b border-base-300/60">
                    <div class="flex min-w-0 items-center gap-2">
                        <div class="badge badge-soft badge-info shrink-0 text-xl py-4 px-2">
                            {{ tag.emoji }}
                        </div>
                        <span class="truncate">{{ tag.title }}</span>
                    </div>
                    <span class="min-w-0 max-w-[45%] shrink text-base sm:text-xl tabular-nums tooltip tooltip-left text-right whitespace-nowrap"
                        :data-tip="tag.txns + ' transaction' + (tag.txns === 1 ? '' : 's')">
                        {{ formatMoney(tag.balance) }}
                    </span>
                </div>
                <p v-if="!balancesByTags.length" class="text-sm text-base-content/60 py-2">
                    No account tags yet. Set a tag's role to Account to see its balance here.
                </p>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ChevronDown } from '@lucide/vue'
import { inject } from 'vue'
import { ANALYTICS } from './useAnalytics.js'

// Built-in Analytics widget. Slots: handle (drag handle) and menu (⋮), filled by My cards.
const { inReport, balanceScopes, balancesScope, balancesOpen, setBalancesScope, toggleBalances, balancesByTags } =
    inject(ANALYTICS)
const formatMoney = inject('formatMoney')
</script>
