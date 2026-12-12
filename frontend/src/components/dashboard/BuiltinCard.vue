<template>
    <component :is="COMPONENTS[card.kind]" class="dash-card"
        :class="{ 'opacity-60 ring-2 ring-primary/50 shadow-lg': dragging }">
        <template #handle>
            <button type="button"
                class="btn btn-ghost btn-xs btn-square -ml-1.5 shrink-0 cursor-grab active:cursor-grabbing touch-none report-hide text-base-content/40 tooltip tooltip-right font-normal"
                data-tip="Drag to reorder" aria-label="Drag to reorder" @pointerdown="$emit('drag-start', $event)">
                <GripVertical :size="16" />
            </button>
        </template>
        <template #menu>
            <PopoverMenu v-model="menuOpen" :label="`${label} menu`" panel-class="w-48 p-2" root-class="inline-flex shrink-0 report-hide font-normal">
                <template #trigger="{ toggle }">
                    <button type="button" class="btn btn-ghost btn-xs btn-square -mr-1.5" :aria-label="`${label} menu`"
                        :aria-expanded="menuOpen" @click="toggle">
                        <EllipsisVertical :size="16" />
                    </button>
                </template>
                <div class="px-1 pb-1 text-xs uppercase tracking-wide text-base-content/60">Size</div>
                <div class="join w-full mb-2" role="radiogroup" aria-label="Card size">
                    <button v-for="option in SIZES" :key="option.value" type="button" role="radio"
                        class="join-item btn btn-sm flex-1 tooltip tooltip-bottom"
                        :class="card.size === option.value ? 'btn-primary' : 'btn-ghost border-base-300'"
                        :data-tip="option.tip" :aria-checked="card.size === option.value"
                        @click="$emit('resize', option.value)">
                        {{ option.value }}
                    </button>
                </div>
                <ul class="menu menu-sm p-0 w-full">
                    <li>
                        <button type="button" class="text-error" @click="remove">
                            <EyeOff :size="14" /> Remove
                        </button>
                    </li>
                </ul>
            </PopoverMenu>
        </template>
    </component>
</template>

<script setup>
import { EllipsisVertical, EyeOff, GripVertical } from '@lucide/vue'
import { computed, ref } from 'vue'
import BalancesCard from '../analytics/BalancesCard.vue'
import { builtinMeta } from '../analytics/builtins.js'
import ForecastCard from '../analytics/ForecastCard.vue'
import InsightsCard from '../analytics/InsightsCard.vue'
import LargestExpensesCard from '../analytics/LargestExpensesCard.vue'
import RecurringCard from '../analytics/RecurringCard.vue'
import TopTagsCard from '../analytics/TopTagsCard.vue'
import PopoverMenu from '../PopoverMenu.vue'

// A built-in Analytics widget inside My cards: the widget itself plus the drag handle and the ⋮ menu
// (size, remove; it comes back from Add card).
const COMPONENTS = {
    forecast: ForecastCard,
    insights: InsightsCard,
    top_spending_tags: TopTagsCard,
    recurring: RecurringCard,
    largest_expenses: LargestExpensesCard,
    account_balances: BalancesCard,
}

const SIZES = [
    { value: 'S', tip: 'Small · 1 column' },
    { value: 'M', tip: 'Medium · 2 columns' },
    { value: 'L', tip: 'Large · full width' },
]

const props = defineProps({
    card: { type: Object, required: true },
    dragging: { type: Boolean, default: false },
})

const emit = defineEmits(['drag-start', 'resize', 'remove'])

const menuOpen = ref(false)
const label = computed(() => builtinMeta(props.card.kind)?.label ?? 'Card')

const remove = () => {
    menuOpen.value = false
    emit('remove')
}
</script>

<style scoped>
.dash-card {
    transition:
        opacity 0.2s,
        box-shadow 0.2s,
        transform 0.2s;
}
</style>
