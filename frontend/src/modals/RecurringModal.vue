<template>
    <dialog id="recurring_modal" class="modal" aria-labelledby="recurring_modal_title" @close="recurringStore.clearFilter()">
        <div class="modal-box max-w-xl">
            <ModalHeader title-id="recurring_modal_title" :icon="Repeat">
                Recurring
                <template #actions>
                    <button type="button" @click="recurringStore.openForm()" class="btn btn-primary btn-sm">
                        <Plus :size="20" />
                        Add Recurring
                    </button>
                </template>
            </ModalHeader>

            <div v-if="filterType" class="mb-3">
                <button type="button" class="btn btn-sm btn-soft gap-1" :aria-label="`Clear ${filterType.name} filter`"
                    @click="recurringStore.clearFilter()">
                    <span v-if="filterType.emoji">{{ filterType.emoji }}</span>
                    {{ filterType.name }}
                    <span aria-hidden="true">×</span>
                </button>
            </div>

            <EmptyState v-if="!recurringStore.rules.length" :icon="Repeat" title="No recurring transactions yet"
                description="Add rent, salary, or a subscription with Add Recurring above" />

            <EmptyState v-else-if="!recurringStore.visibleRules.length" :icon="Repeat"
                title="No matching recurring" :description="filterType ? `No ${filterType.name} rules` : 'Nothing to show'" />

            <ul v-else class="flex flex-col divide-y divide-base-300">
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
                                <span>Next {{ dateLabel(rule.next_run_at) }}</span>
                            </template>
                            <template v-if="isTransfer(rule)">
                                <span aria-hidden="true">·</span>
                                <span class="inline-flex min-w-0 items-center gap-1" :aria-label="'Transfer ' + transferLabel(rule)">
                                    <ArrowLeftRight :size="12" class="shrink-0" aria-hidden="true" />
                                    <span class="truncate">{{ transferLabel(rule) }}</span>
                                </span>
                            </template>
                            <template v-else>
                                <span v-for="tag in rule.tags" :key="tag.id" class="tooltip" :data-tip="tag.title"
                                    @click.stop>{{ tag.emoji }}</span>
                            </template>
                            <span class="inline-flex" @click.stop>
                                <TypeSegments :transaction="rule" size="xs" />
                            </span>
                        </div>
                    </div>
                    <div v-if="isTransfer(rule)" class="badge badge-outline badge-neutral shrink-0 gap-1">
                        <ArrowLeftRight :size="12" aria-hidden="true" />{{ formatMoney(rule.amount) }}
                    </div>
                    <div v-else class="badge badge-outline shrink-0" :class="rule.amount > 0 ? 'badge-success' : 'badge-error'">
                        {{ rule.amount > 0 ? '+' : '' }}{{ formatMoney(rule.amount) }}
                    </div>
                    <span class="inline-flex" @click.stop>
                        <RecurringMenu :rule="rule" :name="serviceName(rule)" @edit="recurringStore.openForm(rule)" />
                    </span>
                </li>
            </ul>
        </div>
        <form method="dialog" class="modal-backdrop">
            <button>close</button>
        </form>
    </dialog>
</template>

<script setup>
import { ArrowLeftRight, Plus, Repeat } from '@lucide/vue'
import { computed } from 'vue'
import EmptyState from './../components/EmptyState.vue'
import ModalHeader from '../components/ModalHeader.vue'
import RecurringMenu from '../components/RecurringMenu.vue'
import TypeSegments from '../components/TypeSegments.vue'
import { today } from '../services/clock.js'
import { dateFormatMap, formatDate, formatMoney, parseLocalDate, toLocalDateStr } from './../services/formatters.js'
import { serviceName } from './../services/recurringTotals.js'
import { useRecurringTransactionsStore } from './../services/recurringTransactions.js'
import settings from './../services/settings.js'
import { useTransactionTypesStore } from './../services/transactionTypes.js'
import { isTransfer, transferLabel } from './../services/transfers.js'

const recurringStore = useRecurringTransactionsStore()
const typesStore = useTransactionTypesStore()
const filterType = computed(() => {
    if (recurringStore.filterTypeId === 'none') return { name: 'No type', emoji: '' }
    return typesStore.byId(recurringStore.filterTypeId)
})

const frequencyLabel = (frequency) => frequency.charAt(0).toUpperCase() + frequency.slice(1)

// "05 Dec", plus the year when it is not this year ("05 Dec, 2027") unless the format already has one.
const dateLabel = (date) => {
    const text = formatDate(date)
    if (!text || dateFormatMap[settings.dateFormat]?.year) return text

    const year = parseLocalDate(toLocalDateStr(date)).getFullYear()

    return year === Number(today.value.slice(0, 4)) ? text : `${text}, ${year}`
}
</script>
