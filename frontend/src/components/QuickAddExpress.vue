<template>
    <!-- Phones, new transaction: the most used categories as big tiles, then account + date pills. -->
    <div class="mb-3 flex flex-col gap-3">
        <section v-if="!transfer && tags.length" aria-labelledby="quick_add_categories">
            <div class="mb-1.5 flex items-baseline justify-between gap-2">
                <h3 id="quick_add_categories" class="text-xs font-semibold text-base-content/60">Frequent categories</h3>
                <span class="text-[11px] text-base-content/40">Most used</span>
            </div>
            <div class="grid grid-cols-3 gap-2">
                <button v-for="tag in tags" :key="tag.id" type="button" data-quick-tag
                    class="relative flex min-h-[4.25rem] min-w-0 flex-col items-center justify-center gap-1 rounded-box border px-1.5 py-2 transition-colors"
                    :class="isPicked(tag) ? 'border-primary bg-primary/15 ring-1 ring-primary' : 'border-base-300 bg-base-100 active:bg-base-200'"
                    :aria-pressed="isPicked(tag)" :aria-label="label(tag)" @click="$emit('toggle-tag', tag.id)">
                    <span v-if="isPicked(tag)"
                        class="absolute -right-1.5 -top-1.5 grid size-5 place-items-center rounded-full bg-primary text-primary-content shadow-sm"
                        aria-hidden="true">
                        <Check :size="12" :stroke-width="3" />
                    </span>
                    <span class="text-2xl leading-none" aria-hidden="true">{{ tag.emoji || '🏷️' }}</span>
                    <span class="max-w-full truncate text-xs font-medium">{{ tag.title }}</span>
                </button>
            </div>
        </section>

        <div class="grid gap-2" :class="transfer ? 'grid-cols-1' : 'grid-cols-2'">
            <button v-if="!transfer" type="button" class="btn btn-sm h-10 min-w-0 justify-start gap-1.5 border-base-300 bg-base-100 font-medium"
                :aria-expanded="accountsOpen" aria-controls="quick_add_accounts" :aria-label="`Account: ${account ? account.title : 'None'}`"
                @click="accountsOpen = !accountsOpen">
                <span v-if="account" class="shrink-0" aria-hidden="true">{{ account.emoji || '💳' }}</span>
                <Wallet v-else :size="16" class="shrink-0 opacity-60" />
                <span class="min-w-0 flex-1 truncate text-left" :class="account ? '' : 'text-base-content/50'">{{ account ? account.title : 'No account' }}</span>
                <ChevronDown :size="14" class="shrink-0 opacity-50 transition-transform" :class="accountsOpen ? 'rotate-180' : ''" />
            </button>

            <label class="btn btn-sm relative h-10 min-w-0 justify-start gap-1.5 border-base-300 bg-base-100 font-medium">
                <CalendarDays :size="16" class="shrink-0 opacity-70" />
                <span class="min-w-0 truncate">{{ dateLabel }}</span>
                <!-- Invisible native picker over the pill: a tap opens the OS date sheet. -->
                <input type="date" class="absolute inset-0 cursor-pointer opacity-0" :value="date" aria-label="Transaction date"
                    @click="openPicker" @change="pickDate($event.target.value)" />
            </label>
        </div>

        <div v-if="accountsOpen && !transfer" id="quick_add_accounts" class="flex flex-wrap gap-1.5" role="radiogroup"
            aria-label="Account">
            <button v-for="tag in accounts" :key="tag.id" type="button" role="radio" class="btn btn-sm"
                :class="tag.id === accountId ? 'btn-primary' : 'btn-ghost border-base-300'" :aria-checked="tag.id === accountId"
                @click="pickAccount(tag.id)">
                <span aria-hidden="true">{{ tag.emoji || '💳' }}</span>{{ tag.title }}
            </button>
            <button type="button" role="radio" class="btn btn-sm" :class="accountId == null ? 'btn-neutral' : 'btn-ghost border-base-300'"
                :aria-checked="accountId == null" @click="pickAccount(null)">
                None
            </button>
        </div>
    </div>
</template>

<script setup>
import { CalendarDays, Check, ChevronDown, Wallet } from '@lucide/vue'
import { computed, ref } from 'vue'
import { today } from '../services/clock.js'
import { formatDate, parseLocalDate, toLocalDateStr } from '../services/formatters.js'
import { haptic } from '../services/telegramWebApp.js'

const props = defineProps({
    /** Frequent category tags (up to 6). */
    tags: { type: Array, default: () => [] },
    /** Tag ids on the transaction. */
    selected: { type: Array, default: () => [] },
    /** Account tags to choose from. */
    accounts: { type: Array, default: () => [] },
    accountId: { type: Number, default: null },
    /** 'YYYY-MM-DD' (or an ISO datetime). */
    date: { type: String, default: '' },
    /** Transfers have their own account sides: only the date pill is shown. */
    transfer: { type: Boolean, default: false },
})

const emit = defineEmits(['toggle-tag', 'update:accountId', 'update:date'])

const accountsOpen = ref(false)
const account = computed(() => props.accounts.find((tag) => tag.id === props.accountId) ?? null)
const isPicked = (tag) => props.selected.includes(tag.id)
const label = (tag) => [tag.emoji, tag.title].filter(Boolean).join(' ')

const dateLabel = computed(() => {
    const value = toLocalDateStr(props.date)
    if (!value) return 'Pick a date'
    const shown = formatDate(parseLocalDate(value))
    if (value === today.value) return `Today · ${shown}`
    const yesterday = parseLocalDate(today.value)
    yesterday.setDate(yesterday.getDate() - 1)
    return value === toLocalDateStr(yesterday) ? `Yesterday · ${shown}` : shown
})

const pickAccount = (id) => {
    haptic.select()
    emit('update:accountId', id)
    accountsOpen.value = false
}

const pickDate = (value) => {
    if (!value) return
    haptic.select()
    emit('update:date', value)
}

const openPicker = (event) => {
    try {
        event.target.showPicker?.()
    } catch {
        // Not allowed here (e.g. cross-origin iframe): the native input still opens on tap.
    }
}
</script>
