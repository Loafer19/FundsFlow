<template>
    <fieldset class="fieldset py-0 mb-4">
        <legend class="fieldset-legend pb-1">Accounts</legend>
        <div class="flex items-end gap-2">
            <label class="min-w-0 flex-1">
                <span class="mb-1 block text-xs text-base-content/60">From</span>
                <select v-model="from" class="select w-full" aria-label="From account" :required="required">
                    <option :value="null" disabled>Pick an account</option>
                    <option v-for="tag in options" :key="tag.id" :value="tag.id" :disabled="tag.id === to">
                        {{ optionLabel(tag) }}
                    </option>
                </select>
            </label>
            <div class="tooltip tooltip-top" data-tip="Swap">
                <button type="button" class="btn btn-ghost btn-square border-base-300" aria-label="Swap accounts"
                    :disabled="from == null && to == null" @click="swap">
                    <ArrowLeftRight :size="18" />
                </button>
            </div>
            <label class="min-w-0 flex-1">
                <span class="mb-1 block text-xs text-base-content/60">To</span>
                <select v-model="to" class="select w-full" aria-label="To account" :required="required">
                    <option :value="null" disabled>Pick an account</option>
                    <option v-for="tag in options" :key="tag.id" :value="tag.id" :disabled="tag.id === from">
                        {{ optionLabel(tag) }}
                    </option>
                </select>
            </label>
        </div>
        <p v-if="tagsStore.accounts.length < 2" class="mt-2 text-xs text-warning" role="status">
            A transfer needs two account tags. Open Tags and set a tag's role to Account (a card, cash, a jar).
        </p>
        <p v-else-if="from != null && from === to" class="mt-2 text-xs text-error" role="alert">
            Pick two different accounts.
        </p>
    </fieldset>
</template>

<script setup>
import { ArrowLeftRight } from '@lucide/vue'
import { computed } from 'vue'
import { useTagsStore } from '../services/tags.js'
import { haptic } from '../services/telegramWebApp.js'

const props = defineProps({
    /** Tags already on the row being edited: an archived or demoted account stays pickable. */
    keep: { type: Array, default: () => [] },
    required: { type: Boolean, default: true },
})

const from = defineModel('from', { default: null })
const to = defineModel('to', { default: null })

const tagsStore = useTagsStore()

const options = computed(() => {
    const list = [...tagsStore.accounts]
    for (const tag of props.keep) {
        if (!tag || list.some((item) => item.id === tag.id)) continue
        if (tag.id !== from.value && tag.id !== to.value) continue
        list.push(tagsStore.tags.find((item) => item.id === tag.id) ?? tag)
    }
    return list
})

const optionLabel = (tag) => {
    const label = [tag.emoji, tag.title].filter(Boolean).join(' ')
    if (tag.archived_at) return label + ' (archived)'
    if (tag.role && tag.role !== 'account') return label + ' (not an account)'
    return label
}

const swap = () => {
    const before = from.value
    from.value = to.value
    to.value = before
    haptic.select()
}
</script>
