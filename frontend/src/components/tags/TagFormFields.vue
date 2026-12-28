<template>
    <div class="relative mb-4">
        <div class="flex items-end gap-3">
            <label class="block min-w-0 flex-1">
                <span class="mb-1.5 text-xs font-semibold">Title</span>
                <input type="text" v-model="form.title" placeholder="e.g. Groceries" aria-label="Title"
                    class="input w-full" maxlength="255" required autofocus />
            </label>
            <button type="button" class="btn btn-ghost btn-square text-2xl"
                :class="pickerOpen ? 'border-primary' : 'border-base-300'"
                :aria-label="pickerOpen ? 'Close emoji picker' : 'Choose emoji'" :aria-expanded="pickerOpen"
                @click="pickerOpen = !pickerOpen">
                {{ form.emoji || '🏷️' }}
            </button>
        </div>

        <!-- Floats over the fields below, so opening it does not push the form around. -->
        <div v-if="pickerOpen" class="absolute inset-x-0 top-full z-20 mt-1 overflow-hidden rounded-box border border-base-300 shadow-lg bg-base-100">
            <LazyEmojiPicker class="!mb-0" @select="setEmoji" />
        </div>
    </div>

    <div class="mb-4">
        <div class="mb-1.5 text-xs font-semibold">Parent</div>
        <details ref="parentDetails" class="rounded-box border border-base-300">
            <summary class="flex cursor-pointer items-center gap-2 px-3 py-2 text-sm">
                <template v-if="parentTag">
                    <span>{{ parentTag.emoji }}</span>
                    <span class="min-w-0 flex-1 truncate">{{ parentTag.title }}</span>
                </template>
                <span v-else class="flex-1 text-base-content/70">No parent</span>
            </summary>
            <div class="px-3 pt-1">
                <button v-if="parentTag" type="button" class="btn btn-ghost btn-xs mb-2" @click="pickParent([])">
                    <X :size="14" />
                    Remove parent
                </button>
                <TagPicker v-model="parentIds" single :exclude-ids="excludeIds" @update:model-value="pickParent" />
            </div>
        </details>
    </div>

    <div class="mb-4">
        <div class="mb-1.5 flex items-center gap-1 text-xs font-semibold">
            Role
            <span class="tooltip tooltip-top before:max-w-56 before:text-left font-normal" :data-tip="roleHint" tabindex="0"
                role="img" :aria-label="roleHint">
                <Info :size="14" class="text-base-content/60" />
            </span>
        </div>
        <SegmentedControl v-model="role" block size="sm" label="Tag role" :options="roleOptions" />
        <p class="mt-1.5 text-xs text-base-content/60">
            {{ role === 'account'
                ? 'A card, cash or a jar: it gets a balance in Analytics and can send or receive transfers.'
                : 'Labels what money was spent on or came from.' }}
        </p>
    </div>

    <div v-if="role === 'account' && currentBalance !== null" class="mb-4 flex items-center justify-between gap-3 rounded-box bg-base-200/60 px-3 py-2.5"
        aria-readonly="true">
        <span class="flex min-w-0 items-center gap-1 text-xs font-semibold">
            Current balance
            <span class="tooltip tooltip-top before:max-w-56 before:text-left font-normal" :data-tip="balanceHint"
                tabindex="0" role="img" :aria-label="balanceHint">
                <Info :size="14" class="text-base-content/60" />
            </span>
        </span>
        <span class="shrink-0 text-base font-semibold tabular-nums whitespace-nowrap"
            :class="currentBalance < 0 ? 'text-error' : ''">{{ formatMoney(currentBalance) }}</span>
    </div>

    <label class="mb-4 block">
        <span class="mb-1.5 block text-xs font-semibold">Default type</span>
        <select v-model="defaultType" aria-label="Default type" class="select w-full">
            <option :value="null">None</option>
            <option v-for="type in typeOptions" :key="type.id" :value="type.id">
                {{ type.emoji }} {{ type.name }}{{ type.archived_at ? ' (archived)' : '' }}
            </option>
        </select>
        <span class="mt-1.5 block text-xs text-base-content/60">
            Auto-select this type when you pick this tag on a new transaction.
        </span>
    </label>

    <div v-if="role === 'account'" class="mb-4 block">
        <span class="mb-1.5 block text-xs font-semibold">Initial balance</span>
        <MoneyInput v-model="initialBalance" allow-negative class="w-full" label="Initial balance" placeholder="0" />
        <span class="mt-1.5 block text-xs text-base-content/60">
            Money on it before your first transaction here (can be negative, e.g. a credit card). Counts in All time
            balances.
        </span>
    </div>
