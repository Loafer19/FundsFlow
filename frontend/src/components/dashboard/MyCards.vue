<template>
    <section class="flex flex-col gap-2 min-w-0" aria-labelledby="my-cards-title">
        <div class="flex items-center gap-2 min-w-0">
            <h2 id="my-cards-title" class="card-title text-base sm:text-lg min-w-0">
                <LayoutGrid :size="22" class="text-primary shrink-0" />
                My cards
                <span class="tooltip tooltip-bottom before:max-w-52 sm:before:max-w-64 font-normal text-sm"
                    data-tip="Built-in widgets, your own cards and metric trackers. Numbers follow the date range above. Drag the handle to reorder; ⋮ resizes or removes a card, Add card brings it back.">
                    <Info :size="16" class="opacity-60" />
                </span>
            </h2>
            <div class="ml-auto flex items-center gap-1 shrink-0">
                <button v-if="store.customized" type="button"
                    class="btn btn-ghost btn-sm font-normal text-base-content/60 tooltip tooltip-bottom"
                    data-tip="Built-in widgets back to their default places and sizes. Your own cards stay."
                    :disabled="store.isSaving" @click="resetCards">
                    <RotateCcw :size="14" /> <span class="max-sm:hidden">Reset to defaults</span>
                    <span class="sm:hidden">Reset</span>
                </button>
                <button type="button" class="btn btn-ghost btn-sm" :disabled="!store.loaded" @click="store.openEditor()">
                    <Plus :size="16" /> Add card
                </button>
            </div>
        </div>

        <div v-if="!shown.length && store.loaded"
            class="rounded-box border border-dashed border-base-300 p-4 flex flex-col gap-3 min-w-0">
            <p class="text-sm text-base-content/70">
                Pin the numbers you check often: a stat, a chart over time or a pie, with your own filters.
            </p>
            <div class="flex flex-wrap gap-2">
                <button v-for="idea in suggestions" :key="idea.key" type="button"
                    class="btn btn-sm btn-soft btn-primary tooltip tooltip-bottom" :data-tip="idea.hint"
                    @click="store.openEditor(null, idea)">
                    <component :is="KIND_ICONS[idea.kind]" :size="14" /> {{ idea.label }}
                </button>
                <button type="button" class="btn btn-sm btn-ghost" @click="store.openEditor()">
                    <Plus :size="14" /> Add card
                </button>
            </div>
        </div>

        <TransitionGroup v-else tag="div" move-class="dash-move"
            class="grid grid-cols-2 lg:grid-cols-4 gap-3 min-w-0"
            :class="{ 'select-none': dragKey !== null }">
            <div v-for="card in shown" :key="card.key" :data-card-key="card.key" class="min-w-0" :class="span(card)">
                <BuiltinCard v-if="card.builtin" :card="card" :dragging="dragKey === card.key"
                    @drag-start="startDrag(card, $event)" @resize="resize(card, $event)" @remove="remove(card)" />
                <MetricTrackerCard v-else-if="card.kind === 'metric_tracker'" :card="card" :dragging="dragKey === card.key"
                    @drag-start="startDrag(card, $event)" @resize="resize(card, $event)" />
                <DashboardCard v-else :card="card" :dragging="dragKey === card.key"
                    @drag-start="startDrag(card, $event)" @resize="resize(card, $event)"
                    @edit="store.openEditor(card)" @delete="remove(card)" />
            </div>
        </TransitionGroup>

        <CardEditorModal v-if="store.editorOpen" />
        <MetricTrackerDrawer v-if="trackersStore.drawerId != null" :key="trackersStore.drawerId" />
    </section>
</template>

<script setup>
import { ChartLine, ChartPie, Hash, Info, LayoutGrid, Plus, RotateCcw } from '@lucide/vue'
import { computed, defineAsyncComponent, inject, onBeforeUnmount, ref, watch } from 'vue'
import { askConfirm } from '../../services/confirmDialog.js'
import { useDashboardCardsStore } from '../../services/dashboardCards.js'
import { useMetricTrackersStore } from '../../services/metricTrackers.js'
import { useTransactionsStore } from '../../services/transactions.js'
import { useTransactionTypesStore } from '../../services/transactionTypes.js'
import { ANALYTICS } from '../analytics/useAnalytics.js'
import BuiltinCard from './BuiltinCard.vue'
import DashboardCard from './DashboardCard.vue'
import MetricTrackerCard from './MetricTrackerCard.vue'
import { cardSuggestions } from './suggestions.js'

