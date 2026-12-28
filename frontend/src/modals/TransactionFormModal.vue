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
                <fieldset v-if="!express" class="fieldset py-0">
                    <legend class="fieldset-legend pb-1">Date</legend>
                    <DateChips v-model="transaction.at" />
                </fieldset>

                <fieldset class="fieldset py-0">
                    <legend class="fieldset-legend pb-1" :class="express && 'sr-only'">Amount</legend>
                    <AmountField ref="amountField" v-model="transaction.amount" v-model:transfer="isTransfer" allow-transfer
                        :express="express" :linked="!isTransfer && typed.isLinked.value" @manual="typed.onManualAmount">
                        <template v-if="!isTransfer" #hint>
                            <TypeAmountHint :hint="typed.hint.value" @reset="typed.resetAmount" />
                        </template>
                    </AmountField>
                    <p v-if="goalHint && !isTransfer" class="text-xs text-base-content/60 -mt-3 mb-4">{{ goalHint }}</p>
                </fieldset>

                <!-- Phones, new transaction: frequent category tiles, account + date pills; the rest folds into "More details". -->
                <QuickAddExpress v-if="express" :tags="quickTags" :selected="transaction.tags" :accounts="tagsStore.accounts"
                    :account-id="expressAccountId" :date="transaction.at" :transfer="isTransfer" @toggle-tag="toggleQuickTag"
                    @update:account-id="pickExpressAccount" @update:date="transaction.at = $event" />

                <TransferAccountsField v-if="isTransfer" v-model:from="transaction.from_tag_id"
                    v-model:to="transaction.to_tag_id" :keep="keptTags" />

                <CollapseRow v-if="isTransfer" class="mb-4" :open="openSections.fee" :icon="Receipt"
                    label="Fee / received amount" :summary="feeSummary" :filled="hasTransferExtras"
                    @toggle="toggleSection('fee')">
                    <TransferFeeField v-model:fee="transaction.fee" v-model:received="transaction.received_amount"
                        v-model:fee-tag-id="transaction.fee_tag_id" :sent="Math.abs(Number(transaction.amount) || 0)"
                        :from="tagById(transaction.from_tag_id)" :to="tagById(transaction.to_tag_id)"
                        :keep-fee-tag="keptFeeTag" @update:amount="transaction.amount = $event" />
                </CollapseRow>

                <button v-if="express" type="button"
                    class="mb-3 flex min-h-10 w-full items-center gap-2 rounded-box border border-dashed border-base-300 px-3 py-2 text-left hover:bg-base-200/70"
                    :aria-expanded="moreOpen" aria-controls="transaction_more_details" @click="moreOpen = !moreOpen">
                    <Ellipsis :size="16" class="shrink-0 opacity-60" />
                    <span class="shrink-0 text-sm font-semibold">More details</span>
                    <span v-if="!moreOpen" class="min-w-0 truncate text-xs text-base-content/50">{{ moreSummary }}</span>
                    <ChevronDown :size="16" class="ml-auto shrink-0 opacity-50 transition-transform duration-200"
                        :class="moreOpen ? 'rotate-180' : ''" />
                </button>

                <div v-show="!express || moreOpen" id="transaction_more_details">
                    <fieldset class="fieldset py-0">
                        <legend class="fieldset-legend pb-1">Note</legend>
                        <input type="text" v-model="transaction.note" placeholder="Anything worth remembering…" aria-label="Note"
                            class="input w-full mb-4" maxlength="255" />
                    </fieldset>

                    <template v-if="!isTransfer">
                        <TypeChips :model-value="transaction.transaction_type_id" @pick="pickTypeManually" />
                        <p v-if="autoTypeNote" class="-mt-2 mb-3 text-xs text-base-content/60" role="status">{{ autoTypeNote }}</p>

                        <TypeFieldsCard :type="typed.type.value" v-model:data="transaction.data" />
                    </template>

                    <div class="flex flex-col gap-3">
                        <CollapseRow v-if="!isTransfer" :open="openSections.tags" :icon="TagIcon" label="Tags" @toggle="toggleSection('tags')">
                            <template #summary>
                                <template v-if="selectedTags.length">
                                    <span v-for="tag in selectedTags" :key="tag.id" class="badge badge-info badge-soft gap-1 px-1.5">
                                        <span>{{ tag.emoji }}</span>{{ tag.title }}
                                        <span v-if="splitActive && transaction.splits[tag.id] > 0" class="tabular-nums opacity-70">
                                            {{ formatMoney(transaction.splits[tag.id]) }}
                                        </span>
                                    </span>
                                </template>
                                <span v-else class="text-sm text-base-content/50">Add tags</span>
                            </template>
                            <TagPicker :key="formKey" v-model="transaction.tags" compact bare grouped />
                            <p v-if="defaultTagNote" class="text-xs text-base-content/60 mt-2">{{ defaultTagNote }}</p>
                            <SplitAmountsField v-model="transaction.splits" v-model:enabled="transaction.split_on"
                                :tags="splitTags" :total="Math.abs(Number(transaction.amount) || 0)" />
                        </CollapseRow>

                        <MetricReadingsField v-if="showMetrics" v-model="metricValues" :tags="splitTags" :trackers="metricTrackers"
                            :date="metricDate" :total="Math.abs(Number(transaction.amount) || 0)"
                            :splits="splitActive ? transaction.splits : null" />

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
                            :filled="fileCount > 0" keep-mounted @toggle="toggleSection('files')">
                            <AttachmentField v-if="isEdit" ref="attachmentField" bare :transaction-id="transaction.id"
                                :attachments="liveAttachments" :busy="Boolean(transactionsStore.isLoading)" />
                            <AttachmentField v-else ref="attachmentField" bare v-model:pending="pendingFiles"
                                :busy="Boolean(transactionsStore.isLoading)" />
                        </CollapseRow>
                    </div>
                </div>
            </form>

            <template #footer>
                <button v-if="isEdit" type="button" class="btn btn-ghost mr-auto text-error"
                    :disabled="Boolean(transactionsStore.isLoading)" @click="handleDelete">
                    <span v-if="action === 'delete'" class="loading loading-spinner loading-sm"></span>
                    <Trash2 v-else :size="18" />
                    Delete
                </button>
                <p v-else-if="!hasAmount && !express" class="mr-auto text-xs text-base-content/60" role="status">
                    Enter an amount to save.
                </p>
                <span v-else-if="!express" class="mr-auto"></span>
                <button type="button" class="btn btn-outline border-base-300" @click="requestClose">Cancel</button>
                <!-- Express: Save fills the row, right under the thumb. -->
                <div class="tooltip tooltip-top" :class="express && 'min-w-0 flex-1'" :data-tip="saveTip">
                    <button type="submit" form="transaction_form" class="btn btn-primary tg-primary"
                        :class="express && 'btn-block'" :disabled="!canSave">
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
import {
    ChevronDown,
    CirclePlus,
    Ellipsis,
    ExternalLink,
    MapPin,
    Paperclip,
    PencilLine,
    Receipt,
    Save,
    Tag as TagIcon,
    Trash2,
    X,
} from '@lucide/vue'
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import AmountField from '../components/AmountField.vue'
import AttachmentField from '../components/AttachmentField.vue'
import CollapseRow from '../components/CollapseRow.vue'
import DateChips from '../components/DateChips.vue'
import DrawerBox from '../components/DrawerBox.vue'
import MetricReadingsField from '../components/MetricReadingsField.vue'
import QuickAddExpress from '../components/QuickAddExpress.vue'
import SplitAmountsField from '../components/SplitAmountsField.vue'
import TagPicker from '../components/TagPicker.vue'
import TransferAccountsField from '../components/TransferAccountsField.vue'
import TransferFeeField from '../components/TransferFeeField.vue'
import TypeAmountHint from '../components/TypeAmountHint.vue'
import TypeChips from '../components/TypeChips.vue'
import TypeFieldsCard from '../components/TypeFieldsCard.vue'
import { endAgentEdit, markAgentEditSaved } from '../services/agentEdit.js'
import { clipboardFiles, nameClipboardFile } from '../services/clipboardFiles.js'
import { today } from '../services/clock.js'
import { askConfirm, confirmDialog } from '../services/confirmDialog.js'
import { formatMoney, toLocalDateStr } from '../services/formatters.js'
import { useMetricTrackersStore } from '../services/metricTrackers.js'
import { defaultAccountId, frequentTags, NARROW_QUERY, rememberAccount, useMediaQuery } from '../services/quickAdd.js'
import { feeTag, splitParts, splitProblem, transferFee, transferReceived } from '../services/splits.js'
import { useTagsStore } from '../services/tags.js'
import { useTelegramPrimary } from '../services/telegramChrome.js'
import toasts from '../services/toasts.js'
import { useTransactionsStore } from '../services/transactions.js'
import { useTransactionTypesStore } from '../services/transactionTypes.js'
import { transferSides } from '../services/transfers.js'
import { parseReading, trackersForTags } from '../services/txMetrics.js'
import { useTypedTransaction } from '../services/typedTransaction.js'

