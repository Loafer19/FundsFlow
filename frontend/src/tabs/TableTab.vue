<template>
    <div class="flex flex-wrap items-center gap-2 mb-3">
        <label v-if="dateRangeTransactions.length" class="input input-sm min-w-0 flex-1 max-w-xs border-base-300 text-sm">
            <Search :size="16" class="text-base-content/60" />
            <input v-model="searchQuery" type="text" placeholder="Search notes" aria-label="Search notes" />
            <button v-if="searchQuery" type="button" class="btn btn-ghost btn-xs btn-circle" aria-label="Clear search"
                @click="searchQuery = ''">
                <X :size="12" />
            </button>
        </label>

        <span v-if="listDay" class="badge badge-info gap-1 pl-2 pr-0.5">
            <CalendarDays :size="12" aria-hidden="true" />
            {{ formatDate(parseLocalDate(listDay)) }}
            <button type="button" class="btn btn-ghost btn-xs btn-circle" aria-label="Show the whole period"
                @click="listDay = null">
                <X :size="12" />
            </button>
        </span>

        <button v-if="listFiltersActive && !inReport" type="button" class="btn btn-ghost btn-sm report-hide"
            @click="clearAllFilters">
            Clear all
        </button>

        <button v-if="!inReport" type="button"
            class="btn btn-sm border-base-300 text-base-content/50 gap-1 tooltip tooltip-left report-hide max-sm:btn-square ml-auto"
            data-tip="Import a bank statement"
            aria-label="Import a bank statement"
            @click="goToImport()">
            <FileUp :size="16" />
            <span class="max-sm:hidden">Import</span>
        </button>
    </div>

    <EmptyState v-if="!dateRangeTransactions.length" :icon="List" title="No transactions in this period"
        description="Nothing in this period. Add a transaction or pick another date range."
        action-label="Add Transaction" @action="openAdd" />

    <template v-else>

        <EmptyState v-if="!filteredTransactions.length" :icon="Search" title="No transactions match the current filters"
            :description="listDay ? 'Try a different search term, clear the tag filter or show the whole period' : 'Try a different search term or clear the tag filter (including Untagged)'"
            action-label="Clear all" :action-icon="X" @action="clearAllFilters" />

        <!-- Phones: a stacked list grouped by day, no sideways scrolling. Tap a row to edit it. -->
        <div v-if="filteredTransactions.length" class="sm:hidden flex flex-col gap-3" data-mobile-tx-list>
            <section v-for="group in mobileGroups" :key="group.day"
                class="card card-border border-base-300 bg-base-100 overflow-hidden">
                <h3 class="flex items-center justify-between gap-2 px-3 py-2 bg-base-200/60 text-xs font-medium text-base-content/70">
                    <span>{{ formatDate(parseLocalDate(group.day)) }}</span>
                    <span class="tabular-nums">{{ group.countLabel }}</span>
                </h3>
                <ul class="divide-y divide-base-200">
                    <li v-for="transaction in group.items" :key="transaction.id" :data-tx-id="transaction.id">
                        <button type="button" class="relative flex w-full items-center gap-3 px-3 py-2.5 text-left active:bg-base-200"
                            :aria-label="'Edit transaction ' + mobileTitle(transaction)" @click="editTransaction(transaction)">
                            <span v-if="typeColor(transaction)" class="absolute inset-y-0 left-0 w-1 rounded-r-full"
                                :style="{ backgroundColor: typeColor(transaction) }" aria-hidden="true" />
                            <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                                <span class="flex min-w-0 items-center gap-1.5 text-sm font-medium">
                                    <template v-if="isTransfer(transaction)">
                                        <template v-for="(tag, index) in transferPair(transaction)" :key="index">
                                            <ArrowLeftRight v-if="index === 1" :size="13" class="shrink-0 text-base-content/50" aria-hidden="true" />
                                            <span class="truncate"><span v-if="tag.emoji">{{ tag.emoji }} </span>{{ tag.title }}</span>
                                        </template>
                                    </template>
                                    <span v-else class="truncate">
                                        <template v-if="transaction.tags?.length">
                                            <template v-for="(tag, index) in transaction.tags" :key="tag.id"><span v-if="index"> · </span><span v-if="tag.emoji">{{ tag.emoji }} </span>{{ tag.title }}<span
                                                    v-if="splitAmountOf(transaction, tag) != null" class="font-normal tabular-nums text-base-content/60"> {{ formatMoney(splitAmountOf(transaction, tag)) }}</span></template>
                                        </template>
                                        <span v-else class="text-base-content/50">No tags</span>
                                    </span>
                                </span>
                                <span v-if="transaction.note || transaction.attachments?.length || typesStore.byId(transaction.transaction_type_id)"
                                    class="flex min-w-0 items-center gap-1.5 text-xs text-base-content/60">
                                    <span v-if="typesStore.byId(transaction.transaction_type_id)" class="shrink-0">{{ typesStore.byId(transaction.transaction_type_id).name }}</span>
                                    <span v-if="typesStore.byId(transaction.transaction_type_id) && transaction.note" aria-hidden="true">·</span>
                                    <span v-if="transaction.note" class="truncate">{{ transaction.note }}</span>
                                    <Paperclip v-if="transaction.attachments?.length" :size="12" class="shrink-0" aria-hidden="true" />
                                </span>
                            </span>
                            <span class="flex shrink-0 flex-col items-end gap-0.5">
                                <span v-if="isTransfer(transaction)" class="badge badge-outline badge-neutral font-semibold gap-1">
                                    <ArrowLeftRight :size="12" aria-hidden="true" />{{ formatMoney(transaction.amount) }}
                                </span>
                                <span v-else class="badge badge-outline font-semibold"
                                    :class="transaction.amount > 0 ? 'badge-success' : 'badge-error'">
                                    {{ transaction.amount > 0 ? '+' : '' }}{{ formatMoney(transaction.amount) }}
                                </span>
                                <TransferExtras v-if="isTransfer(transaction)" :transaction="transaction" />
                                <span v-else-if="isSplit(transaction)" class="inline-flex items-center gap-0.5 text-[11px] text-base-content/60">
                                    <Split :size="11" aria-hidden="true" />Split
                                </span>
                            </span>
                        </button>
                    </li>
                </ul>
            </section>
        </div>

        <div v-if="filteredTransactions.length" class="card card-border border-base-300 bg-base-100 overflow-hidden max-sm:hidden" data-type-row-list>
            <div class="overflow-x-auto">
                <table class="table">
                    <thead>
                        <tr>
                            <th></th>
                            <th role="button" tabindex="0" class="cursor-pointer hover:bg-base-200"
                                :aria-sort="sortConfig.key === 'at' ? (sortConfig.direction === 'asc' ? 'ascending' : 'descending') : 'none'"
                                @click="sortBy('at')" @keydown.enter.prevent="sortBy('at')"
                                @keydown.space.prevent="sortBy('at')">
                                Date
                                <span v-if="sortConfig.key === 'at'" class="report-hide">
                                    {{ sortConfig.direction === 'asc' ? '↑' : '↓' }}
                                </span>
                            </th>
                            <th role="button" tabindex="0" class="cursor-pointer hover:bg-base-200"
                                :aria-sort="sortConfig.key === 'amount' ? (sortConfig.direction === 'asc' ? 'ascending' : 'descending') : 'none'"
                                @click="sortBy('amount')" @keydown.enter.prevent="sortBy('amount')"
                                @keydown.space.prevent="sortBy('amount')">
                                Amount
                                <span v-if="sortConfig.key === 'amount'" class="report-hide">
                                    {{ sortConfig.direction === 'asc' ? '↑' : '↓' }}
                                </span>
                            </th>
                            <th class="whitespace-nowrap max-sm:max-w-28">Type</th>
                            <th>Tags</th>
                            <th>Note</th>
                            <th class="w-0">
                                <span class="sr-only">Files</span>
                                <Paperclip :size="14" aria-hidden="true" class="report-hide" />
                            </th>
                            <th class="table-actions-col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="transaction in filteredTransactions" :key="transaction.id"
                            :data-tx-id="transaction.id" class="type-list-row group/row transition-colors duration-200">
                                <td class="relative">
                                    <span v-if="typeColor(transaction)"
                                        class="absolute inset-y-0 left-0 w-1 rounded-r-full"
                                        :style="{ backgroundColor: typeColor(transaction) }"
                                        aria-hidden="true" />
                                    <div class="flex items-center gap-1.5" :class="typeColor(transaction) && 'pl-2'">
                                        <span class="tooltip tooltip-right" :data-tip="sourceLabel(transaction.source)"
                                            :aria-label="sourceLabel(transaction.source)">
                                            <component :is="sourceIcon(transaction.source)"
                                                :size="18"
                                                aria-hidden="true" />
                                        </span>
                                    </div>
                                </td>
                                <td class="min-w-18">{{ formatDate(transaction.at) }}</td>
                                <td>
                                    <div v-if="isTransfer(transaction)" class="flex flex-col items-start gap-0.5">
                                        <div class="badge badge-outline badge-neutral font-semibold gap-1 tooltip tooltip-right"
                                            data-tip="Transfer">
                                            <ArrowLeftRight :size="12" aria-hidden="true" />{{ formatMoney(transaction.amount) }}
                                        </div>
                                        <TransferExtras :transaction="transaction" />
                                    </div>
                                    <div v-else class="badge badge-outline font-semibold"
                                        :class="[transaction.amount > 0 ? 'badge-success' : 'badge-error']">
                                        {{ transaction.amount > 0 ? '+' : '' }}{{ formatMoney(transaction.amount) }}
                                    </div>
                                </td>
                                <td class="whitespace-nowrap max-sm:max-w-28">
                                    <TypeSegments :transaction="transaction" />
                                </td>
                                <td>
                                    <div v-if="isTransfer(transaction)" class="flex flex-wrap items-center gap-1.5"
                                        :aria-label="'Transfer ' + transferLabel(transaction)">
                                        <template v-for="(tag, index) in transferPair(transaction)" :key="index">
                                            <ArrowLeftRight v-if="index === 1" :size="14" class="text-base-content/50"
                                                aria-hidden="true" />
                                            <div v-if="inReport || !tag.id" class="badge badge-soft badge-info px-1 gap-1">
                                                <span>{{ tag.emoji }}</span><span>{{ tag.title }}</span>
                                            </div>
                                            <button v-else type="button"
                                                class="badge badge-soft badge-info px-1 gap-1 cursor-pointer transition-colors hover:bg-info/25 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-info"
                                                :aria-label="`Open ${tag.title} details`"
                                                @click.stop="openTagDetail(tag, transaction)">
                                                <span>{{ tag.emoji }}</span><span>{{ tag.title }}</span>
                                            </button>
                                        </template>
                                    </div>
                                    <div v-else class="flex flex-wrap gap-2">
                                        <template v-for="tag in transaction.tags" :key="tag.id">
                                            <div v-if="inReport" class="badge badge-soft badge-info px-1 gap-1">
                                                <span>{{ tag.emoji }}</span><span>{{ tag.title }}</span>
                                                <span v-if="splitAmountOf(transaction, tag) != null"
                                                    class="tabular-nums opacity-70">{{ formatMoney(splitAmountOf(transaction, tag)) }}</span>
                                            </div>
                                            <button v-else type="button"
                                                class="badge badge-soft badge-info px-1 gap-1 cursor-pointer transition-colors hover:bg-info/25 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-info"
                                                :aria-label="`Open ${tag.title} details`"
                                                @click.stop="openTagDetail(tag, transaction)">
                                                <span>{{ tag.emoji }}</span><span>{{ tag.title }}</span>
                                                <span v-if="splitAmountOf(transaction, tag) != null"
                                                    class="tabular-nums opacity-70">{{ formatMoney(splitAmountOf(transaction, tag)) }}</span>
                                            </button>
                                        </template>
                                    </div>
                                </td>
                                <td class="max-w-xs">
                                    <span class="line-clamp-2 whitespace-normal break-words">{{ transaction.note || '-' }}</span>
                                </td>
                                <td>
                                    <button v-if="transaction.attachments?.length" type="button"
                                        class="btn btn-ghost btn-xs gap-0.5 px-1 items-center"
                                        :aria-label="'Preview ' + transaction.attachments.length + ' attachments'"
                                        @click="previewAttachments(transaction)">
                                        <template v-for="file in transaction.attachments.slice(0, 2)" :key="file.id">
                                            <FileText v-if="file.mime === 'application/pdf'" :size="14"
                                                aria-hidden="true" />
                                            <ImageIcon v-else :size="14" aria-hidden="true" />
                                        </template>
                                        <span v-if="transaction.attachments.length > 2"
                                            class="inline-flex items-center text-[10px] leading-none translate-y-px opacity-70">
                                            +{{ transaction.attachments.length - 2 }}
                                        </span>
                                    </button>
                                </td>
                                <td class="table-actions-col flex gap-1">
                                    <!-- Quiet until the row is hovered or focused; always shown while a delete runs. -->
                                    <div class="flex gap-1 transition-opacity"
                                        :class="transactionsStore.isLoading == transaction.id ? '' : 'row-actions-quiet'">
                                    <button v-if="transactionsStore.isLoading == transaction.id"
                                        class="btn btn-outline btn-error btn-square btn-sm" disabled>
                                        <span class="loading loading-spinner text-error"></span>
                                    </button>
                                    <button v-else type="button" class="btn btn-outline btn-secondary btn-square btn-sm"
                                        aria-label="Edit" @click="editTransaction(transaction)"
                                        :disabled="transactionsStore.isLoading">
                                        <Pencil :size="20" />
                                    </button>
                                    <DeleteHold :id="transaction.id" :disabled="transactionsStore.isLoading"
                                        :isLoading="transactionsStore.isLoading == transaction.id"
                                        @delete="(id) => transactionsStore.delete(id)" />
                                    </div>
                                </td>
                            </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Totals of exactly what the table lists, plus averages over the same rows. -->
        <section v-if="filteredTransactions.length"
            class="mt-4 grid gap-4 sm:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]"
            aria-label="Totals of the listed transactions">
            <div class="card card-border border-base-300 bg-base-100 min-w-0">
                <div class="card-body p-4 gap-3 min-w-0">
                    <h2 class="text-xs uppercase tracking-wide text-base-content/60">
                        Totals <span class="normal-case tracking-normal">· {{ countLabel }}</span>
                    </h2>

                    <!-- Written addition: income, minus expenses, equals net. -->
                    <div class="grid grid-cols-[1rem_1fr_auto] items-baseline gap-x-2 gap-y-1 tabular-nums">
                        <span class="text-success font-semibold" aria-hidden="true">+</span>
                        <span class="text-sm text-base-content/60">Income</span>
                        <span class="text-right text-success">{{ formatMoney(totals.income) }}</span>
                        <span class="text-error font-semibold" aria-hidden="true">−</span>
                        <span class="text-sm text-base-content/60">Expenses</span>
                        <span class="text-right text-error">{{ formatMoney(Math.abs(totals.expenses)) }}</span>
                        <span class="col-span-3 border-t-2 border-base-content/20"></span>
                        <span class="font-semibold" aria-hidden="true">=</span>
                        <span class="text-sm font-semibold">Net</span>
                        <span class="text-right text-lg font-semibold">{{ signed(totals.net) }}</span>
                    </div>

                    <div v-if="incomeShare !== null" class="flex h-1 overflow-hidden rounded-full bg-base-300"
                        role="img"
                        :aria-label="`Income ${incomeShare}% of the money moved, expenses ${100 - incomeShare}%`">
                        <div class="bg-success/70" :style="{ width: `${incomeShare}%` }"></div>
                        <div class="flex-1 bg-error/70"></div>
                    </div>
                </div>
            </div>

            <div class="card card-border border-base-300 bg-base-100 min-w-0">
                <div class="card-body p-4 gap-3 min-w-0">
                    <h2 class="text-xs uppercase tracking-wide text-base-content/60">Averages</h2>
                    <dl class="grid grid-cols-2 gap-x-4 gap-y-3 tabular-nums">
                        <div>
                            <dt class="text-xs text-base-content/60">Spend per day</dt>
                            <dd class="font-semibold">{{ formatMoney(averages.perDay) }}</dd>
                            <dd class="text-xs text-base-content/50">
                                over {{ averages.days }} {{ averages.days === 1 ? 'day' : 'days' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-base-content/60">Avg expense</dt>
                            <dd class="font-semibold">
                                {{ averages.expense === null ? '—' : formatMoney(averages.expense) }}
                            </dd>
                            <dd class="text-xs text-base-content/50">
                                {{ averages.expenseCount }} {{ averages.expenseCount === 1 ? 'expense' : 'expenses' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-base-content/60">Days with spending</dt>
                            <dd class="font-semibold">{{ averages.spendDays }} / {{ averages.days }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-base-content/60">Busiest day</dt>
                            <dd class="font-semibold">
                                {{ averages.busiest ? formatMoney(averages.busiest.amount) : '—' }}
                            </dd>
                            <dd v-if="averages.busiest" class="text-xs text-base-content/50">
                                {{ formatDate(parseLocalDate(averages.busiest.day)) }}
                            </dd>
                        </div>
                    </dl>
                </div>
            </div>
        </section>

        <TagDetailModal v-if="!inReport" ref="detailModal" :dateRange="dateRange"
            @jump-to-list="emit('jump-to-list')" />
    </template>
</template>

<script setup>
import {
    ArrowLeftRight,
    Bot,
    CalendarDays,
    FileText,
    FileUp,
    Image as ImageIcon,
    Landmark,
    Laptop,
    List,
    Paperclip,
    Pencil,
    Repeat,
    Search,
    Send,
    Split,
    X,
} from '@lucide/vue'

import { computed, inject, ref, watch } from 'vue'
import DeleteHold from '../components/buttons/DeleteHold.vue'
import EmptyState from '../components/EmptyState.vue'
import TagDetailModal from '../components/TagDetailModal.vue'
import TransferExtras from '../components/TransferExtras.vue'
import TypeSegments from '../components/TypeSegments.vue'
import { useAuthStore } from '../services/auth.js'
import { today } from '../services/clock.js'
import { getTransactionSourceLabel, parseLocalDate, toLocalDateStr } from '../services/formatters'
import { goToImport } from '../services/imports.js'
import { feeShare, isSplit, splitAmountOf } from '../services/splits.js'
import { useTransactionsStore } from '../services/transactions'
import { useTransactionTypesStore } from '../services/transactionTypes.js'
import { isTransfer, transferLabel, transferSides } from '../services/transfers.js'
import { typeRows } from '../services/typeFields.js'
import { patchUiState, readUiState } from '../services/uiState.js'

const formatMoney = inject('formatMoney')
const formatDate = inject('formatDate')
const sourceLabel = getTransactionSourceLabel

const sourceIcons = { web: Laptop, telegram: Send, recurring: Repeat, mcp: Bot, monobank: Landmark, import: FileUp }
const sourceIcon = (source) => sourceIcons[source] ?? sourceIcons.web

const transactionsStore = useTransactionsStore()
const typesStore = useTransactionTypesStore()

// Search matches the type name and every field value, not only what the chip shows.
const typeSearchText = (transaction) => {
    if (isTransfer(transaction)) return ('transfer ' + transferLabel(transaction)).toLowerCase()
    const type = typesStore.byId(transaction.transaction_type_id)
    if (!type) return ''
    return [type.name, ...typeRows(type, transaction.data).map((row) => row.value)].join(' ').toLowerCase()
}

// From, then To; a missing side (should not happen) renders as a plain "?" pill.
const transferPair = (transaction) => {
    const { from, to } = transferSides(transaction)
    return [from ?? { title: '?' }, to ?? { title: '?' }]
}

const typeColor = (transaction) => typesStore.byId(transaction?.transaction_type_id)?.color

const props = defineProps({
    dateRange: {
        type: Object,
        required: true,
    },
    dateSelectionType: {
        type: String,
        default: 'month',
    },
})

// App passes the same listeners to every tab; declared so they are not extraneous attrs.
const emit = defineEmits(['jump-to-list', 'jump-to-month'])

// A day picked from a Flow bar (App clears it when the period or tab changes); null = whole period.
const listDay = inject('listDay', ref(null))

const authStore = useAuthStore()
const sortConfig = ref({
    key: 'at',
    direction: 'desc',
})

const searchQuery = ref('')

const applyListUi = () => {
    const saved = readUiState()
    searchQuery.value = saved.search || ''
    sortConfig.value = {
        key: saved.listSortKey === 'amount' ? 'amount' : 'at',
        direction: saved.listSortDirection === 'asc' ? 'asc' : 'desc',
    }
}

applyListUi()
watch(() => authStore.user?.id, applyListUi)

watch(
    [searchQuery, sortConfig],
    () => {
        if (!authStore.isAuthenticated) return

        patchUiState({
            search: searchQuery.value,
            listSortKey: sortConfig.value.key,
            listSortDirection: sortConfig.value.direction,
        })
    },
    { deep: true },
)

const listFiltersActive = computed(() =>
    Boolean(searchQuery.value.trim() || listDay.value || transactionsStore.tagFilterActive),
)

const clearAllFilters = () => {
    searchQuery.value = ''
    listDay.value = null
    transactionsStore.clearTagFilter()
}

const sortBy = (key) => {
    if (sortConfig.value.key === key) {
        sortConfig.value.direction = sortConfig.value.direction === 'asc' ? 'desc' : 'asc'
    } else {
        sortConfig.value.key = key
        sortConfig.value.direction = 'desc'
    }
}

const dateRangeTransactions = computed(() =>
    transactionsStore.filteredByDateRangeAndTags(props.dateRange.currentStart, props.dateRange.currentEnd),
)

// Same day key as the Flow bars (toLocalDateStr of the transaction time).
const dayTransactions = computed(() =>
    listDay.value
        ? dateRangeTransactions.value.filter((transaction) => toLocalDateStr(transaction.at) === listDay.value)
        : dateRangeTransactions.value,
)

const filteredTransactions = computed(() => {
    const query = searchQuery.value.trim().toLowerCase()

    return dayTransactions.value
        .filter(
            (transaction) =>
                !query ||
                transaction.note?.toLowerCase().includes(query) ||
                typeSearchText(transaction).includes(query),
        )
        .sort((a, b) => transactionsStore.sort(a, b, sortConfig.value.key, sortConfig.value.direction))
})

// Totals of exactly what the table lists (period, header tag filter, day, search).
const totals = computed(() => {
    let income = 0
    let expenses = 0

    for (const transaction of filteredTransactions.value) {
        const { amount, kind } = transaction
        // A transfer only moves money between accounts; a fee with a category is an expense.
        if (kind === 'transfer') {
            expenses -= feeShare(transaction)
            continue
        }
        if (amount > 0) income += amount
        else expenses += amount
    }

    const round = (value) => Math.round(value * 100) / 100

    return {
        count: filteredTransactions.value.length,
        income: round(income),
        expenses: round(expenses),
        net: round(income + expenses),
    }
})

const countLabel = computed(() => `${totals.value.count} ${totals.value.count === 1 ? 'transaction' : 'transactions'}`)

// Same sign style as the Amount column: "+" for income, the formatter's minus for expenses.
const signed = (value) => (value > 0 ? '+' : '') + formatMoney(value)

// Income share of all money moved (income + |expenses|), whole percent; null when nothing moved.
const incomeShare = computed(() => {
    const moved = totals.value.income - totals.value.expenses

    return moved > 0 ? Math.round((totals.value.income / moved) * 100) : null
})

// Averages over the days of the period that have started (or the picked day).
const averages = computed(() => {
    const start = props.dateRange.currentStart
    const end = new Date(Math.min(props.dateRange.currentEnd, parseLocalDate(today.value)))
    const days = listDay.value ? 1 : Math.max(1, Math.round((end - start) / 86400000) + 1)
    const byDay = new Map()
    let expenseCount = 0

    for (const transaction of filteredTransactions.value) {
        if (transaction.amount >= 0 || isTransfer(transaction)) continue
        expenseCount += 1
        const day = toLocalDateStr(transaction.at)
        byDay.set(day, (byDay.get(day) ?? 0) - transaction.amount)
    }

    let busiest = null
    for (const [day, amount] of byDay) if (!busiest || amount > busiest.amount) busiest = { day, amount }
    const spend = -totals.value.expenses

    return {
        days,
        perDay: spend / days,
        expense: expenseCount ? spend / expenseCount : null,
        expenseCount,
        spendDays: byDay.size,
        busiest,
    }
})

// Phone list: rows grouped by day, in the order the current sort shows them.
const mobileGroups = computed(() => {
    const groups = []
    const byDay = new Map()

    for (const transaction of filteredTransactions.value) {
        const day = toLocalDateStr(transaction.at)
        let group = byDay.get(day)
        if (!group) {
            group = { day, items: [] }
            byDay.set(day, group)
            groups.push(group)
        }
        group.items.push(transaction)
    }

    for (const group of groups) {
        group.countLabel = group.items.length + ' ' + (group.items.length === 1 ? 'transaction' : 'transactions')
    }

    return groups
})

const mobileTitle = (transaction) =>
    isTransfer(transaction)
        ? transferLabel(transaction)
        : [transaction.tags?.map((tag) => tag.title).join(', '), transaction.note].filter(Boolean).join(', ') ||
          'without tags'

const openAdd = () => transactionsStore.openForm()

// ReportDocument renders this tab for print: tag pills stay plain text there.
const inReport = inject('inReport', false)
const detailModal = ref(null)
// Same modal as the Tags tab; the side follows the transaction sign.
const openTagDetail = (tag, transaction) =>
    detailModal.value?.open(tag.id, transaction.amount >= 0 ? 'income' : 'expenses')

const editTransaction = (transaction) => transactionsStore.openForm(transaction)

const previewAttachments = (transaction) => {
    transactionsStore.openAttachmentPreview(transaction)
}
</script>

<style scoped>
/* Desktop row actions stay out of the way until the row is hovered or a button inside gets focus. */
@media (hover: hover) {
    .row-actions-quiet {
        opacity: 0;
    }

    .group\/row:hover .row-actions-quiet,
    .row-actions-quiet:focus-within {
        opacity: 1;
    }
}
</style>
