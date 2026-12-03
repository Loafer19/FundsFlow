<template>
    <PopoverMenu v-model="open" label="Recurring actions" panel-class="w-48 !p-1" root-class="inline-flex shrink-0">
        <template #trigger="{ toggle }">
            <button type="button" class="btn btn-ghost btn-square btn-sm" :aria-label="`Actions for ${name}`"
                aria-haspopup="menu" :aria-expanded="open" :disabled="Boolean(store.isLoading)" @click="toggle">
                <span v-if="store.isLoading === rule.id" class="loading loading-spinner loading-xs"></span>
                <Ellipsis v-else :size="20" />
            </button>
        </template>

        <ul class="menu w-full p-0" role="menu">
            <li role="none">
                <button type="button" role="menuitem" @click="run(() => $emit('edit'))">
                    <Pencil :size="16" />
                    Edit
                </button>
            </li>
            <li role="none">
                <button type="button" role="menuitem" @click="run(() => store.toggleActive(rule))">
                    <Pause v-if="rule.active" :size="16" />
                    <Play v-else :size="16" />
                    {{ rule.active ? 'Pause' : 'Resume' }}
                </button>
            </li>
            <li role="none">
                <button type="button" role="menuitem" class="text-error" @click="run(remove)">
                    <Trash2 :size="16" />
                    Delete
                </button>
            </li>
        </ul>
    </PopoverMenu>
</template>

<script setup>
import { Ellipsis, Pause, Pencil, Play, Trash2 } from '@lucide/vue'
import { ref } from 'vue'
import { askConfirm } from '../services/confirmDialog.js'
import { useRecurringTransactionsStore } from '../services/recurringTransactions.js'
import PopoverMenu from './PopoverMenu.vue'

const props = defineProps({
    rule: { type: Object, required: true },
    // Display name for the button label and the confirmation.
    name: { type: String, required: true },
})

defineEmits(['edit'])

const store = useRecurringTransactionsStore()
const open = ref(false)

const run = (action) => {
    open.value = false
    action()
}

const remove = async () => {
    const ok = await askConfirm({
        title: 'Delete recurring payment?',
        message: `“${props.name}” will be deleted. Payments already logged stay. This cannot be undone.`,
        actionLabel: 'Delete',
        danger: true,
    })

    if (ok) store.delete(props.rule.id)
}
</script>
