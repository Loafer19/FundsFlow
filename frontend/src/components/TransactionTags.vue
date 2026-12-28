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
            <template v-for="(entry, index) in accountEntries" :key="entry.tag.id ?? 'account-' + index">
                <component :is="clickable(entry.tag) ? 'button' : 'span'" :type="clickable(entry.tag) ? 'button' : undefined"
                    :class="[accountClass, clickable(entry.tag) && accountHoverClass]"
                    data-tag-role="account"
                    :aria-label="clickable(entry.tag) ? 'Open ' + entry.tag.title + ' details' : undefined"
                    @click="clickable(entry.tag) && $emit('open', entry.tag)">
                    <span v-if="entry.tag.emoji">{{ entry.tag.emoji }}</span><span>{{ entry.tag.title }}</span>
                </component>
            </template>
            <span v-if="!splitShown && accountEntries.length && categoryEntries.length"
                class="h-3.5 w-px shrink-0 bg-base-content/15 mx-0.5" aria-hidden="true" />
            <!-- Split categories: segmented pills (name | amount) with a thin proportion bar underneath.
                 The hairline sits just before the split block (absolute), so it never ends up alone at the end
                 of a line when the block wraps, and when the block wraps onto its own line under the account
                 the hairline falls outside that line. On phones (below sm) it is hidden. -->
            <span v-if="splitShown" class="relative inline-flex min-w-0 max-w-full items-start"
                :class="accountEntries.length && 'sm:ms-3'" data-split-block>
                <!-- Drawn just before the block instead of as a flex item, so when the block wraps onto its own
                     line (under the account) the hairline falls outside the line and is not seen. -->
                <span v-if="accountEntries.length"
                    class="absolute end-full top-0 me-1.5 flex h-6 items-center max-sm:hidden" aria-hidden="true">
                    <span class="h-3.5 w-px bg-base-content/15" />
                </span>
                <span class="inline-flex min-w-0 max-w-full flex-col items-stretch gap-1">
                    <span class="flex flex-wrap items-center gap-1.5">
                        <template v-for="(entry, index) in categoryEntries" :key="entry.tag.id ?? 'category-' + index">
                            <component :is="clickable(entry.tag) ? 'button' : 'span'" :type="clickable(entry.tag) ? 'button' : undefined"
                                v-if="entry.split != null"
                                :class="[splitPillClass, clickable(entry.tag) && splitPillHoverClass]"
                                data-tag-role="category" data-split-pill
                                :aria-label="clickable(entry.tag) ? 'Open ' + entry.tag.title + ' details' : undefined"
                                @click="clickable(entry.tag) && $emit('open', entry.tag)">
                                <span class="inline-flex items-center gap-1 ps-1.5 pe-2">
                                    <span v-if="entry.tag.emoji">{{ entry.tag.emoji }}</span><span>{{ entry.tag.title }}</span>
                                </span>
                                <span class="inline-flex items-center border-s border-info/30 bg-info/15 px-2 font-semibold tabular-nums">{{ formatMoney(entry.split) }}</span>
                            </component>
                            <component :is="clickable(entry.tag) ? 'button' : 'span'" :type="clickable(entry.tag) ? 'button' : undefined"
                                v-else
                                :class="[categoryClass, clickable(entry.tag) && categoryHoverClass]"
                                data-tag-role="category"
                                :aria-label="clickable(entry.tag) ? 'Open ' + entry.tag.title + ' details' : undefined"
                                @click="clickable(entry.tag) && $emit('open', entry.tag)">
                                <span v-if="entry.tag.emoji">{{ entry.tag.emoji }}</span><span>{{ entry.tag.title }}</span>
                            </component>
                        </template>
                    </span>
                    <span v-if="barSegments.length" class="flex h-1 w-full gap-0.5" role="img"
                        :aria-label="barLabel" data-split-bar>
                        <span v-for="segment in barSegments" :key="segment.key"
                            class="tooltip tooltip-top block h-full min-w-[3px] first:rounded-s-full last:rounded-e-full"
                            :style="{ flexGrow: segment.amount, flexBasis: '0px', backgroundColor: segment.color }"
                            :data-tip="segment.title" />
                    </span>
                </span>
            </span>
            <template v-else>
                <template v-for="(entry, index) in categoryEntries" :key="entry.tag.id ?? 'category-' + index">
                    <component :is="clickable(entry.tag) ? 'button' : 'span'" :type="clickable(entry.tag) ? 'button' : undefined"
                        :class="[categoryClass, clickable(entry.tag) && categoryHoverClass]"
                        data-tag-role="category"
                        :aria-label="clickable(entry.tag) ? 'Open ' + entry.tag.title + ' details' : undefined"
                        @click="clickable(entry.tag) && $emit('open', entry.tag)">
                        <span v-if="entry.tag.emoji">{{ entry.tag.emoji }}</span><span>{{ entry.tag.title }}</span>
                    </component>
                </template>
            </template>
        </template>
    </div>
