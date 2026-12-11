<template>
    <dialog id="transaction_form_modal" ref="dialogRef" class="modal modal-end" aria-labelledby="transaction_form_modal_title"
        @cancel.prevent="requestClose" @click.capture="onClickCapture" @close="onClosed">
        <DrawerBox title-id="transaction_form_modal_title" :icon="isEdit ? PencilLine : CirclePlus">
            <template #title>{{ isEdit ? 'Edit Transaction' : 'Add Transaction' }}</template>
            <template #status>
                <span v-if="dirty && isEdit" class="ml-1 inline-flex items-center gap-1.5 text-xs font-normal text-warning"
                    role="status">
                    <span class="size-2 rounded-full bg-warning" aria-hidden="true"></span>
                    Unsaved
                </span>
            </template>

            <form id="transaction_form" ref="formRef" @submit.prevent="handleSubmit">
                <fieldset class="fieldset py-0">
                    <legend class="fieldset-legend pb-1">Date</legend>
                    <DateChips v-model="transaction.at" />
                </fieldset>

                <fieldset class="fieldset py-0">
                    <legend class="fieldset-legend pb-1">Amount</legend>
                    <AmountField ref="amountField" v-model="transaction.amount" :linked="typed.isLinked.value"
                        @manual="typed.onManualAmount">
                        <template #hint>
                            <TypeAmountHint :hint="typed.hint.value" @reset="typed.resetAmount" />
                        </template>
                    </AmountField>
                    <p v-if="goalHint" class="text-xs text-base-content/60 -mt-3 mb-4">{{ goalHint }}</p>
                </fieldset>

                <fieldset class="fieldset py-0">
                    <legend class="fieldset-legend pb-1">Note</legend>
                    <input type="text" v-model="transaction.note" placeholder="Anything worth remembering…" aria-label="Note"
                        class="input w-full mb-4" maxlength="255" />
                </fieldset>

                <TypeChips :model-value="transaction.transaction_type_id" @pick="typed.pickType" />

                <TypeFieldsCard :type="typed.type.value" v-model:data="transaction.data" />

                <div class="flex flex-col gap-3">
                    <CollapseRow :open="openSections.tags" :icon="TagIcon" label="Tags" @toggle="toggleSection('tags')">
                        <template #summary>
                            <template v-if="selectedTags.length">
                                <span v-for="tag in selectedTags" :key="tag.id" class="badge badge-info badge-soft gap-1 px-1.5">
                                    <span>{{ tag.emoji }}</span>{{ tag.title }}
                                </span>
                            </template>
                            <span v-else class="text-sm text-base-content/50">Add tags</span>
                        </template>
                        <TagPicker :key="formKey" v-model="transaction.tags" compact bare />
                        <p v-if="defaultTagNote" class="text-xs text-base-content/60 mt-2">{{ defaultTagNote }}</p>
                    </CollapseRow>

                    <CollapseRow v-if="transaction.location" :open="openSections.place" :icon="MapPin" label="Place"
                        :summary="transaction.location.title || 'Pinned location'" filled @toggle="toggleSection('place')">
                        <div class="flex min-w-0 items-center gap-2 rounded-lg border border-base-300 bg-base-200/40 px-2 py-1.5">
                            <MapPin :size="16" class="shrink-0 text-base-content/60" />
                            <div class="min-w-0 flex-1">
                                <div class="truncate text-sm">{{ transaction.location.title || 'Pinned location' }}</div>
                                <div class="truncate text-[10px] text-base-content/50">
                                    {{ transaction.location.address || coords(transaction.location) }}
                                </div>
                            </div>
                            <div class="tooltip tooltip-left" data-tip="Open in Google Maps">
                                <a :href="mapUrl(transaction.location)" target="_blank" rel="noopener"
                                    class="btn btn-ghost btn-xs btn-square" aria-label="Open in Google Maps">
                                    <ExternalLink :size="14" />
                                </a>
                            </div>
                            <div class="tooltip tooltip-left" data-tip="Remove place">
                                <button type="button" class="btn btn-ghost btn-xs btn-square text-error"
                                    :disabled="Boolean(transactionsStore.isLoading)" aria-label="Remove place"
                                    @click="removeLocation">
                                    <X :size="14" />
                                </button>
                            </div>
                        </div>
                    </CollapseRow>

                    <CollapseRow :open="openSections.files" :icon="Paperclip" label="Attachments" :summary="fileSummary"
                        :filled="fileCount > 0" @toggle="toggleSection('files')">
                        <AttachmentField v-if="isEdit" bare :transaction-id="transaction.id" :attachments="liveAttachments"
                            :busy="Boolean(transactionsStore.isLoading)" />
                        <AttachmentField v-else bare v-model:pending="pendingFiles"
                            :busy="Boolean(transactionsStore.isLoading)" />
                    </CollapseRow>
                </div>
            </form>

            <template #footer>
                <button v-if="isEdit" type="button" class="btn btn-ghost mr-auto text-error"
                    :disabled="Boolean(transactionsStore.isLoading)" @click="handleDelete">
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
                    <button type="submit" form="transaction_form" class="btn btn-primary tg-primary" :disabled="!canSave">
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
import { CirclePlus, ExternalLink, MapPin, Paperclip, PencilLine, Save, Tag as TagIcon, Trash2, X } from '@lucide/vue'
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import AmountField from '../components/AmountField.vue'
import AttachmentField from '../components/AttachmentField.vue'
import CollapseRow from '../components/CollapseRow.vue'
import DateChips from '../components/DateChips.vue'
import DrawerBox from '../components/DrawerBox.vue'
import TagPicker from '../components/TagPicker.vue'
import TypeAmountHint from '../components/TypeAmountHint.vue'
import TypeChips from '../components/TypeChips.vue'
import TypeFieldsCard from '../components/TypeFieldsCard.vue'
import { today } from '../services/clock.js'
import { askConfirm, confirmDialog } from '../services/confirmDialog.js'
import { toLocalDateStr } from '../services/formatters.js'
import { useTagsStore } from '../services/tags.js'
import { useTelegramPrimary } from '../services/telegramChrome.js'
import { useTransactionsStore } from '../services/transactions.js'
import { useTransactionTypesStore } from '../services/transactionTypes.js'
import { useTypedTransaction } from '../services/typedTransaction.js'

