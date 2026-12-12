<template>
    <!-- Runway: months of spending to cover, measured over a lookback window, on picked accounts. -->
    <template v-if="kind === 'runway'">
        <label :for="ids.months" class="mb-1.5 text-xs font-semibold block">Target, months of expenses</label>
        <div class="flex items-center gap-2 mb-4">
            <input :id="ids.months" v-model.number="form.target_months" type="number" inputmode="decimal" min="0.5"
                max="120" step="0.5" class="input w-28 tabular-nums" aria-label="Target months" required />
            <div class="flex flex-wrap gap-1.5">
                <button v-for="n in [3, 6, 12]" :key="n" type="button" class="btn btn-sm"
                    :class="Number(form.target_months) === n ? 'btn-primary' : 'btn-soft'" @click="form.target_months = n">
                    {{ n }} mo
                </button>
            </div>
        </div>

        <div class="mb-1.5 text-xs font-semibold">Average spending over</div>
        <SegmentedControl v-model="form.lookback_months" block size="sm" label="Lookback" class="mb-1"
            :options="lookbackOptions" />
        <p class="text-xs text-base-content/60 mb-4">Monthly burn = expenses in this window ÷ months · transfers excluded</p>

        <div class="mb-1.5 text-xs font-semibold">Accounts</div>
        <div v-if="accounts.length" class="flex flex-wrap gap-1.5 mb-1" role="group" aria-label="Accounts">
            <button v-for="tag in accounts" :key="tag.id" type="button" class="btn btn-sm gap-1"
                :class="picked(tag.id) ? 'btn-primary' : 'btn-soft'" :aria-pressed="picked(tag.id)" @click="toggle(tag.id)">
                <Check v-if="picked(tag.id)" :size="14" />
                {{ tag.emoji }} {{ tag.title }}
            </button>
        </div>
        <p class="text-xs text-base-content/60 mb-4">
            {{ accounts.length ? (form.tag_ids?.length ? 'Balance of the picked accounts' : 'None picked — all accounts count') : 'No account tags yet — the balance of all accounts counts' }}
        </p>
    </template>

    <!-- Streak: N days in a row with spending on the watched tags at or under a daily cap. -->
    <template v-else-if="kind === 'streak'">
        <label :for="ids.days" class="mb-1.5 text-xs font-semibold block">Days in a row</label>
        <div class="flex items-center gap-2 mb-4">
            <input :id="ids.days" v-model.number="form.target_days" type="number" inputmode="numeric" min="1" max="366"
                step="1" class="input w-28 tabular-nums" aria-label="Target days" required />
            <div class="flex flex-wrap gap-1.5">
                <button v-for="n in [7, 14, 30]" :key="n" type="button" class="btn btn-sm"
                    :class="Number(form.target_days) === n ? 'btn-primary' : 'btn-soft'" @click="form.target_days = n">
                    {{ n }} days
                </button>
            </div>
        </div>

        <div class="mb-1.5 text-xs font-semibold">Daily cap</div>
        <div class="flex flex-wrap gap-1.5 mb-2">
            <button type="button" class="btn btn-sm" :class="noSpend ? 'btn-primary' : 'btn-soft'"
                @click="form.daily_limit = 0">No spending</button>
            <button type="button" class="btn btn-sm" :class="!noSpend ? 'btn-primary' : 'btn-soft'"
                @click="noSpend && (form.daily_limit = '')">Spending cap</button>
        </div>
        <AmountField v-if="!noSpend" v-model="form.daily_limit" :signed="false" :max="99_999_999.99" :autofocus="false"
            grouped placeholder="Max per day" label="Daily cap" />
    </template>

    <!-- Debt payoff: the debt amount comes from the main amount field; here what was paid before. -->
    <template v-else-if="kind === 'debt'">
        <label class="block mb-1">
            <span class="mb-1.5 text-xs font-semibold block">Already paid</span>
            <AmountField v-model="form.initial_paid" :signed="false" :max="99_999_999.99" :autofocus="false" grouped
                :required="false" placeholder="0" label="Already paid" />
        </label>
    </template>

    <!-- Savings rate: share of each month's income to keep. -->
    <template v-else-if="kind === 'savings_rate'">
        <label :for="ids.rate" class="mb-1.5 text-xs font-semibold block">Target, % of income saved</label>
        <div class="flex items-center gap-2 mb-2">
            <label class="input w-28">
                <input :id="ids.rate" v-model.number="form.target_rate" type="number" inputmode="decimal" min="1"
                    max="95" step="1" class="tabular-nums" aria-label="Target rate" required />
                <span class="text-base-content/60">%</span>
            </label>
            <div class="flex flex-wrap gap-1.5">
                <button v-for="n in [10, 20, 30]" :key="n" type="button" class="btn btn-sm"
                    :class="Number(form.target_rate) === n ? 'btn-primary' : 'btn-soft'" @click="form.target_rate = n">
                    {{ n }}%
                </button>
            </div>
        </div>
        <p class="text-xs text-base-content/60 mb-4">Each month: (income − expenses) ÷ income · transfers excluded</p>
    </template>
</template>

<script setup>
import { Check } from '@lucide/vue'
import { computed, useId } from 'vue'
import { useTagsStore } from '../../services/tags.js'
import AmountField from '../AmountField.vue'
import SegmentedControl from '../SegmentedControl.vue'

const form = defineModel({ type: Object, required: true })
const tagsStore = useTagsStore()

const kind = computed(() => form.value.goal_type || 'savings')

const ids = { months: useId(), days: useId(), rate: useId() }

const lookbackOptions = [
    { value: 1, label: '1 mo' },
    { value: 3, label: '3 mo' },
    { value: 6, label: '6 mo' },
    { value: 12, label: '12 mo' },
]

// Account tags (archived ones only while picked).
const accounts = computed(() =>
    tagsStore.tags.filter((tag) => tag.role === 'account' && (!tag.archived_at || picked(tag.id))),
)

const picked = (id) => (form.value.tag_ids ?? []).includes(id)

const toggle = (id) => {
    const list = form.value.tag_ids ?? []
    form.value.tag_ids = list.includes(id) ? list.filter((x) => x !== id) : [...list, id]
}

const noSpend = computed(() => form.value.daily_limit !== '' && Number(form.value.daily_limit) === 0)
</script>
