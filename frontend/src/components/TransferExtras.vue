<template>
    <!-- A transfer's exchange and fee as compact chips beside its amount: "→ 1 000" "+50 fee". Nothing for a plain transfer. -->
    <span v-if="exchanged || fee"
        class="tooltip tooltip-right inline-flex flex-wrap items-center gap-1 whitespace-nowrap text-[11px] leading-tight tabular-nums"
        :data-tip="tip" :aria-label="tip">
        <span v-if="exchanged" :class="chipClass">→ {{ formatMoney(received) }}</span>
        <span v-if="fee" :class="chipClass">+{{ formatMoney(fee) }} fee</span>
    </span>
</template>

<script setup>
import { computed } from 'vue'
import { formatMoney } from '../services/formatters.js'
import { feeTag, transferDebited, transferFee, transferReceived } from '../services/splits.js'
import { transferSides } from '../services/transfers.js'

const chipClass =
    'badge badge-sm h-5 rounded-md border border-base-content/20 bg-base-200/70 px-1.5 font-medium text-base-content/80'

const props = defineProps({
    transaction: { type: Object, required: true },
})

const sent = computed(() => Math.abs(Number(props.transaction.amount) || 0))
const fee = computed(() => transferFee(props.transaction))
const received = computed(() => transferReceived(props.transaction))
const exchanged = computed(() => Math.abs(received.value - sent.value) >= 0.005)

const name = (tag) => (tag ? [tag.emoji, tag.title].filter(Boolean).join(' ') : '?')
const tip = computed(() => {
    const { from, to } = transferSides(props.transaction)
    const parts = [`Sent ${formatMoney(sent.value)} from ${name(from)}`]
    if (fee.value) {
        const category = feeTag(props.transaction)
        parts.push(
            `fee ${formatMoney(fee.value)}${category ? ` (${name(category)})` : ''}, total out ${formatMoney(transferDebited(props.transaction))}`,
        )
    }
    parts.push(`received ${formatMoney(received.value)} in ${name(to)}`)
    if (exchanged.value && sent.value > 0) parts.push(`rate 1 : ${rate(received.value / sent.value)}`)
    return parts.join(' · ')
})

const rate = (value) => (value >= 1 ? value.toFixed(2) : value.toPrecision(3))
</script>
