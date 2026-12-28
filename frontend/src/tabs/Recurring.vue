<template>
    <section class="min-w-0 max-w-5xl" aria-labelledby="recurring_page_title">
            <div class="flex items-center justify-between gap-2 mb-4">
                <h2 id="recurring_page_title" class="text-xl font-semibold tracking-tight">Recurring</h2>
                <button type="button" @click="recurringStore.openForm()" class="btn btn-primary btn-sm" aria-label="New recurring">
                    <Plus :size="20" />
                    <span class="max-sm:hidden">New recurring</span>
                    <span class="sm:hidden">New</span>
                </button>
            </div>

            <div v-if="filterType" class="mb-3">
                <button type="button" class="btn btn-sm btn-soft gap-1" :aria-label="`Clear ${filterType.name} filter`"
                    @click="recurringStore.clearFilter()">
                    <span v-if="filterType.emoji">{{ filterType.emoji }}</span>
                    {{ filterType.name }}
                    <span aria-hidden="true">×</span>
                </button>
            </div>

            <EmptyState v-if="!recurringStore.rules.length" :icon="Repeat" title="No recurring transactions yet"
                description="Add rent, salary, or a subscription with New recurring above" />

            <EmptyState v-else-if="!recurringStore.visibleRules.length" :icon="Repeat"
                title="No matching recurring" :description="filterType ? `No ${filterType.name} rules` : 'Nothing to show'" />

            <ul v-else class="flex flex-col divide-y divide-base-300 rounded-box border border-base-300 bg-base-100 px-3 sm:px-4">
                <li v-for="rule in recurringStore.visibleRules" :key="rule.id"
                    class="flex cursor-pointer items-center gap-2 py-2.5 transition-opacity duration-200"
                    :class="{ 'opacity-60': !rule.active }" @click="recurringStore.openForm(rule)">
                    <div class="min-w-0 flex-1">
                        <div class="flex items-center gap-2">
                            <button type="button" class="truncate text-left font-medium">{{ serviceName(rule) }}</button>
                            <span v-if="!rule.active" class="badge badge-warning badge-soft badge-sm shrink-0">Paused</span>
                        </div>
                        <div class="mt-0.5 flex flex-wrap items-center gap-x-1.5 gap-y-1 text-xs text-base-content/60">
                            <span>{{ frequencyLabel(rule.frequency) }}</span>
                            <template v-if="rule.active && rule.next_run_at">
                                <span aria-hidden="true">·</span>
                                <span v-if="isOverdue(rule)"
                                    class="badge badge-warning badge-soft badge-sm tooltip tooltip-top"
                                    :data-tip="'Was due ' + dateLabel(rule.next_run_at)">Overdue · was due {{ dateLabel(rule.next_run_at) }}</span>
                                <span v-else>Next {{ dateLabel(rule.next_run_at) }}</span>
                            </template>
                            <!-- Accounts (and a transfer's from ⇄ to) as the same mini-cards as in the transactions table. -->
                            <template v-if="isTransfer(rule) || accountTags(rule).length">
                                <span aria-hidden="true">·</span>
                                <TransactionTags :transaction="rule" :transfer="isTransfer(rule)" readonly accounts-only
                                    :arrow-size="12" class="min-w-0 text-xs" @click.stop />
                            </template>
                            <template v-if="!isTransfer(rule)">
                                <span v-for="tag in categoryTags(rule)" :key="tag.id" class="tooltip" :data-tip="tag.title"
                                    @click.stop>{{ tag.emoji }}</span>
                            </template>
                            <span class="inline-flex" @click.stop>
                                <TypeSegments :transaction="rule" size="xs" />
                            </span>
                        </div>
                    </div>
                    <div v-if="isTransfer(rule)" class="badge badge-outline shrink-0 gap-1 tabular-nums" :class="TRANSFER_AMOUNT_CLASS">
                        <ArrowLeftRight :size="12" aria-hidden="true" />{{ formatMoney(rule.amount) }}
                    </div>
                    <div v-else class="badge badge-outline shrink-0 tabular-nums" :class="rule.amount > 0 ? 'badge-success' : 'badge-error'">
                        {{ rule.amount > 0 ? '+' : '' }}{{ formatMoney(rule.amount) }}
                    </div>
                    <span class="inline-flex" @click.stop>
                        <RecurringMenu :rule="rule" :name="serviceName(rule)" @edit="recurringStore.openForm(rule)" />
                    </span>
                </li>
            </ul>
    </section>
</template>

<script setup>
import { ArrowLeftRight, Plus, Repeat } from '@lucide/vue'
import { computed, onBeforeUnmount } from 'vue'
import EmptyState from './../components/EmptyState.vue'
import RecurringMenu from '../components/RecurringMenu.vue'
import TransactionTags from '../components/TransactionTags.vue'
import TypeSegments from '../components/TypeSegments.vue'
import { today } from '../services/clock.js'
import { dateFormatMap, formatDate, formatMoney, parseLocalDate, toLocalDateStr } from './../services/formatters.js'
import { serviceName } from './../services/recurringTotals.js'
import { useRecurringTransactionsStore } from './../services/recurringTransactions.js'
import settings from './../services/settings.js'
import { useTagsStore } from './../services/tags.js'
import { useTransactionTypesStore } from './../services/transactionTypes.js'
import { isTransfer, TRANSFER_AMOUNT_CLASS } from './../services/transfers.js'

const recurringStore = useRecurringTransactionsStore()
const typesStore = useTransactionTypesStore()
const filterType = computed(() => {
    if (recurringStore.filterTypeId === 'none') return { name: 'No type', emoji: '' }
    return typesStore.byId(recurringStore.filterTypeId)
})

// The type filter (set from the dashboard card) only lasts while the page is open.
onBeforeUnmount(() => recurringStore.clearFilter())

const tagsStore = useTagsStore()

// Same account check as TransactionTags: the nested role, else the catalog.
const isAccount = (tag) => {
    if (tag.role) return tag.role === 'account'
    if (tag.calc_balance != null) return Boolean(tag.calc_balance)
    return tagsStore.tags.find((item) => item.id === tag.id)?.role === 'account'
}
const accountTags = (rule) => (rule.tags ?? []).filter((tag) => isAccount(tag))
const categoryTags = (rule) => (rule.tags ?? []).filter((tag) => !isAccount(tag))

const frequencyLabel = (frequency) => frequency.charAt(0).toUpperCase() + frequency.slice(1)

// "05 Dec", plus the year when it is not this year ("05 Dec, 2027") unless the format already has one.
// A next run before today means the payment was not created or confirmed yet.
const isOverdue = (rule) => Boolean(rule.next_run_at) && toLocalDateStr(rule.next_run_at) < today.value

const dateLabel = (date) => {
    const text = formatDate(date)
    if (!text || dateFormatMap[settings.dateFormat]?.year) return text

    const year = parseLocalDate(toLocalDateStr(date)).getFullYear()

    return year === Number(today.value.slice(0, 4)) ? text : `${text}, ${year}`
}
</script>
