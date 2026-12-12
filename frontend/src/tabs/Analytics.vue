<template>
    <EmptyState v-if="!hasPeriodData" :icon="Presentation" title="No data for this period"
        description="Nothing in this period. Add a transaction or change the range."
        action-label="Add Transaction" @action="openAdd" />

    <div v-else class="flex flex-col gap-3 w-full min-w-0">
        <div class="grid grid-cols-2 md:grid-cols-3 gap-3 min-w-0">
            <StatCard v-for="card in statCards" :key="card.key" :icon="card.key" v-bind="card" />
        </div>

        <!-- The app: built-in widgets and own cards in one grid the user arranges. -->
        <MyCards v-if="!inReport" :from="range.start" :to="range.end" />

        <!-- Reports keep the fixed default layout (no own cards). -->
        <template v-else>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3 min-w-0">
                <ForecastCard v-if="available.forecast" :class="{ 'md:col-span-2': !available.insights }" />
                <InsightsCard v-if="available.insights" :class="{ 'md:col-span-2': !available.forecast }" />
                <TopTagsCard v-if="available.top_spending_tags" />
                <LargestExpensesCard v-if="available.largest_expenses"
                    :class="{ 'md:col-span-2': !available.top_spending_tags }" />
            </div>
            <BalancesCard v-if="available.account_balances" />
        </template>
    </div>
</template>

<script setup>
import { Presentation } from '@lucide/vue'
import { inject, provide } from 'vue'
import BalancesCard from '../components/analytics/BalancesCard.vue'
import ForecastCard from '../components/analytics/ForecastCard.vue'
import InsightsCard from '../components/analytics/InsightsCard.vue'
import LargestExpensesCard from '../components/analytics/LargestExpensesCard.vue'
import TopTagsCard from '../components/analytics/TopTagsCard.vue'
import { ANALYTICS, useAnalytics } from '../components/analytics/useAnalytics.js'
import MyCards from '../components/dashboard/MyCards.vue'
import EmptyState from '../components/EmptyState.vue'
import StatCard from '../components/StatCard.vue'
import { useTransactionsStore } from '../services/transactions.js'

const props = defineProps({
    dateRange: {
        type: Object,
        required: true,
    },
})

const emit = defineEmits(['jump-to-list'])

const transactionsStore = useTransactionsStore()
// Provided by ReportDocument: controls are hidden (.report-hide), Balances Per Tag is always expanded and
// lists only the filtered tags with a non-zero balance (the app tab is unchanged).
const inReport = inject('inReport', false)
const openAdd = () => transactionsStore.openForm()

// Every number on this tab, computed once; the cards (built-in widgets, report layout) inject it.
const analytics = useAnalytics(props, { inReport, onJumpToList: () => emit('jump-to-list') })
provide(ANALYTICS, analytics)
const { range, hasPeriodData, statCards, available } = analytics
</script>