const CardEditorModal = defineAsyncComponent(() => import('./CardEditorModal.vue'))
const MetricTrackerDrawer = defineAsyncComponent(() => import('./MetricTrackerDrawer.vue'))

const props = defineProps({
    from: { type: String, required: true },
    to: { type: String, required: true },
})

// S = 1 column, M = 2, L = full row (4 on desktop). On phones (2 columns) M and L are full width.
const SPAN = { S: 'col-span-1', M: 'col-span-2', L: 'col-span-2 lg:col-span-4' }
// Wide content does not fit half a phone screen: a list of every number field, or a built-in widget
// set to S, is full width there and S from sm up.
const span = (card) =>
    card.size === 'S' &&
    (card.builtin || card.kind === 'metric_tracker' || (card.kind === 'stat' && card.config?.metric === 'fields'))
        ? 'col-span-2 sm:col-span-1'
        : (SPAN[card.size] ?? SPAN.M)
const KIND_ICONS = { stat: Hash, chart: ChartLine, pie: ChartPie }

const store = useDashboardCardsStore()
const trackersStore = useMetricTrackersStore()
const typesStore = useTransactionTypesStore()
const transactionsStore = useTransactionsStore()
// Which built-in widgets have something to show for this range (Forecast only in a running period…).
const { available } = inject(ANALYTICS)

const suggestions = computed(() => cardSuggestions(typesStore.types))

watch(
    () => [props.from, props.to],
    ([from, to]) => store.load({ from, to }),
    { immediate: true },
)

// A transaction added, edited or deleted (here or by the assistant) changes the numbers: reload quietly.
let reloadTimer = null
watch(
    () => transactionsStore.transactions,
    () => {
        clearTimeout(reloadTimer)
        reloadTimer = setTimeout(() => store.load(), 400)
    },
    { deep: 1 },
)

const resize = (card, size) => {
    if (store.loaded) store.setSize(card, size)
}

const remove = (card) => {
    if (store.loaded) store.remove(card)
}

const resetCards = async () => {
    const ok = await askConfirm({
        title: 'Reset cards?',
        message:
            'Forecast, Insights and the other built-in widgets go back to their default places and sizes. Your own cards stay.',
        actionLabel: 'Reset',
    })
    if (ok) store.reset()
}

// Reorder: a plain pointer drag on the card's handle. While dragging, the dragged card moves to the
// slot under the pointer (other cards slide in 0.2s); the new order is saved on release. The order
// covers every card, also a built-in that has nothing to show for this range, so it keeps its place.
const dragKey = ref(null)
const order = ref(null)
let startKeys = []

const ordered = computed(() => {
    if (!order.value) return store.display
    const byKey = new Map(store.display.map((c) => [c.key, c]))
    return order.value.map((key) => byKey.get(key)).filter(Boolean)
})
const shown = computed(() => ordered.value.filter((card) => !card.builtin || available.value[card.kind]))

const onMove = (event) => {
    if (dragKey.value === null) return
    event.preventDefault()
    const edge = 56
    if (event.clientY < edge) window.scrollBy(0, -14)
    else if (event.clientY > window.innerHeight - edge) window.scrollBy(0, 14)

    const target = document.elementFromPoint(event.clientX, event.clientY)?.closest('[data-card-key]')
    const overKey = target?.dataset.cardKey ?? null
    if (overKey === null || overKey === dragKey.value) return

    const keys = order.value.slice()
    const from = keys.indexOf(dragKey.value)
    const to = keys.indexOf(overKey)
    if (from === -1 || to === -1) return
    keys.splice(from, 1)
    keys.splice(to, 0, dragKey.value)
    order.value = keys
}

const stopListening = () => {
    window.removeEventListener('pointermove', onMove)
    window.removeEventListener('pointerup', endDrag)
    window.removeEventListener('pointercancel', endDrag)
}

const endDrag = () => {
    stopListening()
    const keys = order.value
    dragKey.value = null
    order.value = null
    if (keys && keys.join() !== startKeys.join()) store.reorder(keys)
}

const startDrag = (card, event) => {
    if (event.button !== 0 || !store.loaded || shown.value.length < 2) return
    event.preventDefault()
    startKeys = store.cards.map((c) => c.key)
    order.value = startKeys.slice()
    dragKey.value = card.key
    window.addEventListener('pointermove', onMove, { passive: false })
    window.addEventListener('pointerup', endDrag)
    window.addEventListener('pointercancel', endDrag)
}

onBeforeUnmount(() => {
    stopListening()
    clearTimeout(reloadTimer)
})
</script>

<style scoped>
.dash-move {
    transition: transform 0.2s ease;
}
</style>
