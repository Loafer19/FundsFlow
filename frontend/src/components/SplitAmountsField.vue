<template>
    <!-- Category split: with 2+ category tags picked, each can get its own part of the amount. -->
    <div v-if="tags.length >= 2" class="mt-3 rounded-box border border-base-300 bg-base-200/40 p-2">
        <label class="flex cursor-pointer items-center gap-2">
            <input v-model="enabled" type="checkbox" class="toggle toggle-primary toggle-sm" aria-label="Split amount" />
            <Split :size="14" class="opacity-70" aria-hidden="true" />
            <span class="text-sm font-medium">Split amount</span>
            <span v-if="!enabled" class="truncate text-xs text-base-content/60">Give each tag its own part</span>
        </label>

        <div class="grid transition-[grid-template-rows] duration-200" :class="enabled ? 'grid-rows-[1fr]' : 'grid-rows-[0fr]'">
            <div class="overflow-hidden">
                <div v-if="enabled" class="flex flex-col gap-2 pt-2">
                    <div v-for="tag in tags" :key="tag.id" class="flex items-center gap-2">
                        <span class="badge badge-info badge-soft min-w-0 flex-1 justify-start gap-1 px-1.5">
                            <span>{{ tag.emoji }}</span><span class="truncate">{{ tag.title }}</span>
                        </span>
                        <MoneyInput v-model="parts[tag.id]" class="w-32 shrink-0" input-class="input-sm"
                            :label="`Amount for ${tag.title}`" placeholder="0" />
                    </div>

                    <div class="flex items-center justify-between gap-2 text-xs">
                        <span role="status" class="tabular-nums" :class="statusClass">{{ statusText }}</span>
                        <button type="button" class="btn btn-ghost btn-xs" :disabled="!(remaining > 0.004)" @click="fill">
                            Fill remaining
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { Split } from '@lucide/vue'
import { computed } from 'vue'
import { formatMoney } from '../services/formatters.js'
import { splitRemaining } from '../services/splits.js'
import MoneyInput from './MoneyInput.vue'

const props = defineProps({
    /** The picked category tags (accounts never get a part). */
    tags: { type: Array, required: true },
    /** |amount| of the transaction. */
    total: { type: Number, default: 0 },
})

const enabled = defineModel('enabled', { type: Boolean, default: false })
/** { [tagId]: number | null } */
const parts = defineModel({ type: Object, required: true })

const remaining = computed(() => splitRemaining(parts.value, props.tags, props.total))

const statusText = computed(() => {
    if (remaining.value < -0.004) return `Over by ${formatMoney(-remaining.value)}`
    if (remaining.value > 0.004) {
        const empty = props.tags.every((tag) => !(Number(parts.value[tag.id]) > 0))
        return empty
            ? "Enter each tag's part of " + formatMoney(props.total)
            : formatMoney(remaining.value) + ' of ' + formatMoney(props.total) + ' not assigned yet'
    }
    return 'Fully split'
})
const statusClass = computed(() =>
    remaining.value < -0.004 ? 'text-error' : remaining.value > 0.004 ? 'text-base-content/60' : 'text-success',
)

// The rest goes to the first tag without a part (or onto the last one).
const fill = () => {
    const target = props.tags.find((tag) => !(Number(parts.value[tag.id]) > 0)) ?? props.tags.at(-1)
    if (!target) return
    const current = Number(parts.value[target.id]) || 0
    parts.value = { ...parts.value, [target.id]: Math.round((current + remaining.value) * 100) / 100 }
}
</script>
