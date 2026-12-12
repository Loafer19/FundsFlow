<template>
    <!-- A transfer's fee (on top of the amount sent, with an optional category) and a different received amount. -->
    <div class="flex flex-col gap-2">
        <div class="grid grid-cols-2 gap-2">
            <label class="min-w-0">
                <span class="mb-1 block text-xs text-base-content/60">Fee</span>
                <MoneyInput v-model="fee" class="w-full" label="Fee" placeholder="0" />
            </label>
            <label class="min-w-0">
                <span class="mb-1 block text-xs text-base-content/60">Received amount</span>
                <MoneyInput v-model="received" class="w-full" label="Received amount"
                    :placeholder="sent > 0 ? formatMoney(sent) : 'Same as sent'" />
            </label>
        </div>

        <label v-if="fee > 0" class="block">
            <span class="mb-1 block text-xs text-base-content/60">Fee category</span>
            <select v-model="feeTagId" class="select select-sm w-full" aria-label="Fee category">
                <option :value="null">No category</option>
                <option v-for="tag in categories" :key="tag.id" :value="tag.id">{{ optionLabel(tag) }}</option>
            </select>
            <span class="mt-1 block text-xs text-base-content/60">
                Optional: assign a category to count this fee as an expense.
            </span>
        </label>

        <ul v-if="sent > 0" class="rounded-box bg-base-200/60 px-2.5 py-2 text-xs text-base-content/70 tabular-nums"
            aria-label="Transfer summary">
            <li>Sent from {{ name(from) }}: <span class="font-semibold text-base-content">{{ formatMoney(sent) }}</span></li>
            <li v-if="fee > 0">
                Fee: <span class="font-semibold text-base-content">{{ formatMoney(fee) }}</span>
                (charged from {{ name(from) }}, total out {{ formatMoney(sent + fee) }})
            </li>
            <li>
                Received in {{ name(to) }}:
                <span class="font-semibold text-base-content">{{ formatMoney(receivedValue) }}</span>
            </li>
            <li v-if="exchanged">Rate: 1 : {{ rate(receivedValue / sent) }} · 1 : {{ rate(sent / receivedValue) }}</li>
        </ul>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { formatMoney } from '../services/formatters.js'
import { useTagsStore } from '../services/tags.js'
import MoneyInput from './MoneyInput.vue'

const props = defineProps({
    /** Amount sent (positive). */
    sent: { type: Number, default: 0 },
    from: { type: Object, default: null },
    to: { type: Object, default: null },
    /** Tag already on the transfer as its fee category (kept even if archived since). */
    keepFeeTag: { type: Object, default: null },
})

const fee = defineModel('fee', { type: Number, default: null })
const received = defineModel('received', { type: Number, default: null })
const feeTagId = defineModel('feeTagId', { type: Number, default: null })

const tagsStore = useTagsStore()
const categories = computed(() => {
    const list = tagsStore.list().filter((tag) => tag.role !== 'account')
    const kept = props.keepFeeTag
    if (kept && !list.some((tag) => tag.id === kept.id)) list.push({ ...kept, depth: 0 })
    return list
})

const receivedValue = computed(() => (received.value > 0 ? received.value : props.sent))
const exchanged = computed(() => props.sent > 0 && Math.abs(receivedValue.value - props.sent) >= 0.005)

const name = (tag) => (tag ? [tag.emoji, tag.title].filter(Boolean).join(' ') : 'the account')
const optionLabel = (tag) =>
    '\u00a0\u00a0'.repeat(tag.depth ?? 0) +
    [tag.emoji, tag.title].filter(Boolean).join(' ') +
    (tag.archived_at ? ' (archived)' : '')
const rate = (value) => (value >= 1 ? value.toFixed(2) : value.toPrecision(3))
</script>
