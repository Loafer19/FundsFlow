<template>
    <dialog id="recurring_form_modal" ref="dialogRef" class="modal modal-end" aria-labelledby="recurring_form_modal_title"
        @cancel.prevent="requestClose" @click.capture="onClickCapture" @close="onClosed">
        <DrawerBox title-id="recurring_form_modal_title" :icon="isEdit ? PencilLine : CirclePlus">
            <template #title>{{ isEdit ? 'Edit Recurring' : 'Add Recurring' }}</template>
            <template #status>
                <span v-if="dirty && isEdit" class="ml-1 inline-flex items-center gap-1.5 text-xs font-normal text-warning"
                    role="status">
                    <span class="size-2 rounded-full bg-warning" aria-hidden="true"></span>
                    Unsaved
                </span>
            </template>

            <form id="recurring_form" ref="formRef" @submit.prevent="handleSubmit">
                <fieldset class="fieldset py-0">
                    <legend class="fieldset-legend pb-1">Amount</legend>
                    <AmountField ref="amountField" v-model="form.amount" v-model:transfer="isTransfer" allow-transfer
                        :max="99_999_999.99" />
                </fieldset>

                <TransferAccountsField v-if="isTransfer" v-model:from="form.from_tag_id" v-model:to="form.to_tag_id"
                    :keep="keptTags" />

                <fieldset class="fieldset py-0">
                    <legend class="fieldset-legend pb-1">Note</legend>
                    <input type="text" v-model="form.note" placeholder="Anything worth remembering…" aria-label="Note"
                        class="input w-full mb-4" maxlength="255" />
                </fieldset>

                <fieldset class="fieldset py-0 mb-4">
                    <legend class="fieldset-legend pb-1">Frequency</legend>
                    <SegmentedControl v-model="form.frequency" block size="sm" label="Recurring frequency"
                        :options="frequencyOptions" />
                </fieldset>

                <fieldset class="fieldset py-0">
                    <legend class="fieldset-legend pb-1">Starts</legend>
                    <DateChips v-model="form.starts_at" :presets="startPresets" label="Starts" />
                    <p v-if="isEdit && nextCharge" class="text-xs text-base-content/60 -mt-3 mb-4">
                        Next charge {{ formatDate(nextCharge) }}
                    </p>
                </fieldset>

                <fieldset class="fieldset py-0">
                    <legend class="fieldset-legend pb-1">Ends</legend>
                    <SegmentedControl v-model="endMode" block size="sm" label="End condition"
                        :class="endMode === 'none' ? 'mb-4' : 'mb-2'" :options="endModeOptions" />
                </fieldset>

                <template v-if="endMode === 'count'">
                    <input type="number" min="1" v-model="occurrences" placeholder="Number of times"
                        aria-label="Number of times" class="input w-full" />
                    <div class="text-xs text-base-content/60 mb-4 mt-1">
                        <template v-if="computedEndsAt">Ends around {{ formatDate(computedEndsAt) }}</template>
                    </div>
                </template>

                <template v-else-if="endMode === 'date'">
                    <DateField v-model="form.ends_at" :min="form.starts_at" aria-label="End date"
                        placeholder="End date" />
                    <div class="text-xs text-base-content/60 mb-4 mt-1">
                        <template v-if="form.ends_at">~{{ estimatedOccurrences }} occurrence{{ estimatedOccurrences === 1 ? '' : 's' }}</template>
                    </div>
                </template>

                <template v-if="!isTransfer">
                    <TypeChips :model-value="form.transaction_type_id" @pick="typed.pickType" />
                    <TypeFieldsCard v-if="typedType" v-model:data="form.data" :type="typedType" :auto-fields="autoFields" />
                </template>

                <CollapseRow v-if="!isTransfer" :open="tagsOpen" :icon="TagIcon" label="Tags" @toggle="tagsOpen = !tagsOpen">
                    <template #summary>
                        <template v-if="selectedTags.length">
                            <span v-for="tag in selectedTags" :key="tag.id" class="badge badge-info badge-soft gap-1 px-1.5">
                                <span>{{ tag.emoji }}</span>{{ tag.title }}
                            </span>
                        </template>
                        <span v-else class="text-sm text-base-content/50">Add tags</span>
                    </template>
                    <TagPicker :key="formKey" v-model="form.tags" compact bare />
                    <p v-if="defaultTagNote" class="text-xs text-base-content/60 mt-2">{{ defaultTagNote }}</p>
                </CollapseRow>
            </form>

            <template #footer>
                <button v-if="isEdit" type="button" class="btn btn-ghost mr-auto text-error"
                    :disabled="Boolean(recurringStore.isLoading)" @click="handleDelete">
                    <span v-if="action === 'delete'" class="loading loading-spinner loading-sm"></span>
                    <Trash2 v-else :size="18" />
                    Delete
                </button>
                <p v-else-if="!hasAmount" class="mr-auto text-xs text-base-content/60" role="status">
                    Enter an amount to save.
                </p>
                <span v-else class="mr-auto"></span>
                <button type="button" class="btn btn-outline border-base-300" @click="requestClose">Cancel</button>
                <div class="tooltip tooltip-top" :data-tip="saveTip">
                    <button type="submit" form="recurring_form" class="btn btn-primary tg-primary" :disabled="!canSave">
                        <span v-if="action === 'save'" class="loading loading-spinner loading-sm"></span>
                        <Save v-else :size="20" />
                        {{ isEdit ? 'Update' : 'Save' }}
                    </button>
                </div>
            </template>
        </DrawerBox>
        <form method="dialog" class="modal-backdrop">
            <button>close</button>
        </form>
    </dialog>
