<template>
    <dialog id="budgets_add_modal" ref="dialogRef" class="modal modal-end" aria-labelledby="budgets_add_modal_title"
        @close="onClosed" @cancel.prevent="requestClose" @click.capture="onClickCapture">
        <DrawerBox title-id="budgets_add_modal_title" :icon="form.type === 'goal' ? Target : Gauge">
            <template #title>{{ form.type === 'goal' ? goalTitle('New', form.goal_type) : 'New Spending Limit' }}</template>

            <form id="budgets_add_modal_form" ref="formRef" @submit.prevent="handleSubmit">
                <BudgetFormFields v-model="form" />
            </form>

            <template #footer>
                <span class="mr-auto"></span>
                <button type="button" class="btn btn-outline border-base-300" @click="requestClose">
                    Cancel
                </button>
                <button type="submit" form="budgets_add_modal_form" class="btn btn-primary tg-primary"
                    :disabled="budgetsStore.isLoading || !isBudgetFormValid(form)">
                    <span v-if="budgetsStore.isLoading" class="loading loading-spinner loading-sm"></span>
                    <Save v-else :size="20" />
                    Save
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
import { endAgentEdit, markAgentEditSaved } from '../services/agentEdit.js'
import { budgetPayload, goalTitle, isBudgetFormValid } from '../services/budgetPayload.js'
import { useBudgetsStore } from '../services/budgets.js'
import { askConfirm } from '../services/confirmDialog.js'
import { useTelegramPrimary } from '../services/telegramChrome.js'

const budgetsStore = useBudgetsStore()

const createDefault = (type = 'limit', goalType = 'savings') => ({
    type,
    goal_type: goalType,
    target_months: 6,
    lookback_months: 3,
    target_days: 14,
    daily_limit: 0,
    initial_paid: '',
    target_rate: 20,
    title: '',
    amount: '',
    length: 'month',
    limit_by: 'tags',
    scope_type_id: '',
    scope_field: '',
    tag_ids: [],
    // Filled by BudgetFormFields: calendar period start for limits, today for goals.
    start_date: '',
    start_auto: true,
    target_date: '',
    start_amount: '',
})

const dialogRef = ref(null)
const form = ref(createDefault())

const signature = (f) =>
    JSON.stringify([
        String(f.title ?? '').trim(),
        String(f.amount ?? ''),
        [...(f.tag_ids ?? [])].sort(),
        String(f.scope_type_id ?? ''),
        String(f.scope_field ?? ''),
        String(f.target_date ?? ''),
        String(f.start_amount ?? ''),
        String(f.initial_paid ?? ''),
    ])
const snapshot = ref(signature(form.value))
const dirty = computed(() => signature(form.value) !== snapshot.value)

const requestClose = async () => {
    if (dirty.value) {
        const ok = await askConfirm({
            title: 'Discard changes?',
            message: "Your new budget hasn't been saved.",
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

// Edit on an assistant Confirm card: prefill the proposed goal / limit.
watch(
    () => budgetsStore.budgetDraft,
    (draft) => {
        if (!draft) return
        const goal = draft.type === 'goal'
        const config = draft.goal_config ?? {}
        form.value = {
            ...createDefault(goal ? 'goal' : 'limit', goal ? (draft.goal_type ?? 'savings') : 'savings'),
            title: draft.title ?? '',
            amount: draft.amount ?? (draft.goal_type === 'streak' ? (config.daily_limit ?? '') : ''),
            length: draft.length ?? 'month',
            tag_ids: Array.isArray(draft.tag_ids) ? [...draft.tag_ids] : [],
            start_date: draft.start_date ?? '',
            start_auto: !draft.start_date,
            target_date: draft.target_date ?? '',
            start_amount: draft.start_amount ?? '',
            target_months: config.target_months ?? 6,
            lookback_months: config.lookback_months ?? 3,
            target_days: config.target_days ?? 14,
            daily_limit: config.daily_limit ?? 0,
            initial_paid: config.initial_paid || '',
            target_rate: config.target_rate ?? 20,
        }
        snapshot.value = signature(form.value)
        budgetsStore.budgetDraft = null
    },
)

const onClosed = () => {
    snapshot.value = signature(form.value)
    endAgentEdit()
}

const formRef = ref(null)

useTelegramPrimary('budgets_add_modal', {
    text: 'Save',
    form: formRef,
    busy: () => Boolean(budgetsStore.isLoading),
    enabled: () => isBudgetFormValid(form.value),
})

const handleSubmit = async () => {
    const ok = await budgetsStore.create(budgetPayload(form.value))

    if (!ok) return
    markAgentEditSaved()

    // Keep the chosen type so adding several goals in a row stays quick.
    form.value = createDefault(form.value.type, form.value.goal_type)
    snapshot.value = signature(form.value)
    dialogRef.value?.close()
}
</script>

<style scoped></style>
