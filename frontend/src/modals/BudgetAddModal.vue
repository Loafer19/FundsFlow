<template>
    <dialog id="budgets_add_modal" class="modal modal-end" @close="onClosed" aria-labelledby="budgets_add_modal_title">
        <DrawerBox title-id="budgets_add_modal_title" :icon="form.type === 'goal' ? Target : Gauge">
            <template #title>{{ form.type === 'goal' ? goalTitle('New', form.goal_type) : 'New Spending Limit' }}</template>

            <form id="budgets_add_modal_form" ref="formRef" @submit.prevent="handleSubmit">
                <BudgetFormFields v-model="form" />
            </form>

            <template #footer>
                <span class="mr-auto"></span>
                <button type="button" class="btn btn-outline border-base-300" @click="$event.currentTarget.closest('dialog').close()">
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
import { ref, watch } from 'vue'
import BudgetFormFields from '../components/budgets/BudgetFormFields.vue'
import DrawerBox from '../components/DrawerBox.vue'
import { endAgentEdit, markAgentEditSaved } from '../services/agentEdit.js'
import { budgetPayload, goalTitle, isBudgetFormValid } from '../services/budgetPayload.js'
import { useBudgetsStore } from '../services/budgets.js'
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

const form = ref(createDefault())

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
        budgetsStore.budgetDraft = null
    },
)

const onClosed = () => {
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
    budgets_add_modal.close()
}
</script>

<style scoped></style>