</template>

<script setup>
import { Info, Tag as TagIcon, Wallet, X } from '@lucide/vue'
import { computed, ref } from 'vue'
import { formatMoney } from '../../services/formatters.js'
import { useTagsStore } from '../../services/tags.js'
import { useTransactionsStore } from '../../services/transactions.js'
import { useTransactionTypesStore } from '../../services/transactionTypes.js'
import { balanceDelta } from '../../services/transfers.js'
import LazyEmojiPicker from '../LazyEmojiPicker.js'
import MoneyInput from '../MoneyInput.vue'
import SegmentedControl from '../SegmentedControl.vue'
import TagPicker from '../TagPicker.vue'

defineProps({
    // A tag cannot become its own parent (nor sit under one of its children).
    excludeIds: { type: Array, default: () => [] },
})

const form = defineModel({ type: Object, required: true })
const tagsStore = useTagsStore()
const transactionsStore = useTransactionsStore()
const typesStore = useTransactionTypesStore()

// Active types, plus an archived one this tag already has (so it still shows as picked).
const typeOptions = computed(() => {
    const current = typesStore.byId(form.value.default_transaction_type_id)
    return current?.archived_at ? [...typesStore.active, current] : typesStore.active
})
const defaultType = computed({
    get: () => form.value.default_transaction_type_id ?? null,
    set: (value) => {
        form.value.default_transaction_type_id = value == null ? null : Number(value)
    },
})

// Read-only all-time balance, computed like Analytics “Balances Per Tag”:
// initial balance + standard transactions + transfers in − transfers out, including sub-tags.
const balanceHint =
    'All time: initial balance + this account’s transactions + transfers in − transfers out (as in Balances Per Tag)'
const currentBalance = computed(() => {
    const id = form.value.id
    if (!id) return null
    const saved = tagsStore.tags.find((tag) => tag.id === id)
    if (saved?.role !== 'account') return null

    const ids = tagsStore.descendantIds(id)
    let balance = balanceDelta(transactionsStore.transactions, ids)
    for (const sub of ids) balance += Number(tagsStore.tags.find((tag) => tag.id === sub)?.initial_balance) || 0

    return balance
})

const roleHint =
    'Accounts show a balance in Analytics (initial balance + their transactions + transfers) and can move money to each other with a Transfer'
const roleOptions = [
    { value: 'category', label: 'Category', icon: TagIcon },
    { value: 'account', label: 'Account', icon: Wallet },
]

// Back to a category: no starting balance.
const role = computed({
    get: () => (form.value.role === 'account' ? 'account' : 'category'),
    set: (value) => {
        form.value.role = value
        if (value !== 'account') form.value.initial_balance = null
    },
})
const initialBalance = computed({
    get: () => {
        const raw = form.value.initial_balance
        return raw === '' || raw == null || Number.isNaN(Number(raw)) ? null : Number(raw)
    },
    set: (value) => {
        form.value.initial_balance = value == null || Number.isNaN(Number(value)) ? null : Number(value)
    },
})

// The picker is mounted only while open (it is a separate chunk).
const pickerOpen = ref(false)
const setEmoji = (emoji) => {
    form.value.emoji = emoji.native
    pickerOpen.value = false
}

const parentDetails = ref(null)
const parentIds = computed({
    get: () => (form.value.parent_id ? [form.value.parent_id] : []),
    set: (ids) => {
        form.value.parent_id = ids[0] ?? ''
    },
})
const parentTag = computed(() => tagsStore.tags.find((item) => item.id === form.value.parent_id) ?? null)

const pickParent = (ids) => {
    form.value.parent_id = ids[0] ?? ''
    if (parentDetails.value) parentDetails.value.open = false
}
</script>
