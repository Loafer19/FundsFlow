<template>
    <EmptyState v-if="!hasAnyData" :icon="CalendarDays" title="No payments yet"
        description="Add a transaction or a recurring rule to see it on the calendar" action-label="Add Transaction"
        @action="openAdd" />

    <template v-else>
        <div class="max-sm:-mx-4 max-sm:px-4 flex gap-2 overflow-x-auto mb-3 pb-1 max-sm:snap-x max-sm:snap-mandatory sm:grid sm:grid-cols-3 sm:gap-3 sm:mx-0 sm:px-0 sm:overflow-visible">
            <StatCard v-for="item in comparison" :key="item.key" compact class="min-w-[10.5rem] shrink-0 max-sm:snap-start"
                :icon="item.key" :label="item.label" :current="item.current" :previous="item.previous"
                :note="item.note" :compare="item.compare" :lower-is-better="item.lowerIsBetter" />
        </div>

        <div class="grid grid-cols-1 gap-3 items-start" data-cal-layout :class="{ 'lg:grid-cols-[1fr_300px]': dateSelectionType !== 'year' }">
            <div class="card card-border border-base-300 bg-base-100 max-lg:scroll-mb-[calc(6rem+env(safe-area-inset-bottom))]">
                <div class="card-body p-3 sm:p-6">
                    <CalendarYearMonths v-if="dateSelectionType === 'year'" :months="yearMonths"
                        @pick="jumpToMonth" />

                    <template v-else>
                        <div class="grid grid-cols-7 gap-0.5 sm:gap-1 mb-1 text-[10px] sm:text-xs font-medium text-base-content/60 text-center">
                            <span v-for="w in weekdayLabels" :key="w.full">
                                <span class="sm:hidden">{{ w.short }}</span>
                                <span class="hidden sm:inline">{{ w.full }}</span>
                            </span>
                        </div>

                        <div class="grid grid-cols-7 gap-0.5 sm:gap-1">
                            <button v-for="cell in gridCells" :key="cell.date" type="button" class="day-cell"
                                :class="{
                                    'opacity-40': !cell.inRange,
                                    'border-primary!': cell.date === selectedDate,
                                    'text-primary font-bold': cell.date === todayStr,
                                }"
                                :aria-label="`${formatDate(cell.date)}, ${cell.items.length} transaction${cell.items.length === 1 ? '' : 's'}`"
                                @click="pickDay(cell)">
                                <span class="text-[11px] sm:text-xs leading-none">{{ cell.day }}</span>

                                <!-- Mobile: colored dots (amounts don't fit ~42px cells) -->
                                <div v-if="cell.items.length" class="flex flex-wrap gap-0.5 mt-auto sm:hidden">
                                    <span v-for="item in cell.items.slice(0, 3)" :key="item.key" class="day-dot"
                                        :class="[item.transfer ? 'bg-base-content/40' : item.amount > 0 ? 'bg-success' : 'bg-error', !item.actual && 'opacity-50']"></span>
                                    <span v-if="cell.items.length > 3"
                                        class="text-[9px] leading-none text-base-content/60">+{{ cell.items.length - 3 }}</span>
                                </div>

                                <!-- sm+: amount badges -->
                                <div class="hidden sm:flex flex-col gap-0.5 mt-auto w-full min-w-0">
                                    <div v-for="item in cell.items.slice(0, 2)" :key="item.key"
                                        class="badge badge-xs w-full justify-start truncate px-1 tabular-nums"
                                        :class="badgeClass(item)">
                                        {{ formatMoney(item.amount) }}
                                    </div>
                                    <div v-if="cell.items.length > 2" class="text-[10px] text-base-content/60">
                                        +{{ cell.items.length - 2 }} more
                                    </div>
                                </div>
                            </button>
                        </div>
                    </template>
                </div>
            </div>

            <div v-if="dateSelectionType !== 'year'" class="flex flex-col gap-3">
                <div ref="dayPanel">
                    <h3 class="font-semibold text-base mb-2">{{ formatDate(selectedDate) }}</h3>

                    <EmptyState v-if="!selectedItems.length" :icon="Inbox" size="sm" title="Nothing this day"
                        description="No transactions or upcoming payments on this date" action-label="Add Transaction"
                        @action="addForSelectedDate" />

                    <div v-else class="flex flex-col gap-2" data-cal-day-list>
                        <div v-for="item in selectedItems" :key="item.key" role="button" tabindex="0"
                            class="card card-border border-base-300 bg-base-100 flex-row items-center gap-2 p-2 pl-3 text-left cursor-pointer hover:border-primary hover:bg-base-200 relative overflow-hidden transition-colors duration-200"
                            :aria-label="itemAriaLabel(item)" @click="openItem(item)"
                            @keydown.enter.prevent="openItem(item)" @keydown.space.prevent="openItem(item)">
                            <span v-if="itemTypeColor(item)"
                                class="absolute inset-y-0 left-0 w-1 rounded-r-full"
                                :style="{ backgroundColor: itemTypeColor(item) }" aria-hidden="true" />
                            <!-- Narrow side panel: identity + amount on top; note, files and transfer fee / FX on a
                                 second line only when there is something to show, so names are not crushed. -->
                            <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                                <div class="flex min-w-0 items-center gap-1.5 text-sm">
                                    <Repeat v-if="!item.actual" :size="12" class="shrink-0 text-base-content/50"
                                        aria-hidden="true" />
                                    <TypeSegments v-if="item.transaction" :transaction="item.transaction" size="xs"
                                        class="shrink min-w-0" />
                                    <span v-if="item.transfer" class="flex min-w-0 items-center gap-1"
                                        :aria-label="'Transfer ' + item.label">
                                        <span class="truncate">{{ item.label.split(' → ')[0] }}</span>
                                        <ArrowLeftRight :size="12" class="shrink-0 text-base-content/50" aria-hidden="true" />
                                        <span class="truncate">{{ item.label.split(' → ')[1] }}</span>
                                    </span>
                                    <template v-else>
                                        <span v-for="tag in item.tags" :key="tag.id" class="tooltip shrink-0"
                                            :data-tip="tagTip(item, tag)">{{ tag.emoji }}</span>
                                        <span v-if="item.note" class="truncate text-base-content/70">{{ item.note }}</span>
                                    </template>
                                </div>
                                <div v-if="hasDayDetails(item)"
                                    class="flex min-w-0 items-center gap-1.5 text-xs text-base-content/60">
                                    <span v-if="dayNoteBelow(item)" class="truncate">{{ item.note }}</span>
                                    <button v-if="item.attachments?.length && item.actual" type="button"
                                        class="btn btn-ghost btn-xs gap-0.5 px-0.5 shrink-0 h-5 min-h-0 items-center"
                                        :aria-label="'Preview ' + item.attachments.length + ' attachments'"
                                        @click.stop="previewAttachments(item.transaction)">
                                        <template v-for="file in item.attachments.slice(0, 2)" :key="file.id">
                                            <FileText v-if="file.mime === 'application/pdf'" :size="12"
                                                aria-hidden="true" />
                                            <ImageIcon v-else :size="12" aria-hidden="true" />
                                        </template>
                                        <span v-if="item.attachments.length > 2"
                                            class="inline-flex items-center text-[10px] leading-none translate-y-px opacity-70">
                                            +{{ item.attachments.length - 2 }}
                                        </span>
                                    </button>
                                    <TransferExtras v-if="item.transfer && item.transaction" :transaction="item.transaction"
                                        class="ml-auto shrink-0 justify-end" />
                                </div>
                            </div>
                            <div class="badge shrink-0 self-start tabular-nums" :class="badgeClass(item)">
                                {{ signedMoney(item) }}
                            </div>
                        </div>

                        <button type="button"
                            class="card border-2 border-dashed border-base-300 flex-row items-center justify-center gap-1 p-2 report-hide text-base-content/60 cursor-pointer hover:border-primary hover:text-primary"
                            @click="addForSelectedDate">
                            <Plus :size="16" />
                            <span class="text-xs">Add</span>
                        </button>
                    </div>
                </div>

                <div v-if="upcomingAll.length">
                    <h3 class="font-semibold text-base mb-2">Upcoming</h3>

                    <div class="flex flex-col gap-2">
                        <button v-for="item in upcoming" :key="item.key" type="button"
                            class="card card-border border-base-300 bg-base-100 flex-row items-center gap-2 p-2 text-left cursor-pointer hover:border-primary hover:bg-base-200"
                            :aria-label="itemAriaLabel(item)" @click="openItem(item)">
                            <div class="radial-progress shrink-0 text-[10px]" :class="ringClass(item)"
                                :style="{ '--value': ringValue(item), '--size': '2.5rem', '--thickness': '3px' }">
                                {{ item.daysAway === 0 ? 'now' : item.daysAway + 'd' }}
                            </div>
                            <!-- Narrow side panel: title on top, date (and tag names) on a second line, no type chips. -->
                            <div class="flex-1 min-w-0 flex flex-col gap-0.5 text-sm">
                                <div class="flex min-w-0 items-center gap-1">
                                    <span v-if="item.transfer" class="flex min-w-0 flex-1 items-center gap-1"
                                        :aria-label="'Transfer ' + item.label">
                                        <span class="truncate">{{ item.label.split(' → ')[0] }}</span>
                                        <ArrowLeftRight :size="12" class="shrink-0 text-base-content/50" aria-hidden="true" />
                                        <span class="truncate">{{ item.label.split(' → ')[1] }}</span>
                                    </span>
                                    <span v-else class="min-w-0 flex-1 truncate font-medium">
                                        <span v-for="tag in item.tags" :key="tag.id" class="mr-0.5" aria-hidden="true">{{ tag.emoji }}</span>{{ item.note || upcomingTagsLabel(item) || 'Upcoming' }}
                                    </span>
                                </div>
                                <div class="flex min-w-0 items-center gap-1 text-xs text-base-content/60">
                                    <span class="shrink-0">{{ formatDate(item.date) }}</span>
                                    <template v-if="item.transfer ? item.note : item.note && upcomingTagsLabel(item)">
                                        <span aria-hidden="true">·</span>
                                        <span class="truncate">{{ item.transfer ? item.note : upcomingTagsLabel(item) }}</span>
                                    </template>
                                </div>
                            </div>
                            <div class="badge badge-outline shrink-0 tabular-nums"
                                :class="item.transfer ? TRANSFER_AMOUNT_CLASS : item.amount > 0 ? 'badge-success' : 'badge-error'">
                                {{ signedMoney(item) }}
                            </div>
                        </button>

                        <button v-if="upcomingAll.length > UPCOMING_LIMIT" type="button"
                            class="btn btn-ghost btn-sm w-full report-hide" @click="showAllUpcoming = !showAllUpcoming">
                            {{ showAllUpcoming ? 'Show less' : `Show all ${upcomingAll.length}` }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </template>
</template>

<script setup>
import { ArrowLeftRight, CalendarDays, FileText, Image as ImageIcon, Inbox, Plus, Repeat } from '@lucide/vue'
import { computed, inject, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import CalendarYearMonths from '../components/CalendarYearMonths.vue'
import EmptyState from '../components/EmptyState.vue'
import StatCard from '../components/StatCard.vue'
import TransferExtras from '../components/TransferExtras.vue'
import TypeSegments from '../components/TypeSegments.vue'
import { formatDate, formatMoney, nowDateStr, parseLocalDate, toLocalDateStr } from '../services/formatters.js'
import { showModal } from '../services/modal.js'
import { projectOccurrences } from '../services/recurringSchedule.js'
import { useRecurringTransactionsStore } from '../services/recurringTransactions.js'
import { feeShare, splitAmountOf, transferFee, transferReceived } from '../services/splits.js'
import { useTransactionsStore } from '../services/transactions.js'
import { useTransactionTypesStore } from '../services/transactionTypes.js'
import { isTransfer, TRANSFER_AMOUNT_CLASS, transferLabel } from '../services/transfers.js'

const transactionsStore = useTransactionsStore()
const recurringStore = useRecurringTransactionsStore()
const typesStore = useTransactionTypesStore()
// A split transaction's tag shows its part: "Groceries · 700".
const tagTip = (item, tag) => {
    const part = item.transaction ? splitAmountOf(item.transaction, tag) : null
    return part == null ? tag.title : `${tag.title} · ${formatMoney(part)}`
}
const transferInfo = (row) => (isTransfer(row) ? { transfer: true, label: transferLabel(row) } : { transfer: false })
// Upcoming side panel: tag names for the second line (or the title when there is no note).
const upcomingTagsLabel = (item) =>
    (item.tags ?? [])
        .map((tag) => tag.title)
        .filter(Boolean)
        .join(', ')

const itemTypeColor = (item) => typesStore.byId(item.transaction?.transaction_type_id)?.color

const props = defineProps({
    dateRange: {
        type: Object,
        required: true,
    },
    dateSelectionType: {
        type: String,
        required: true,
    },
})

// App passes the same props and listeners to every tab; this one renders a fragment and uses only some
defineOptions({ inheritAttrs: false })
const emit = defineEmits(['jump-to-month'])

const weekdayLabels = [
    { short: 'M', full: 'Mon' },
    { short: 'T', full: 'Tue' },
    { short: 'W', full: 'Wed' },
    { short: 'T', full: 'Thu' },
    { short: 'F', full: 'Fri' },
    { short: 'S', full: 'Sat' },
    { short: 'S', full: 'Sun' },
]
const todayStr = computed(() => nowDateStr())
const selectedDate = ref(nowDateStr())
const dayPanel = ref(null)

// The selected day is shared with App so Month <-> Week keeps it (see setDateSelectionType).
const calendarDay = inject('calendarDay', ref(null))
watch(selectedDate, (date) => (calendarDay.value = date), { immediate: true })
onBeforeUnmount(() => (calendarDay.value = null))

const hasAnyData = computed(() => transactionsStore.transactions.length > 0 || recurringStore.rules.length > 0)

const openAdd = () => transactionsStore.openForm()

const previewAttachments = (transaction) => {
    transactionsStore.openAttachmentPreview(transaction)
}

// Below lg the day list sits under the whole grid: after a tap, scroll just enough to show its first rows above the dock.
const revealDay = async () => {
    if (!window.matchMedia('(max-width: 1023px)').matches) return

    await nextTick()
    const panel = dayPanel.value
    if (!panel) return

    const dockTop = document.querySelector('nav.dock')?.getBoundingClientRect().top ?? window.innerHeight
    const rect = panel.getBoundingClientRect()
    const overflow = rect.top + Math.min(rect.height, 150) - (dockTop - 8)
    if (overflow > 0) window.scrollBy({ top: overflow, behavior: 'smooth' })
}

const pickDay = (cell) => {
    selectedDate.value = cell.date
    // A dimmed day of the neighbouring month opens that month (the selected day carries over).
    if (!cell.inRange && props.dateSelectionType === 'month') emit('jump-to-month', parseLocalDate(cell.date))
    revealDay()
}

const addForSelectedDate = () => {
    transactionsStore.openForm(null, { at: selectedDate.value })
}

const itemsInRange = (start, end) => {
    const actual = transactionsStore.filteredByDateRangeAndTags(start, end).map((t) => ({
        key: 'txn-' + t.id,
        date: toLocalDateStr(t.at),
        actual: true,
        amount: t.amount,
        note: t.note,
        tags: t.tags,
        attachments: t.attachments ?? [],
        transaction: t,
        ...transferInfo(t),
    }))

    const projected = recurringStore.rules
        .flatMap((rule) =>
            projectOccurrences(rule, start, end).map((date) => ({
                key: 'rule-' + rule.id + '-' + date,
                date,
                actual: false,
                amount: rule.amount,
                note: rule.note,
                tags: rule.tags,
                rule,
                ...transferInfo(rule),
            })),
        )
        .filter((item) => transactionsStore.matchesTagFilter(item))

    return [...actual, ...projected]
}

const groupByDate = (items) => {
    const map = new Map()

    for (const item of items) {
        const list = map.get(item.date) ?? []
        list.push(item)
        map.set(item.date, list)
    }

    return map
}

const gridRange = computed(() => {
    const start = new Date(props.dateRange.currentStart)
    const end = new Date(props.dateRange.currentEnd)

    if (props.dateSelectionType === 'week') return { start, end }

    const startDay = start.getDay()
    const daysFromMonday = startDay === 0 ? 6 : startDay - 1
    const gridStart = new Date(start)
    gridStart.setDate(gridStart.getDate() - daysFromMonday)

    const endDay = end.getDay()
    const daysToSunday = endDay === 0 ? 0 : 7 - endDay
    const gridEnd = new Date(end)
    gridEnd.setDate(gridEnd.getDate() + daysToSunday)

    return { start: gridStart, end: gridEnd }
})

const gridCells = computed(() => {
    if (props.dateSelectionType === 'year') return []

    const { start, end } = gridRange.value
    const monthStart = new Date(props.dateRange.currentStart)
    const monthEnd = new Date(props.dateRange.currentEnd)
    const items = groupByDate(itemsInRange(start, end))

    const cells = []
    const cursor = new Date(start)

    while (cursor <= end) {
        const date = toLocalDateStr(cursor)

        cells.push({
            date,
            day: cursor.getDate(),
            inRange: cursor >= monthStart && cursor <= monthEnd,
            items: items.get(date) ?? [],
        })

        cursor.setDate(cursor.getDate() + 1)
    }

    return cells
})

// Transfers (actual rows or recurring rules) only move money between accounts: not income, not expense
// (a transfer fee with a category is an expense).
const sumPeriodTotals = (all) => {
    const items = all.filter((i) => !i.transfer && i.kind !== 'transfer')
    const fees = all.reduce((sum, i) => sum + feeShare(i.transaction ?? i), 0)
    const income = items.filter((i) => i.amount > 0).reduce((sum, i) => sum + i.amount, 0)
    const expense = items.filter((i) => i.amount < 0).reduce((sum, i) => sum + Math.abs(i.amount), 0) + fees

    return { income, expense, total: income - expense }
}

const periodItems = computed(() => itemsInRange(props.dateRange.currentStart, props.dateRange.currentEnd))

const factTotals = computed(() => sumPeriodTotals(periodItems.value.filter((i) => i.actual)))

const forecastTotals = computed(() => sumPeriodTotals(periodItems.value.filter((i) => !i.actual)))

const hasForecast = computed(() => forecastTotals.value.income !== 0 || forecastTotals.value.expense !== 0)

// Same cards as Flow (actual transactions vs the previous period); scheduled recurring payments
// still in this period are shown as a forecast note next to the value.
const previousTotals = computed(() =>
    sumPeriodTotals(
        transactionsStore.filteredByDateRangeAndTags(props.dateRange.previousStart, props.dateRange.previousEnd),
    ),
)

const forecastNote = (value) => (value ? `Forecast ${formatMoney(value)}` : '')

// "vs previous" only when the previous period has data, and not for a metric that is 0 in both.
const hasPrevious = computed(
    () =>
        transactionsStore.filteredByDateRangeAndTags(props.dateRange.previousStart, props.dateRange.previousEnd)
            .length > 0,
)
const comparable = (current, previous) => hasPrevious.value && !(current === 0 && previous === 0)

const comparison = computed(() => {
    const cur = factTotals.value
    const prev = previousTotals.value
    const fc = forecastTotals.value

    return [
        {
            key: 'income',
            label: 'Income',
            current: cur.income,
            previous: prev.income,
            compare: comparable(cur.income, prev.income),
            note: forecastNote(fc.income),
        },
        {
            key: 'expenses',
            label: 'Expenses',
            current: cur.expense,
            previous: prev.expense,
            compare: comparable(cur.expense, prev.expense),
            note: forecastNote(fc.expense),
            lowerIsBetter: true,
        },
        {
            key: 'net',
            label: 'Net',
            current: cur.total,
            previous: prev.total,
            compare: comparable(cur.total, prev.total),
            note: hasForecast.value ? forecastNote(fc.total) : '',
        },
    ]
})

const selectedItems = computed(() => {
    const date = parseLocalDate(selectedDate.value)

    return itemsInRange(date, date)
})

const UPCOMING_LIMIT = 8
const showAllUpcoming = ref(false)

const upcomingAll = computed(() => {
    const start = new Date()
    const end = new Date()
    end.setDate(end.getDate() + 30)

    return recurringStore.rules
        .flatMap((rule) =>
            projectOccurrences(rule, start, end).map((date) => ({
                key: 'rule-' + rule.id + '-' + date,
                date,
                daysAway: Math.round((parseLocalDate(date) - parseLocalDate(todayStr.value)) / 86400000),

                amount: rule.amount,
                note: rule.note,
                tags: rule.tags,
                rule,
                ...transferInfo(rule),
            })),
        )
        .filter((item) => transactionsStore.matchesTagFilter(item))
        .sort((a, b) => (a.date < b.date ? -1 : a.date > b.date ? 1 : 0))
})

const upcoming = computed(() =>
    showAllUpcoming.value ? upcomingAll.value : upcomingAll.value.slice(0, UPCOMING_LIMIT),
)

const ringValue = (item) => Math.max(0, 100 - (item.daysAway / 30) * 100)
const ringClass = (item) => (item.transfer ? 'text-base-content/60' : item.amount > 0 ? 'text-success' : 'text-error')

const yearMonths = computed(() => {
    if (props.dateSelectionType !== 'year') return []

    const year = new Date(props.dateRange.currentStart).getFullYear()
    const today = parseLocalDate(todayStr.value)
    const sum = (items, sign) =>
        items.filter((i) => !i.transfer && Math.sign(i.amount) === sign).reduce((s, i) => s + Math.abs(i.amount), 0)

    return Array.from({ length: 12 }, (_, month) => {
        const start = new Date(year, month, 1)
        const end = new Date(year, month + 1, 0)
        const items = itemsInRange(start, end)
        const actual = items.filter((i) => i.actual)
        const upcoming = items.filter((i) => !i.actual)

        return {
            month,
            start,
            income: sum(actual, 1),
            expense: sum(actual, -1),
            upcomingIncome: sum(upcoming, 1),
            upcomingExpense: sum(upcoming, -1),
            upcomingCount: upcoming.length,
            isCurrent: year === today.getFullYear() && month === today.getMonth(),
            isFuture: start > today,
        }
    })
})

const itemAriaLabel = (item) => {
    const amount = signedMoney(item)
    const detail =
        (item.transfer ? `Transfer ${item.label}` : '') ||
        item.note?.trim() ||
        item.tags
            ?.map((tag) => tag.title)
            .filter(Boolean)
            .join(', ')
    const files = item.attachments?.length
        ? `, ${item.attachments.length} attachment${item.attachments.length === 1 ? '' : 's'}`
        : ''

    return (detail ? `${amount}, ${detail}` : amount) + files
}

const jumpToMonth = (m) => emit('jump-to-month', m.start)

// Selected-day card, second line: only a transfer's note goes below (its accounts are the identity);
// standard transactions keep tag emojis + note on the top line and stay single-line unless they have files.
const dayNoteBelow = (item) => Boolean(item.note) && Boolean(item.transfer)
const hasDayDetails = (item) =>
    dayNoteBelow(item) ||
    Boolean(item.attachments?.length && item.actual) ||
    Boolean(item.transfer && item.transaction && (transferFee(item.transaction) > 0 || hasExchange(item.transaction)))
const hasExchange = (transaction) =>
    Math.abs(transferReceived(transaction) - Math.abs(Number(transaction.amount) || 0)) >= 0.005

const badgeClass = (item) => [
    item.actual ? 'badge-outline' : 'badge-dash',
    item.transfer ? TRANSFER_AMOUNT_CLASS : item.amount > 0 ? 'badge-success' : 'badge-error',
]

// Transfers are neutral: no sign.
const signedMoney = (item) => (item.transfer ? '' : item.amount > 0 ? '+' : '') + formatMoney(item.amount)

const openItem = (item) => {
    if (item.transaction) {
        transactionsStore.openForm(item.transaction)
    } else if (item.rule) {
        recurringStore.openForm(item.rule)
    }
}

// New period: keep the selected day when it is inside (Month <-> Week, a tapped neighbouring-month day),
// else today, else the first day that has something, else the first day.
watch(
    () => [props.dateRange.currentStart, props.dateSelectionType],
    () => {
        const startDate = new Date(props.dateRange.currentStart)
        const endDate = new Date(props.dateRange.currentEnd)
        const start = toLocalDateStr(startDate)
        const inPeriod = (date) => date >= start && date <= toLocalDateStr(endDate)

        if (inPeriod(selectedDate.value)) return
        if (inPeriod(todayStr.value)) {
            selectedDate.value = todayStr.value
            return
        }

        const first =
            props.dateSelectionType === 'year'
                ? null
                : itemsInRange(startDate, endDate)
                      .map((i) => i.date)
                      .sort()[0]
        selectedDate.value = first ?? start
    },
    { immediate: true },
)
</script>

<style scoped>
.day-cell {
    border: var(--border) solid var(--color-base-300);
    border-radius: var(--radius-field);
    min-height: 2.75rem;
    padding: 0.25rem;
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    text-align: left;
    min-width: 0;
    overflow: hidden;
}

@media (min-width: 640px) {
    .day-cell {
        min-height: 5rem;
        padding: 0.375rem;
    }
}

.day-cell:hover {
    border-color: var(--color-primary);
    background-color: var(--color-base-200);
}

.day-dot {
    width: 0.375rem;
    height: 0.375rem;
    border-radius: 999px;
    flex-shrink: 0;
}
</style>