</template>

<script setup>
import { CirclePlus, PencilLine, Save, Tag as TagIcon, Trash2 } from '@lucide/vue'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import AmountField from '../components/AmountField.vue'
import CollapseRow from '../components/CollapseRow.vue'
import DateChips from '../components/DateChips.vue'
import DateField from '../components/DateField.vue'
import DrawerBox from '../components/DrawerBox.vue'
import SegmentedControl from '../components/SegmentedControl.vue'
import TagPicker from '../components/TagPicker.vue'
import TransferAccountsField from '../components/TransferAccountsField.vue'
import TypeChips from '../components/TypeChips.vue'
import TypeFieldsCard from '../components/TypeFieldsCard.vue'
import { today } from '../services/clock.js'
import { askConfirm, confirmDialog } from '../services/confirmDialog.js'
import { formatDate, parseLocalDate, toLocalDateStr } from '../services/formatters.js'
import { advanceDateStr, projectOccurrences } from '../services/recurringSchedule.js'
import { applyScheduleData, scheduleAutoFields, serviceName } from '../services/recurringTotals.js'
import { useRecurringTransactionsStore } from '../services/recurringTransactions.js'
import { useTagsStore } from '../services/tags.js'
import { useTelegramPrimary } from '../services/telegramChrome.js'
import { useTransactionTypesStore } from '../services/transactionTypes.js'
import { transferSides } from '../services/transfers.js'
import { useTypedTransaction } from '../services/typedTransaction.js'

const frequencyOptions = [
    { value: 'daily', label: 'Daily' },
    { value: 'weekly', label: 'Weekly' },
    { value: 'monthly', label: 'Monthly' },
    { value: 'yearly', label: 'Yearly' },
]
const endModeOptions = [
    { value: 'none', label: 'No end' },
    { value: 'count', label: 'Times' },
    { value: 'date', label: 'Date' },
]

const recurringStore = useRecurringTransactionsStore()
const typesStore = useTransactionTypesStore()
const tagsStore = useTagsStore()

const dialogRef = ref(null)
const formRef = ref(null)
const amountField = ref(null)