const transactionsStore = useTransactionsStore()
const typesStore = useTransactionTypesStore()
const tagsStore = useTagsStore()

const dialogRef = ref(null)
const formRef = ref(null)
const amountField = ref(null)

const blank = () => ({
    at: today.value,
    amount: '',
    note: '',
    tags: [],
    transaction_type_id: null,
    data: {},
})

const transaction = ref(blank())
const pendingFiles = ref([])
const formKey = ref(0)
const goalHint = ref('')
const locationRemoved = ref(false)
const action = ref(null)
const typed = useTypedTransaction(transaction, amountField)

useTelegramPrimary('transaction_form_modal', {
    text: () => (transaction.value.id ? 'Update' : 'Save'),
    form: formRef,
    busy: () => Boolean(transactionsStore.isLoading),
    enabled: () => canSave.value,
})

const isEdit = computed(() => Boolean(transaction.value.id))

// Tags, place and files start closed with a one-line summary; they open on demand.
const openSections = reactive({ tags: false, place: false, files: false })
const toggleSection = (key) => {
    openSections[key] = !openSections[key]
}
const closeSections = () => {
    for (const key of Object.keys(openSections)) openSections[key] = false
}
const selectedTags = computed(() => tagsStore.tags.filter((tag) => transaction.value.tags.includes(tag.id)))

const hasAmount = computed(() => {
    const value = Number(transaction.value.amount)
    return transaction.value.amount !== '' && transaction.value.amount != null && Number.isFinite(value) && value !== 0
})

const liveAttachments = computed(() => {
    if (!transaction.value.id) return []
    const current = transactionsStore.transactions.find((row) => row.id === transaction.value.id)
    return current?.attachments ?? []
})

const fileCount = computed(() => (isEdit.value ? liveAttachments.value.length : pendingFiles.value.length))
const fileSummary = computed(() =>
    fileCount.value ? `${fileCount.value} file${fileCount.value === 1 ? '' : 's'}` : 'Add receipts or photos',
)

const defaultTagNote = computed(() => {
    const type = typed.type.value
    const ids = (type?.default_tag_ids ?? []).filter((id) => transaction.value.tags.includes(id))
    if (!ids.length) return ''
    return `Default tag${ids.length > 1 ? 's' : ''} from ${type.name}`
})