const transactionsStore = useTransactionsStore()
const typesStore = useTransactionTypesStore()
const tagsStore = useTagsStore()
const metricsStore = useMetricTrackersStore()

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
    kind: 'standard',
    from_tag_id: null,
    to_tag_id: null,
    // Category split: on/off and { [tagId]: part } (positive); transfer extras (see services/splits.js).
    split_on: false,
    splits: {},
    fee: null,
    received_amount: null,
    fee_tag_id: null,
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

// Express quick add (phones, new transactions): big amount, frequent category tiles, account + date
// pills; note, tags, split, type and files fold into "More details". Desktop and editing keep the full form.
const narrow = useMediaQuery(NARROW_QUERY)
const express = computed(() => narrow.value && !isEdit.value)
const moreOpen = ref(false)
const accountIdSet = computed(() => new Set(tagsStore.accounts.map((tag) => tag.id)))
const quickTags = computed(() => frequentTags(transactionsStore.transactions, tagsStore.list()))
const expressAccountId = computed(() => transaction.value.tags.find((id) => accountIdSet.value.has(id)) ?? null)
const pickExpressAccount = (id) => {
    const rest = transaction.value.tags.filter((tagId) => !accountIdSet.value.has(tagId))
    transaction.value.tags = id == null ? rest : [...rest, id]
}
// A tile works like picking the tag in the tree (so a tag's default type follows, see below).
const toggleQuickTag = (id) => {
    const tags = transaction.value.tags
    transaction.value.tags = tags.includes(id) ? tags.filter((tagId) => tagId !== id) : [...tags, id]
}
const moreSummary = computed(() =>
    isTransfer.value
        ? '(note, files)'
        : metricTrackers.value.length
          ? '(note, split, type, readings, files)'
          : '(note, split, type, files)',
)