const blank = () => ({
    amount: '',
    note: '',
    frequency: 'monthly',
    starts_at: today.value,
    ends_at: '',
    tags: [],
    transaction_type_id: null,
    data: {},
    kind: 'standard',
    from_tag_id: null,
    to_tag_id: null,
})

const form = ref(blank())
const endMode = ref('none')
const occurrences = ref('')
const formKey = ref(0)
const tagsOpen = ref(false)
const selectedTags = computed(() => tagsStore.tags.filter((tag) => form.value.tags.includes(tag.id)))
const action = ref(null)
// The rule as stored (Y-m-d), to preview its next charge while Starts / Frequency change.
const original = ref(null)
const typed = useTypedTransaction(form, amountField)
const typedType = computed(() => typed.type.value)

const isEdit = computed(() => Boolean(form.value.id))

// Transfer mode: a scheduled move between two account tags (no type, no tags, no sign).
const keptTags = ref([])
const isTransfer = computed({
    get: () => form.value.kind === 'transfer',
    set: (value) => {
        form.value.kind = value ? 'transfer' : 'standard'
        if (!value) return
        const accounts = form.value.tags.filter((id) => tagsStore.accounts.some((tag) => tag.id === id))
        if (form.value.from_tag_id == null && accounts[0] !== undefined) form.value.from_tag_id = accounts[0]
        if (form.value.to_tag_id == null && accounts[1] !== undefined) form.value.to_tag_id = accounts[1]
    },
})
const transferProblem = computed(() => {
    if (!isTransfer.value) return ''
    const { from_tag_id: from, to_tag_id: to } = form.value
    if (from == null || to == null) return 'Pick both accounts'
    if (from === to) return 'Pick two different accounts'
    return ''
})

useTelegramPrimary('recurring_form_modal', {
    text: () => (form.value.id ? 'Update' : 'Save'),
    form: formRef,
    busy: () => Boolean(recurringStore.isLoading),
    enabled: () => canSave.value,
})

const hasAmount = computed(() => {
    const value = Number(form.value.amount)
    return form.value.amount !== '' && form.value.amount != null && Number.isFinite(value) && value !== 0
})

// Quick starts: today, or the 1st of next month (a past 1st would make the next run
// back-fill an occurrence that may already have been logged by hand).
const startPresets = computed(() => {
    const first = parseLocalDate(today.value)

    first.setDate(1)
    first.setMonth(first.getMonth() + 1)

    return [
        { label: 'Today', value: today.value },
        { label: first.toLocaleDateString('en-US', { month: 'short', day: 'numeric' }), value: toLocalDateStr(first) },
    ]
})

// The next charge: the stored one, or what the server will pick after Starts / Frequency change
// (a rule that never ran restarts at the new start; otherwise the first occurrence from today).
const nextCharge = computed(() => {
    if (!isEdit.value) return form.value.starts_at

    const rule = original.value
    if (!rule) return ''

    const changed = form.value.starts_at !== rule.starts_at || form.value.frequency !== rule.frequency
    if (!changed) return rule.next
    if (rule.next === rule.starts_at) return form.value.starts_at

    const from = parseLocalDate(today.value)
    const to = new Date(from)
    to.setFullYear(to.getFullYear() + 2)

    return (
        projectOccurrences(
            {
                active: true,
                frequency: form.value.frequency,
                starts_at: form.value.starts_at,
                next_run_at: form.value.starts_at,
            },
            from,
            to,
        )[0] ?? ''
    )
})

const autoFields = computed(() => scheduleAutoFields(typedType.value, form.value.frequency, nextCharge.value))

const defaultTagNote = computed(() => {
    const type = typedType.value
    const ids = (type?.default_tag_ids ?? []).filter((id) => form.value.tags.includes(id))
    if (!ids.length) return ''
    return `Default tag${ids.length > 1 ? 's' : ''} from ${type.name}`
})