const signature = () =>
    JSON.stringify({
        at: transaction.value.at,
        amount:
            transaction.value.amount === '' || transaction.value.amount == null ? '' : Number(transaction.value.amount),
        note: transaction.value.note ?? '',
        tags: [...(transaction.value.tags ?? [])].sort((a, b) => a - b),
        type: transaction.value.transaction_type_id ?? null,
        data: transaction.value.data ?? {},
        location: transaction.value.location ? [transaction.value.location.lat, transaction.value.location.lng] : null,
        pending: pendingFiles.value.map((file) => `${file.name}:${file.size}`),
    })

const snapshot = ref('')
const dirty = computed(() => snapshot.value !== '' && signature() !== snapshot.value)

const canSave = computed(() => hasAmount.value && dirty.value && !transactionsStore.isLoading)

const saveKeys = /Mac|iPhone|iPad/.test(navigator.userAgent) ? '⌘S' : 'Ctrl+S'
const saveTip = computed(() => {
    if (!hasAmount.value) return 'Enter an amount to save'
    if (!dirty.value) return 'No changes to save'
    return `${isEdit.value ? 'Update' : 'Save'} (${saveKeys})`
})

const coords = (location) => `${Number(location.lat).toFixed(5)}, ${Number(location.lng).toFixed(5)}`
const mapUrl = (location) => `https://www.google.com/maps/search/?api=1&query=${location.lat},${location.lng}`
const removeLocation = () => {
    transaction.value.location = null
    locationRemoved.value = true
}

const resetForm = () => {
    transaction.value = blank()
    pendingFiles.value = []
    goalHint.value = ''
    locationRemoved.value = false
    typed.load()
    snapshot.value = ''
}

const load = (request) => {
    goalHint.value = ''
    locationRemoved.value = false
    pendingFiles.value = []
    formKey.value += 1
    closeSections()

    if (request?.transaction) {
        const row = request.transaction
        transaction.value = {
            id: row.id,
            at: toLocalDateStr(row.at),
            amount: row.amount,
            note: row.note,
            tags: row.tags.map((tag) => tag.id),
            transaction_type_id: row.transaction_type_id ?? null,
            data: { ...(row.data ?? {}) },
            location: row.location ?? null,
        }
        typed.load({ amount: row.amount })
    } else if (request?.goal) {
        transaction.value = { ...blank(), tags: [...request.goal.tagIds] }
        typed.load()
        goalHint.value = `Counts toward “${request.goal.title}”: an expense adds to the goal, income takes from it.`
    } else {
        transaction.value = { ...blank(), at: request?.at || today.value }
        typed.load()
    }

    snapshot.value = signature()
}

watch(
    () => transactionsStore.transactionForm,
    (request) => {
        if (request) load(request)
    },
)

// An untouched "Today" default follows the calendar; a picked date stays put.
watch(today, (now, before) => {
    if (isEdit.value) return
    if (transaction.value.at === before) transaction.value.at = now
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
        transactionsStore.transactionForm = null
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

    const payload = typed.payload(transaction.value)
    if (payload.transaction_type_id) payload.default_tags = false

    action.value = 'save'
    let ok
    try {
        if (isEdit.value) {
            if (locationRemoved.value) payload.location = null
            else delete payload.location
            ok = await transactionsStore.update(payload)
        } else {
            ok = await transactionsStore.create(payload, pendingFiles.value)
        }
    } finally {
        action.value = null
    }

    if (!ok) return
    if (payload.add_options) typesStore.fetch()

    snapshot.value = signature()
    dialogRef.value?.close()
}

const handleDelete = async () => {
    const label = (transaction.value.note || '').trim()
    const okConfirm = await askConfirm({
        title: 'Delete transaction?',
        message: label
            ? `“${label}” will be deleted. This cannot be undone.`
            : 'This transaction will be deleted. This cannot be undone.',
        actionLabel: 'Delete',
        danger: true,
    })
    if (!okConfirm) return

    action.value = 'delete'
    let ok
    try {
        ok = await transactionsStore.delete(transaction.value.id)
    } finally {
        action.value = null
    }
    if (!ok) return

    snapshot.value = signature()
    dialogRef.value?.close()
}
</script>
