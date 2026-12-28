<template>
    <dialog id="budgets_edit_modal" ref="dialogRef" class="modal modal-end" aria-labelledby="budgets_edit_modal_title"
        @cancel.prevent="requestClose" @click.capture="onClickCapture">
        <DrawerBox title-id="budgets_edit_modal_title" :icon="form.type === 'goal' ? Target : Gauge">
            <template #title>{{ form.type === 'goal' ? goalTitle('Edit', form.goal_type) : 'Edit Spending Limit' }}</template>
            <template #status>
                <span v-if="dirty" class="ml-1 inline-flex items-center gap-1.5 text-xs font-normal text-warning" role="status">
                    <span class="size-2 rounded-full bg-warning" aria-hidden="true"></span>
                    Unsaved
                </span>
            </template>

            <form id="budgets_edit_modal_form" ref="formRef" @submit.prevent="handleSubmit">
                <BudgetFormFields v-model="form" type-locked />
            </form>

            <template #footer>
                <span class="mr-auto"></span>
                <button type="button" class="btn btn-outline border-base-300" @click="requestClose">
                    Cancel
                </button>
                <button type="submit" form="budgets_edit_modal_form" class="btn btn-primary tg-primary"
                    :disabled="budgetsStore.isLoading || !isBudgetFormValid(form)">
                    <span v-if="budgetsStore.isLoading" class="loading loading-spinner loading-sm"></span>
                    <Save v-else :size="20" />
                    Update
                </button>
            </template>
        </DrawerBox>
        <form method="dialog" class="modal-backdrop">
            <button>close</button>
        </form>
    </dialog>
</template>

<script setup>
import { Gauge, Save, Target } from '@lucide/vue'
import { computed, ref, watch } from 'vue'
import BudgetFormFields from '../components/budgets/BudgetFormFields.vue'
import DrawerBox from '../components/DrawerBox.vue'
import { budgetPayload, goalTitle, isBudgetFormValid } from '../services/budgetPayload.js'
import { useBudgetsStore } from '../services/budgets.js'
import { askConfirm } from '../services/confirmDialog.js'
import { nowDateStr } from '../services/formatters.js'
import { chainStart } from '../services/limits.js'
import { useTelegramPrimary } from '../services/telegramChrome.js'

const budgetsStore = useBudgetsStore()

const dialogRef = ref(null)
const form = ref({ type: 'limit', limit_by: 'tags', scope_type_id: '', scope_field: '', tag_ids: [] })

const signature = (f) => JSON.stringify(budgetPayload(f))
const snapshot = ref('')
const dirty = computed(() => Boolean(snapshot.value) && signature(form.value) !== snapshot.value)

const requestClose = async () => {
    if (dirty.value) {
        const ok = await askConfirm({
            title: 'Discard changes?',
            message: "Your edits haven't been saved.",
            actionLabel: 'Discard',
            danger: true,
        })
        if (!ok) return
    }
    dialogRef.value?.close()
}

const onClickCapture = (event) => {
    if (!dirty.value) return
    if (!event.target.closest?.('[aria-label="Close"], .modal-backdrop button')) return
    event.preventDefault()
    event.stopPropagation()
    requestClose()
}

const formRef = ref(null)

const earliestStart = (periods) =>
    periods
        .map((period) => period.starts_at)
        .filter(Boolean)
        .sort()[0] ?? ''

useTelegramPrimary('budgets_edit_modal', {
    text: 'Update',
    form: formRef,
    busy: () => Boolean(budgetsStore.isLoading),
    enabled: () => isBudgetFormValid(form.value),
})

watch(
    () => budgetsStore.budgetForEdit,
    (budget) => {
        if (!budget) return

        // Fall back to the most recent period when paused (no active one) —
        // periods are ordered newest-first, so [0] is still the right prefill.
        const current = budget.periods.find((period) => period.active) ?? budget.periods[0]

        if (!current) return

        const goal = budget.type === 'goal'
        const scope = !goal ? (current.scope ?? null) : null
        // Limits: the start of the open period (paused: resume from today); it cannot move
        // before the previous settings ended.
        const limitStart = current.active ? current.starts_at : nowDateStr()
        const closedEnds = budget.periods
            .filter((period) => period !== current || !current.active)
            .map((period) => period.ends_at)
            .filter(Boolean)
            .sort()

        form.value = {
            id: budget.id,
            type: goal ? 'goal' : 'limit',
            goal_type: goal ? (budget.goal_type ?? 'savings') : 'savings',
            target_months: budget.goal_config?.target_months ?? 6,
            lookback_months: budget.goal_config?.lookback_months ?? 3,
            target_days: budget.goal_config?.target_days ?? 14,
            daily_limit: budget.goal_config?.daily_limit ?? 0,
            initial_paid: budget.goal_config?.initial_paid || '',
            target_rate: budget.goal_config?.target_rate ?? 20,
            title: budget.title ?? '',
            amount: current.amount,
            length: current.length ?? 'month',
            limit_by: scope?.kind ?? 'tags',
            scope_type_id: scope?.type_id ?? '',
            scope_field: scope?.field ?? '',
            tag_ids: current.tags.map((tag) => tag.id),
            start_date: goal ? (budget.start_date ?? earliestStart(budget.periods)) : limitStart,
            start_original: goal ? '' : limitStart,
            // The run the open limit belongs to: edits keep counting from the active period's start.
            chain_start: !goal && current.active ? chainStart(current, budget.periods) : '',
            paused: !current.active,
            anchor_original: budget.anchor_date ?? '',
            start_min: goal ? '' : (closedEnds.at(-1) ?? ''),
            target_date: budget.target_date ?? '',
            target_original: budget.target_date ?? '',
            start_amount: budget.start_amount ?? '',
            monobank_jar: budget.monobank_jar ?? null,
        }
        snapshot.value = signature(form.value)
    },
)

const handleSubmit = async () => {
    const ok = await budgetsStore.update(form.value.id, budgetPayload(form.value))

    if (!ok) return

    snapshot.value = ''
    budgetsStore.budgetForEdit = null
    dialogRef.value?.close()
}
</script>

<style scoped></style>