</template>

<script setup>
import { ArrowLeftRight } from '@lucide/vue'
import { computed } from 'vue'
import { formatMoney } from '../services/formatters.js'
import { splitAmountOf } from '../services/splits.js'
import { tagColor } from '../services/tagColors.js'
import { useTagsStore } from '../services/tags.js'
import { transferLabel, transferSides } from '../services/transfers.js'

// Transaction tags as chips: accounts are neutral rectangular mini-cards, listed first and split
// from the round category pills by a hairline; transfers show from ⇄ to as two account mini-cards.
// A category split shows each category as a segmented pill (name | amount) and, under the pills,
// a thin bar of the categories' shares.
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
// Same height and type size as the category badge; the amount sits in its own tinted segment.
const splitPillClass =
    'badge badge-soft badge-info h-6 overflow-hidden rounded-full p-0 gap-0 whitespace-nowrap ring-1 ring-info/15 ring-inset'
const splitPillHoverClass =
    'cursor-pointer transition-colors hover:bg-info/20 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-info'

// Theme-aware fallbacks for bar segments of tags without an id.
const FALLBACK_BAR_COLORS = [
    'var(--color-info)',
    'var(--color-primary)',
    'var(--color-secondary)',
    'var(--color-accent)',
    'var(--color-success)',
    'var(--color-warning)',
]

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
const accountEntries = computed(() =>
    (props.transaction?.tags ?? []).filter((tag) => isAccount(tag)).map((tag) => ({ tag })),
)

const categoryEntries = computed(() =>
    props.accountsOnly
        ? []
        : (props.transaction?.tags ?? [])
              .filter((tag) => !isAccount(tag))
              .map((tag) => ({ tag, split: splitAmountOf(props.transaction, tag) })),
)

const splitShown = computed(() => categoryEntries.value.some((entry) => entry.split != null))

const numericId = (tag) => {
    if (typeof tag?.id === 'number') return tag.id
    if (typeof tag?.id === 'string' && tag.id.trim() !== '' && Number.isFinite(Number(tag.id))) return Number(tag.id)
    return null
}

// Bar only for 2+ split categories with positive parts; shares are of the split parts' sum.
const barSegments = computed(() => {
    if (!splitShown.value) return []
    const parts = categoryEntries.value.filter((entry) => entry.split != null && entry.split > 0)
    const sum = parts.reduce((total, entry) => total + entry.split, 0)
    if (parts.length < 2 || !(sum > 0)) return []
    return parts.map((entry, index) => {
        const id = numericId(entry.tag)
        const percent = Math.round((entry.split / sum) * 100)
        return {
            key: entry.tag.id ?? index,
            amount: entry.split,
            color: id == null ? FALLBACK_BAR_COLORS[index % FALLBACK_BAR_COLORS.length] : tagColor(id),
            title: `${entry.tag.title}: ${formatMoney(entry.split)} (${percent}%)`,
        }
    })
})

const barLabel = computed(() => 'Split: ' + barSegments.value.map((segment) => segment.title).join(', '))
</script>
