<template>
    <dialog ref="dialogRef" class="modal" aria-labelledby="confirm_dialog_title" @close="onClose">
        <div class="modal-box max-w-sm">
            <ModalHeader title-id="confirm_dialog_title" :icon="confirmDialog.danger ? TriangleAlert : CircleAlert">
                {{ confirmDialog.title }}
            </ModalHeader>

            <p class="text-sm text-base-content/70" :class="confirmDialog.confirmText ? 'mb-4' : 'mb-6'">{{ confirmDialog.message }}</p>

            <form v-if="confirmDialog.confirmText" id="confirm_dialog_form" class="mb-6" @submit.prevent="confirm">
                <label class="block text-sm font-medium mb-2" for="confirm_dialog_input">
                    {{ confirmDialog.confirmHint || 'Type to confirm' }}
                </label>
                <input id="confirm_dialog_input" v-model="typed" type="text" class="input w-full" autocomplete="off"
                    autocapitalize="off" spellcheck="false" :placeholder="confirmDialog.confirmText" />
            </form>

            <div class="flex justify-end gap-2">
                <button type="button" class="btn btn-ghost" @click="cancel">Cancel</button>
                <button type="button" class="btn" :class="confirmDialog.danger ? 'btn-error' : 'btn-primary'"
                    :disabled="!matches" @click="confirm">
                    {{ confirmDialog.actionLabel }}
                </button>
            </div>
        </div>
        <form method="dialog" class="modal-backdrop">
            <button type="submit">close</button>
        </form>
    </dialog>
</template>

<script setup>
import { CircleAlert, TriangleAlert } from '@lucide/vue'
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { confirmDialog, settleConfirm } from '../services/confirmDialog.js'
import ModalHeader from './ModalHeader.vue'

const dialogRef = ref(null)
const typed = ref('')
const matches = computed(
    () => !confirmDialog.confirmText || typed.value.trim().toLowerCase() === confirmDialog.confirmText.toLowerCase(),
)

const syncOpen = async (open) => {
    const dialog = dialogRef.value
    if (!dialog) return

    if (open) {
        typed.value = ''
        await nextTick()
        if (!dialog.open) dialog.showModal()
    } else if (dialog.open) {
        dialog.close()
    }
}

const confirm = () => {
    if (!matches.value) return

    settleConfirm(true)
    dialogRef.value?.close()
}

const cancel = () => {
    dialogRef.value?.close()
}

const onClose = () => {
    if (confirmDialog.open) settleConfirm(false)
}

watch(() => confirmDialog.open, syncOpen)
onMounted(() => syncOpen(confirmDialog.open))
</script>