// Transfer mode: money moves between two account tags; no type, no tags, no sign.
const keptTags = ref([])
const isTransfer = computed({
    get: () => transaction.value.kind === 'transfer',
    set: (value) => {
        transaction.value.kind = value ? 'transfer' : 'standard'
        if (!value) return
        // Prefill from account tags already picked (in order), when the sides are still empty.
        const accounts = transaction.value.tags.filter((id) => tagsStore.accounts.some((tag) => tag.id === id))
        if (transaction.value.from_tag_id == null && accounts[0] !== undefined)
            transaction.value.from_tag_id = accounts[0]
        if (transaction.value.to_tag_id == null && accounts[1] !== undefined) transaction.value.to_tag_id = accounts[1]
    },
})
const transferWas = computed(
    () => transactionsStore.transactions.find((row) => row.id === transaction.value.id)?.kind === 'transfer',
)
const transferProblem = computed(() => {
    if (!isTransfer.value) return ''
    const { from_tag_id: from, to_tag_id: to } = transaction.value
    if (from == null || to == null) return 'Pick both accounts'
    if (from === to) return 'Pick two different accounts'
    return ''
})

// Tags, place and files start closed with a one-line summary; they open on demand.
const openSections = reactive({ tags: false, place: false, files: false, fee: false })
const toggleSection = (key) => {
    openSections[key] = !openSections[key]
}
const closeSections = () => {
    for (const key of Object.keys(openSections)) openSections[key] = false
}
const selectedTags = computed(() => tagsStore.tags.filter((tag) => transaction.value.tags.includes(tag.id)))
const tagById = (id) => (id == null ? null : (tagsStore.tags.find((tag) => tag.id === id) ?? null))

// Category split: the picked non-account tags; on only with two or more of them.
const splitTags = computed(() => selectedTags.value.filter((tag) => tag.role !== 'account'))
const splitActive = computed(() => !isTransfer.value && transaction.value.split_on && splitTags.value.length >= 2)
const splitIssue = computed(() =>
    splitActive.value
        ? splitProblem(transaction.value.splits, splitTags.value, Math.abs(Number(transaction.value.amount) || 0))
        : '',
)