watch(
    () => [form.value.frequency, nextCharge.value, form.value.transaction_type_id],
    () => {
        if (!typedType.value) return
        form.value.data = applyScheduleData(typedType.value, form.value.data, form.value.frequency, nextCharge.value)
    },
)

// "N times" is UI sugar over ends_at: the Nth occurrence's own date, so
// it still fires (backend deactivates once next_run_at exceeds ends_at).
const computedEndsAt = computed(() => {
    const count = Number(occurrences.value)

    if (!count || count < 1) return null

    return advanceDateStr(form.value.starts_at, form.value.frequency, count - 1)
})

const estimatedOccurrences = computed(() => {
    if (!form.value.ends_at) return 0

    // Count from starts_at (not step by step) so month-end dates don't drift.
    let count = 1

    while (count < 1000 && advanceDateStr(form.value.starts_at, form.value.frequency, count) <= form.value.ends_at) {
        count++
    }

    return count
})

const endsAt = computed(() =>
    endMode.value === 'count' ? computedEndsAt.value : endMode.value === 'date' ? form.value.ends_at || null : null,
)
const endsReady = computed(() => endMode.value === 'none' || Boolean(endsAt.value))

const signature = () =>
    JSON.stringify({
        amount: form.value.amount === '' || form.value.amount == null ? '' : Number(form.value.amount),
        note: form.value.note ?? '',
        frequency: form.value.frequency,
        starts_at: form.value.starts_at,
        ends_at: endsAt.value,
        tags: [...(form.value.tags ?? [])].sort((a, b) => a - b),
        type: form.value.transaction_type_id ?? null,
        data: form.value.data ?? {},
        kind: form.value.kind,
        from: form.value.kind === 'transfer' ? (form.value.from_tag_id ?? null) : null,
        to: form.value.kind === 'transfer' ? (form.value.to_tag_id ?? null) : null,
    })

const snapshot = ref('')
const dirty = computed(() => snapshot.value !== '' && signature() !== snapshot.value)

const canSave = computed(
    () => hasAmount.value && endsReady.value && !transferProblem.value && dirty.value && !recurringStore.isLoading,
)

const saveKeys = /Mac|iPhone|iPad/.test(navigator.userAgent) ? '⌘S' : 'Ctrl+S'
const saveTip = computed(() => {
    if (!hasAmount.value) return 'Enter an amount to save'
    if (!endsReady.value) return endMode.value === 'count' ? 'Enter how many times' : 'Pick an end date'
    if (transferProblem.value) return transferProblem.value
    if (!dirty.value) return 'No changes to save'
    return `${isEdit.value ? 'Update' : 'Save'} (${saveKeys})`
})

const resetForm = () => {
    form.value = blank()
    endMode.value = 'none'
    occurrences.value = ''
    original.value = null
    keptTags.value = []
    typed.load()
    snapshot.value = ''
}

const load = (request) => {
    formKey.value += 1
    tagsOpen.value = false
    occurrences.value = ''
    keptTags.value = []

    const rule = request?.rule
    if (rule) {
        const startsAt = toLocalDateStr(rule.starts_at)
        const endsAtValue = toLocalDateStr(rule.ends_at)

        original.value = { starts_at: startsAt, next: toLocalDateStr(rule.next_run_at), frequency: rule.frequency }
        form.value = {
            id: rule.id,
            amount: rule.amount,
            note: rule.note ?? '',
            frequency: rule.frequency,
            starts_at: startsAt,
            ends_at: endsAtValue,
            tags: rule.tags.map((tag) => tag.id),
            transaction_type_id: rule.transaction_type_id ?? null,
            data: { ...(rule.data || {}) },
            kind: rule.kind === 'transfer' ? 'transfer' : 'standard',
            from_tag_id: rule.kind === 'transfer' ? (transferSides(rule).from?.id ?? null) : null,
            to_tag_id: rule.kind === 'transfer' ? (transferSides(rule).to?.id ?? null) : null,
        }
        keptTags.value = rule.tags ?? []
        endMode.value = endsAtValue ? 'date' : 'none'
        typed.load({ amount: rule.amount })
        form.value.data = applyScheduleData(typedType.value, form.value.data, form.value.frequency, nextCharge.value)
    } else {
        original.value = null
        form.value = blank()
        endMode.value = 'none'
        typed.load()
    }

    snapshot.value = signature()
}

