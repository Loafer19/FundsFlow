<template>
    <div :class="{ 'mb-4': !bare }">
        <div v-if="!bare" class="flex items-center justify-between gap-2 mb-1">
            <span class="text-sm text-base-content/60">Attachments</span>
            <span class="text-xs text-base-content/50">{{ totalCount }}/{{ MAX_PER_TRANSACTION }} · images & PDF</span>
        </div>

        <ul v-if="attachments.length || pending.length" class="flex flex-col gap-2 mb-2">
            <li v-for="file in attachments" :key="'a-' + file.id"
                class="flex items-center gap-2 rounded-lg border border-base-300 bg-base-200/40 px-2 py-1.5">
                <button type="button" class="btn btn-ghost btn-xs btn-square shrink-0" :disabled="busy"
                    :aria-label="'Open ' + file.name" @click="openRemote(file)">
                    <FileText v-if="isPdf(file.mime)" :size="16" />
                    <ImageIcon v-else :size="16" />
                </button>
                <div class="min-w-0 flex-1">
                    <div class="truncate text-sm">{{ file.name }}</div>
                    <div class="text-[10px] text-base-content/50">{{ formatSize(file.size) }}</div>
                </div>
                <button type="button" class="btn btn-ghost btn-xs btn-square text-error shrink-0" :disabled="busy"
                    :aria-label="'Remove ' + file.name" @click="removeRemote(file)">
                    <X :size="14" />
                </button>
            </li>

            <li v-for="(file, index) in pending" :key="'p-' + index + file.name"
                class="flex items-center gap-2 rounded-lg border border-dashed border-base-300 px-2 py-1.5">
                <span class="btn btn-ghost btn-xs btn-square shrink-0 pointer-events-none" aria-hidden="true">
                    <FileText v-if="isPdf(file.type)" :size="16" />
                    <ImageIcon v-else :size="16" />
                </span>
                <div class="min-w-0 flex-1">
                    <div class="truncate text-sm">{{ file.name }}</div>
                    <div class="text-[10px] text-base-content/50">{{ formatSize(file.size) }} · pending</div>
                </div>
                <button type="button" class="btn btn-ghost btn-xs btn-square text-error shrink-0" :disabled="busy"
                    :aria-label="'Remove ' + file.name" @click="removePending(index)">
                    <X :size="14" />
                </button>
            </li>
        </ul>

        <label v-if="totalCount < MAX_PER_TRANSACTION" class="btn btn-outline btn-sm w-full"
            :class="{ 'btn-disabled': busy }">
            <Paperclip :size="16" />
            Add files
            <input type="file" class="hidden" :accept="ATTACHMENT_ACCEPT" multiple
                :disabled="busy || totalCount >= MAX_PER_TRANSACTION" @change="onPick" />
        </label>
    </div>
</template>

<script setup>
import { FileText, Image as ImageIcon, Paperclip, X } from '@lucide/vue'
import { computed } from 'vue'
import {
    ATTACHMENT_ACCEPT,
    ATTACHMENT_LABEL,
    isAttachable,
    ATTACHMENT_MAX_BYTES as MAX_BYTES,
    ATTACHMENT_MAX_FILES as MAX_PER_TRANSACTION,
} from '../services/fileRules.js'
import toasts from '../services/toasts.js'
import { useTransactionsStore } from '../services/transactions.js'

const props = defineProps({
    attachments: { type: Array, default: () => [] },
    pending: { type: Array, default: () => [] },
    transactionId: { type: [Number, String], default: null },
    busy: { type: Boolean, default: false },
    // Inside a CollapseRow that already carries the title and the count.
    bare: { type: Boolean, default: false },
})

const emit = defineEmits(['update:pending', 'changed'])

const transactionsStore = useTransactionsStore()

const totalCount = computed(() => props.attachments.length + props.pending.length)

const isPdf = (mime) => mime === 'application/pdf'

const formatSize = (bytes) => {
    if (!bytes && bytes !== 0) return ''
    if (bytes < 1024) return `${bytes} B`
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`
}

// Validates picked / pasted files against the attachment rules and adds them: uploaded right away
// for a saved transaction (edit), queued as "pending" until save for a new one (create).
const addFiles = async (files) => {
    const picked = Array.from(files || [])

    if (!picked.length) return

    const room = MAX_PER_TRANSACTION - totalCount.value
    const accepted = []

    for (const file of picked.slice(0, room)) {
        if (!isAttachable(file)) {
            toasts.error(`Could not add ${file.name}: only ${ATTACHMENT_LABEL} are allowed`)
            continue
        }
        if (file.size > MAX_BYTES) {
            toasts.error(`Could not add ${file.name}: must be ${Math.round(MAX_BYTES / 1048576)} MB or smaller`)
            continue
        }
        accepted.push(file)
    }

    if (!accepted.length) return

    if (props.transactionId) {
        for (const file of accepted) {
            const ok = await transactionsStore.uploadAttachment(props.transactionId, file)
            if (!ok) break
        }
        emit('changed')
        return
    }

    emit('update:pending', [...props.pending, ...accepted])
}

const onPick = (event) => {
    const picked = Array.from(event.target.files || [])
    event.target.value = ''
    return addFiles(picked)
}

defineExpose({ addFiles })

const removePending = (index) => {
    emit(
        'update:pending',
        props.pending.filter((_, i) => i !== index),
    )
}

const removeRemote = async (file) => {
    const ok = await transactionsStore.deleteAttachment(props.transactionId, file.id)
    if (ok) emit('changed')
}

const openRemote = (file) => {
    transactionsStore.openAttachmentPreview({ id: props.transactionId, attachments: props.attachments }, file.id)
}
</script>