// Metric readings: trackers linked to the picked tags get a reading input; blank ones log nothing. The values
// are logged after the transaction is saved, dated with it.
const metricValues = ref({})
const showMetrics = computed(() => !isTransfer.value && splitTags.value.length > 0)
const metricTrackers = computed(() =>
    showMetrics.value
        ? trackersForTags(
              metricsStore.trackers,
              splitTags.value.map((tag) => tag.id),
              tagsStore.tags,
          )
        : [],
)
const metricDate = computed(() => toLocalDateStr(transaction.value.at))
watch(
    showMetrics,
    (shown) => {
        if (shown && !metricsStore.loaded && !metricsStore.isLoading) metricsStore.load()
    },
    { immediate: true },
)
// Typed readings of the trackers that are shown: [{ tracker, value }] (value NaN = not a number).
const metricEntries = computed(() =>
    metricTrackers.value
        .map((tracker) => ({ tracker, value: parseReading(metricValues.value[tracker.id]) }))
        .filter((entry) => entry.value !== null),
)
const metricIssue = computed(() => {
    const bad = metricEntries.value.find((entry) => Number.isNaN(entry.value))
    return bad ? `Enter a number for ${bad.tracker.title}` : ''
})

// Transfer extras: a fee on top of the amount sent and/or a different received amount (exchange).
const keptFeeTag = ref(null)
const hasTransferExtras = computed(() => transaction.value.fee > 0 || transaction.value.received_amount > 0)
const feeSummary = computed(() => {
    const parts = []
    if (transaction.value.fee > 0) parts.push(`Fee ${formatMoney(transaction.value.fee)}`)
    if (transaction.value.received_amount > 0) parts.push(`Receives ${formatMoney(transaction.value.received_amount)}`)
    return parts.join(' · ') || 'No fee, same amount received'
})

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

// A tag's default type: picking such a tag on a new income/expense selects its type (and shows its
// fields) while no type was chosen by hand. A type the user picks or clears stays as they left it.
const typeTouched = ref(false)
const autoType = ref(null)
const pickTypeManually = (id) => {
    typeTouched.value = true
    autoType.value = null
    typed.pickType(id)
}
const autoTypeNote = computed(() => {
    const auto = autoType.value
    if (!auto || transaction.value.transaction_type_id !== auto.typeId) return ''
    const tag = tagById(auto.tagId)
    const type = typesStore.byId(auto.typeId)
    if (!tag || !type) return ''
    return `${type.name} type from the ${tag.emoji ?? ''} ${tag.title} tag`.replace(/\s+/g, ' ')
})
watch(
    () => transaction.value.tags.slice(),
    (now, before = []) => {
        if (isEdit.value || isTransfer.value || typeTouched.value) return
        const auto = autoType.value
        // The tag that brought its type was removed again: the type goes with it.
        if (auto && !now.includes(auto.tagId) && transaction.value.transaction_type_id === auto.typeId) {
            autoType.value = null
            typed.pickType(null)
            return
        }
        if (transaction.value.transaction_type_id != null) return
        for (const id of now.filter((tagId) => !before.includes(tagId))) {
            const type = typesStore.byId(tagById(id)?.default_transaction_type_id)
            if (!type || type.archived_at) continue
            typed.pickType(type.id)
            autoType.value = { tagId: id, typeId: type.id }
            return
        }
    },
)

// A tag that brought its default type opens "More details", so the type's fields are in view.
watch(autoType, (auto) => {
    if (auto && express.value) moreOpen.value = true
})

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
        kind: transaction.value.kind,
        from: transaction.value.kind === 'transfer' ? (transaction.value.from_tag_id ?? null) : null,
        to: transaction.value.kind === 'transfer' ? (transaction.value.to_tag_id ?? null) : null,
        splits: splitActive.value ? splitPayload() : null,
        fee: transaction.value.kind === 'transfer' ? feePayload() : null,
        location: transaction.value.location ? [transaction.value.location.lat, transaction.value.location.lng] : null,
        pending: pendingFiles.value.map((file) => `${file.name}:${file.size}`),
        readings: metricEntries.value.map((entry) => [
            entry.tracker.id,
            String(metricValues.value[entry.tracker.id]).trim(),
        ]),
    })

const snapshot = ref('')
const dirty = computed(() => snapshot.value !== '' && signature() !== snapshot.value)

const canSave = computed(
    () =>
        hasAmount.value &&
        dirty.value &&
        !transferProblem.value &&
        !splitIssue.value &&
        !metricIssue.value &&
        !transactionsStore.isLoading,
)

