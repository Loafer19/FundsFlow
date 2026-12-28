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

        <!-- Empty amount: explain how the fee works before anything is typed. -->
        <p v-if="sent <= 0" class="flex items-start gap-1.5 text-[11.5px] leading-snug text-base-content/60">
            <Info :size="13" class="mt-px shrink-0 opacity-80" aria-hidden="true" />
            <span>Fee is added on top of Amount (From pays Amount + Fee).</span>
        </p>

        <!-- Live balance flow: what leaves From and what arrives in To. -->
        <div v-else class="rounded-xl bg-base-200/70 px-2.5 pt-2 pb-[7px]" aria-label="Transfer summary" role="group">
            <div class="flex items-center gap-2">
                <div
                    class="flex min-w-0 flex-1 items-center justify-between gap-1.5 rounded-lg border border-base-300 bg-base-100 px-2 py-1.5 text-[12.5px]">
                    <span class="min-w-0 truncate">{{ name(from, 'From') }}</span>
                    <span class="shrink-0 font-bold tabular-nums whitespace-nowrap">&minus;{{ formatMoney(totalOut) }}</span>
                </div>
                <span class="shrink-0 opacity-55" aria-hidden="true">&rarr;</span>
                <div
                    class="flex min-w-0 flex-1 items-center justify-between gap-1.5 rounded-lg border border-base-300 bg-base-100 px-2 py-1.5 text-[12.5px]">
                    <span class="min-w-0 truncate">{{ name(to, 'To') }}</span>
                    <span class="shrink-0 font-bold tabular-nums whitespace-nowrap">+{{ formatMoney(receivedValue) }}</span>
                </div>
            </div>
            <p class="mt-1.5 text-[11.5px] leading-snug text-base-content/60 tabular-nums">{{ note }}</p>
        </div>

        <!-- One-click helpers: never applied automatically, so an exchange is never rewritten. -->
        <div v-if="canInclude || canUseDiff" class="flex flex-wrap gap-1.5">
            <button v-if="canInclude" type="button"
                class="btn btn-xs rounded-full font-semibold tabular-nums tooltip tooltip-top before:max-w-56 before:text-left"
                :data-tip="'From pays ' + formatMoney(sent) + ' in total; ' + name(to, 'To') + ' receives ' + formatMoney(round2(sent - feeValue))"
                @click="includeFee">
                Include in {{ formatMoney(sent) }}
            </button>
            <button v-if="canUseDiff" type="button"
                class="btn btn-xs rounded-full font-semibold tabular-nums tooltip tooltip-top before:max-w-56 before:text-left"
                :data-tip="'Count the ' + formatMoney(diff) + ' difference as the fee'" @click="useDiffAsFee">
                Use diff as fee ({{ formatMoney(diff) }})
            </button>
        </div>
    </div>
</template>

<script setup>
import { Info } from '@lucide/vue'
import { computed, nextTick, ref, watch } from 'vue'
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

const emit = defineEmits(['update:amount'])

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

const round2 = (value) => Math.round((Number(value) + Number.EPSILON) * 100) / 100
const same = (a, b) => Math.abs(a - b) < 0.005

const feeValue = computed(() => (fee.value > 0 ? Number(fee.value) : 0))
const receivedValue = computed(() => (received.value > 0 ? Number(received.value) : props.sent))
const receivedCustom = computed(() => received.value > 0 && !same(Number(received.value), props.sent))
const exchanged = computed(() => props.sent > 0 && receivedCustom.value)
const totalOut = computed(() => round2(props.sent + feeValue.value))
const diff = computed(() => round2(props.sent - receivedValue.value))

// After a one-click helper ran, the values are exactly what it produced; hide "Include" until the user
// changes Amount, Fee or Received again, so the fee is never subtracted twice by a second click.
const settled = ref(null)
const stateKey = () => props.sent + '|' + (fee.value ?? '') + '|' + (received.value ?? '')
watch(stateKey, (value) => {
    if (settled.value !== null && settled.value !== value) settled.value = null
})
// Recorded after the parent applied the new Amount, so the intermediate state never clears it.
const markSettled = async () => {
    await nextTick()
    settled.value = stateKey()
}
const isSettled = computed(() => settled.value !== null && settled.value === stateKey())

const canInclude = computed(
    () =>
        props.sent > 0 &&
        feeValue.value > 0 &&
        feeValue.value < props.sent &&
        !receivedCustom.value &&
        !isSettled.value,
)
const canUseDiff = computed(
    () => props.sent > 0 && feeValue.value === 0 && received.value > 0 && received.value < props.sent && diff.value > 0,
)

// Fee is taken out of Amount: From pays the typed Amount, To receives Amount − Fee.
const includeFee = () => {
    if (!canInclude.value) return
    const next = round2(props.sent - feeValue.value)
    received.value = null
    emit('update:amount', next)
    markSettled()
}

// The typed difference becomes the fee: From pays the typed Amount, To receives the typed Received amount.
const useDiffAsFee = () => {
    if (!canUseDiff.value) return
    const next = round2(Number(received.value))
    fee.value = diff.value
    received.value = null
    emit('update:amount', next)
    markSettled()
}

const note = computed(() => {
    const sentText = formatMoney(props.sent)
    if (exchanged.value) {
        const receivedText = formatMoney(receivedValue.value)
        const fx = 'Rate 1 : ' + rate(receivedValue.value / props.sent)
        return feeValue.value > 0
            ? 'Sent ' + sentText + ' + ' + formatMoney(feeValue.value) + ' fee · received ' + receivedText + ' · ' + fx
            : 'Received ' + receivedText + ' differs from sent ' + sentText + ' · ' + fx
    }
    if (feeValue.value > 0) return 'Sent ' + sentText + ' + ' + formatMoney(feeValue.value) + ' fee'
    return 'No fee · same amount received'
})

const name = (tag, fallback) => (tag ? [tag.emoji, tag.title].filter(Boolean).join(' ') : fallback)
const optionLabel = (tag) =>
    '\u00a0\u00a0'.repeat(tag.depth ?? 0) +
    [tag.emoji, tag.title].filter(Boolean).join(' ') +
    (tag.archived_at ? ' (archived)' : '')
const rate = (value) => (value >= 1 ? value.toFixed(2) : value.toPrecision(3))
</script>
