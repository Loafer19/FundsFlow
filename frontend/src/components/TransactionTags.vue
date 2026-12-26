<template>
    <div class="flex flex-wrap items-center gap-1.5"
        :aria-label="transfer ? 'Transfer ' + transferLabel(transaction) : undefined">
        <template v-if="transfer">
            <template v-for="(tag, index) in pair" :key="index">
                <ArrowLeftRight v-if="index === 1" :size="arrowSize" class="shrink-0 text-base-content/50" aria-hidden="true" />
                <component :is="clickable(tag) ? 'button' : 'span'" :type="clickable(tag) ? 'button' : undefined"
                    :class="[accountClass, clickable(tag) && accountHoverClass]"
                    data-tag-role="account"
                    :aria-label="clickable(tag) ? 'Open ' + tag.title + ' details' : undefined"
                    @click="clickable(tag) && $emit('open', tag)">
                    <span v-if="tag.emoji">{{ tag.emoji }}</span><span>{{ tag.title }}</span>
                </component>
            </template>
        </template>
        <template v-else>
            <template v-for="(entry, index) in ordered" :key="entry.tag.id ?? index">
                <span v-if="entry.dividerBefore" class="h-3.5 w-px shrink-0 bg-base-content/15 mx-0.5" aria-hidden="true" />
                <component :is="clickable(entry.tag) ? 'button' : 'span'" :type="clickable(entry.tag) ? 'button' : undefined"
                    :class="isAccount(entry.tag)
                        ? [accountClass, clickable(entry.tag) && accountHoverClass]
                        : [categoryClass, clickable(entry.tag) && categoryHoverClass]"
                    :data-tag-role="isAccount(entry.tag) ? 'account' : 'category'"
                    :aria-label="clickable(entry.tag) ? 'Open ' + entry.tag.title + ' details' : undefined"
                    @click="clickable(entry.tag) && $emit('open', entry.tag)">
                    <span v-if="entry.tag.emoji">{{ entry.tag.emoji }}</span><span>{{ entry.tag.title }}</span>
                    <span v-if="splitAmountOf(transaction, entry.tag) != null" class="tabular-nums opacity-70">{{
                        formatMoney(splitAmountOf(transaction, entry.tag)) }}</span>
                </component>
            </template>
        </template>
    </div>
</template>

<script setup>
import { ArrowLeftRight } from '@lucide/vue'
import { computed } from 'vue'
import { formatMoney } from '../services/formatters.js'
import { splitAmountOf } from '../services/splits.js'
import { useTagsStore } from '../services/tags.js'
import { transferLabel, transferSides } from '../services/transfers.js'

// Transaction tags as chips: accounts are neutral rectangular mini-cards, listed first and split
// from the round category pills by a hairline; transfers show from ⇄ to as two account mini-cards.
const props = defineProps({
    transaction: {
        type: Object,
        required: true,
    },
    transfer: {
        type: Boolean,
        default: false,
    },
    // Plain, non-clickable chips (print report, chips nested inside another button).
    readonly: {
        type: Boolean,
        default: false,
    },
    arrowSize: {
        type: Number,
        default: 14,
    },
    // Only the account mini-cards (compact lists that show categories separately, e.g. Recurring).
    accountsOnly: {
        type: Boolean,
        default: false,
    },
})

defineEmits(['open'])

const accountClass =
    'badge h-auto min-h-5 rounded-md border border-base-content/20 bg-base-100 px-1.5 gap-1 font-medium text-base-content shadow-xs'
const accountHoverClass =
    'cursor-pointer transition-colors hover:bg-base-200 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-base-content/40'
const categoryClass = 'badge badge-soft badge-info px-1 gap-1'
const categoryHoverClass =
    'cursor-pointer transition-colors hover:bg-info/25 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-info'

const tagsStore = useTagsStore()

// Nested tag copies carry their own role; fall back to the catalog for older payloads.
const isAccount = (tag) => {
    if (!tag) return false
    if (tag.role) return tag.role === 'account'
    if (tag.calc_balance != null) return Boolean(tag.calc_balance)
    return tagsStore.tags.find((item) => item.id === tag.id)?.role === 'account'
}

const clickable = (tag) => !props.readonly && Boolean(tag?.id)

const pair = computed(() => {
    const { from, to } = transferSides(props.transaction)
    return [from ?? { title: '?' }, to ?? { title: '?' }]
})

// Stable partition: accounts first, everything else after, original order kept within each group.
const ordered = computed(() => {
    const tags = props.transaction?.tags ?? []
    const accounts = tags.filter((tag) => isAccount(tag))
    const others = props.accountsOnly ? [] : tags.filter((tag) => !isAccount(tag))
    const divider = accounts.length > 0 && others.length > 0
    return [
        ...accounts.map((tag) => ({ tag, dividerBefore: false })),
        ...others.map((tag, index) => ({ tag, dividerBefore: divider && index === 0 })),
    ]
})
</script>