const saveKeys = /Mac|iPhone|iPad/.test(navigator.userAgent) ? '⌘S' : 'Ctrl+S'
const saveTip = computed(() => {
    if (!hasAmount.value) return 'Enter an amount to save'
    if (transferProblem.value) return transferProblem.value
    if (splitIssue.value) return splitIssue.value
    if (metricIssue.value) return metricIssue.value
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
    metricValues.value = {}
    transaction.value = blank()
    pendingFiles.value = []
    goalHint.value = ''
    locationRemoved.value = false
    keptTags.value = []
    keptFeeTag.value = null
    typeTouched.value = false
    autoType.value = null
    typed.load()
    snapshot.value = ''
}

// API shapes: splits as [{ tag_id, amount }] (null = no split), transfer extras as numbers / null.
const splitPayload = () =>
    splitTags.value.map((tag) => ({ tag_id: tag.id, amount: Number(transaction.value.splits[tag.id]) || 0 }))
const feePayload = () => {
    const { fee, received_amount: received, fee_tag_id: tagId, amount } = transaction.value
    const sent = Math.abs(Number(amount) || 0)
    return {
        fee: fee > 0 ? fee : null,
        received_amount: received > 0 && Math.abs(received - sent) >= 0.005 ? received : null,
        fee_tag_id: fee > 0 ? (tagId ?? null) : null,
    }
}

const load = (request) => {
    metricValues.value = {}
    goalHint.value = ''
    typeTouched.value = false
    autoType.value = null
    locationRemoved.value = false
    pendingFiles.value = []
    formKey.value += 1
    keptTags.value = []
    keptFeeTag.value = null
    closeSections()
    moreOpen.value = false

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
            kind: row.kind === 'transfer' ? 'transfer' : 'standard',
            from_tag_id: row.kind === 'transfer' ? (transferSides(row).from?.id ?? null) : null,
            to_tag_id: row.kind === 'transfer' ? (transferSides(row).to?.id ?? null) : null,
            split_on: splitParts(row).length > 0,
            splits: Object.fromEntries(splitParts(row).map(({ tag, amount }) => [tag.id, amount])),
            fee: row.kind === 'transfer' && transferFee(row) > 0 ? transferFee(row) : null,
            received_amount:
                row.kind === 'transfer' && Math.abs(transferReceived(row) - Math.abs(row.amount)) >= 0.005
                    ? transferReceived(row)
                    : null,
            fee_tag_id: feeTag(row)?.id ?? null,
        }
        keptTags.value = (row.tags ?? []).filter((tag) => tag.link_role !== 'fee')
        keptFeeTag.value = feeTag(row)
        // The fee category is not one of the transfer's tags in the form.
        if (row.kind === 'transfer') transaction.value.tags = keptTags.value.map((tag) => tag.id)
        typed.load({ amount: row.amount })
    } else if (request?.draft) {
        // Edit on an assistant Confirm card: a new (unsaved) transaction prefilled from the proposal.
        const d = request.draft
        const transfer = d.kind === 'transfer'
        const splits = Array.isArray(d.splits) ? d.splits : []
        transaction.value = {
            ...blank(),
            at: d.at || today.value,
            amount: d.amount ?? null,
            note: d.note ?? '',
            tags: Array.isArray(d.tag_ids) ? [...d.tag_ids] : [],
            transaction_type_id: d.transaction_type_id ?? null,
            data: { ...(d.fields ?? {}) },
            location: d.location ?? null,
            kind: transfer ? 'transfer' : 'standard',
            from_tag_id: transfer ? (d.from_tag_id ?? null) : null,
            to_tag_id: transfer ? (d.to_tag_id ?? null) : null,
            split_on: splits.length > 0,
            splits: Object.fromEntries(splits.map((part) => [part.tag_id, part.amount])),
            fee: transfer && d.fee > 0 ? d.fee : null,
            received_amount: transfer && d.received_amount != null ? d.received_amount : null,
            fee_tag_id: transfer ? (d.fee_tag_id ?? null) : null,
        }
        typed.load()
    } else if (request?.goal) {
        transaction.value = { ...blank(), tags: [...request.goal.tagIds] }
        typed.load()
        goalHint.value = `Counts toward “${request.goal.title}”: an expense adds to the goal, income takes from it.`
    } else {
        transaction.value = { ...blank(), at: request?.at || today.value }
        typed.load()
    }

    // Express starts on the account used last (part of the untouched form, so it doesn't count as an edit).
    if (!request?.transaction && narrow.value && expressAccountId.value == null) {
        const accountId = defaultAccountId(tagsStore.accounts, transactionsStore.transactions)
        if (accountId != null) transaction.value.tags = [...transaction.value.tags, accountId]
    }

    snapshot.value = signature()
    // A proposal from an assistant card is unsaved content: allow saving it unchanged.
    if (!request?.transaction && request?.draft) snapshot.value = '__agent_draft__'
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
        endAgentEdit()
    }, 250)
}