watch(
    () => recurringStore.ruleForm,
    (request) => {
        if (request) load(request)
    },
)

// An untouched "Today" start follows the calendar; a picked date stays put.
watch(today, (now, before) => {
    if (isEdit.value) return
    if (form.value.starts_at === before) form.value.starts_at = now
})

const confirmDiscard = async () => {
    if (!dirty.value) return true

    return askConfirm({
        title: 'Discard changes?',
        message: "Your edits haven't been saved.",
        actionLabel: 'Discard',
        danger: true,
    })
}

const requestClose = async () => {
    if (await confirmDiscard()) dialogRef.value?.close()
}

const onClickCapture = (event) => {
    if (!dirty.value) return
    if (!event.target.closest?.('[aria-label="Close"], .modal-backdrop button')) return
    event.preventDefault()
    event.stopPropagation()
    requestClose()
}

// The panel slides out for 0.2s: clear the form once it is gone, unless it was reopened meanwhile.
const onClosed = () => {
    setTimeout(() => {
        if (dialogRef.value?.open) return
        resetForm()
        recurringStore.ruleForm = null
    }, 250)
}

const onKeydown = (event) => {
    if (event.key.toLowerCase() !== 's' || !(event.ctrlKey || event.metaKey)) return
    if (!dialogRef.value?.open || confirmDialog.open) return
    event.preventDefault()
    if (canSave.value) formRef.value?.requestSubmit()
}

onMounted(() => window.addEventListener('keydown', onKeydown))
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown))

const handleSubmit = async () => {
    if (!canSave.value) return

    const schedule = {
        note: form.value.note,
        frequency: form.value.frequency,
        starts_at: form.value.starts_at,
        ends_at: endsAt.value,
    }
    let payload
    if (isTransfer.value) {
        payload = {
            ...schedule,
            amount: Math.abs(Number(form.value.amount)),
            kind: 'transfer',
            from_tag_id: form.value.from_tag_id,
            to_tag_id: form.value.to_tag_id,
        }
    } else {
        payload = typed.payload({ ...schedule, amount: form.value.amount, tags: form.value.tags })
        if (payload.transaction_type_id) payload.default_tags = false
        // Turning a recurring transfer back into income/expense.
        if (isEdit.value && recurringStore.rules.find((rule) => rule.id === form.value.id)?.kind === 'transfer') {
            payload.kind = 'standard'
        }
    }

    action.value = 'save'
    let ok
    try {
        ok = isEdit.value ? await recurringStore.update(form.value.id, payload) : await recurringStore.create(payload)
    } finally {
        action.value = null
    }

    if (!ok) return
    if (payload.add_options) typesStore.fetch()

    snapshot.value = signature()
    dialogRef.value?.close()
}

const handleDelete = async () => {
    const name = serviceName(form.value)
    const okConfirm = await askConfirm({
        title: isTransfer.value ? 'Delete recurring transfer?' : 'Delete recurring payment?',
        message: `“${name}” will be deleted. Payments already logged stay. This cannot be undone.`,
        actionLabel: 'Delete',
        danger: true,
    })
    if (!okConfirm) return

    action.value = 'delete'
    let ok
    try {
        ok = await recurringStore.delete(form.value.id)
    } finally {
        action.value = null
    }
    if (!ok) return

    snapshot.value = signature()
    dialogRef.value?.close()
}
</script>