// Files pasted anywhere while this form is the top open dialog (Ctrl/Cmd+V) go to Attachments.
const attachmentField = ref(null)
const onPaste = (event) => {
    if (!dialogRef.value?.open || confirmDialog.open || transactionsStore.attachmentPreview) return
    const openDialogs = document.querySelectorAll('dialog[open]')
    if (openDialogs[openDialogs.length - 1] !== dialogRef.value) return
    const files = clipboardFiles(event.clipboardData)
    if (!files.length) return
    // Also keeps a copied file's path text out of the focused Note / Amount input.
    event.preventDefault()
    if (transactionsStore.isLoading || !attachmentField.value) return
    attachmentField.value.addFiles(files.map(nameClipboardFile))
    openSections.files = true
    if (express.value) moreOpen.value = true
}

const onKeydown = (event) => {
    if (event.key.toLowerCase() !== 's' || !(event.ctrlKey || event.metaKey)) return
    if (!dialogRef.value?.open || confirmDialog.open) return
    event.preventDefault()
    if (canSave.value) formRef.value?.requestSubmit()
}

onMounted(() => {
    window.addEventListener('keydown', onKeydown)
    window.addEventListener('paste', onPaste)
})
onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeydown)
    window.removeEventListener('paste', onPaste)
})

const handleSubmit = async () => {
    if (!canSave.value) return

    let payload
    if (isTransfer.value) {
        const { id, at, amount, note, location, from_tag_id, to_tag_id } = transaction.value
        payload = {
            at,
            amount: Math.abs(Number(amount)),
            note,
            location,
            kind: 'transfer',
            from_tag_id,
            to_tag_id,
            ...feePayload(),
        }
        if (id) payload.id = id
        if (!location) delete payload.location
    } else {
        const {
            kind: _kind,
            from_tag_id: _from,
            to_tag_id: _to,
            split_on: _splitOn,
            splits: _splits,
            fee: _fee,
            received_amount: _received,
            fee_tag_id: _feeTag,
            ...rest
        } = transaction.value
        payload = typed.payload(rest)
        // Always sent: null turns a split off (the backend keeps it only while it is sent or still fits).
        payload.splits = splitActive.value ? splitPayload() : null
        if (payload.transaction_type_id) payload.default_tags = false
        // Turning a transfer back into income/expense.
        if (isEdit.value && transferWas.value) payload.kind = 'standard'
    }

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
        if (ok && !isTransfer.value) await logReadings(metricDate.value)
    } finally {
        action.value = null
    }

    if (!ok) return
    markAgentEditSaved()
    if (payload.add_options) typesStore.fetch()
    if (!isTransfer.value && expressAccountId.value != null) rememberAccount(expressAccountId.value)

    snapshot.value = signature()
    dialogRef.value?.close()
}

// Each typed reading becomes a reading of its tracker, dated with the transaction. One that is already
// logged for that day with the same value is not added twice (re-saving an edit stays safe).
const logReadings = async (date) => {
    let logged = 0

    for (const { tracker, value } of metricEntries.value) {
        if (Number.isNaN(value)) continue
        if (tracker.readings?.some((row) => row.recorded_at === date && Number(row.value) === value)) continue
        if (await metricsStore.addReading(tracker.id, { value, recorded_at: date }, { quiet: true })) logged++
    }

    if (logged) toasts.success(logged === 1 ? 'Reading logged!' : `${logged} readings logged!`)
}

const handleDelete = async () => {
    const label = (transaction.value.note || '').trim()
    const okConfirm = await askConfirm({
        title: isTransfer.value ? 'Delete transfer?' : 'Delete transaction?',
        message: label
            ? `“${label}” will be deleted. This cannot be undone.`
            : `This ${isTransfer.value ? 'transfer' : 'transaction'} will be deleted. This cannot be undone.`,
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
