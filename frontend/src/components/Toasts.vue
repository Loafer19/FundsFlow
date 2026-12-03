<template>
    <!--
      DaisyUI: toast cannot sit above <dialog showModal()> via z-index (top layer).
      Official workaround: render toast inside the open dialog, outside modal-box.
      With a sticky .modal-action footer the toast is anchored to the bottom, shifted up above
      the footer and the mobile dock. Without a footer (auth modal) it sits just below (else above)
      the modal box so it never covers the form or social buttons.
      pointer-events-none so it never blocks a button underneath.
    -->
    <Teleport :disabled="!openDialog" :to="openDialog || 'body'">
        <div class="toast toast-center pointer-events-none"
            :class="anchorBottom ? 'toast-bottom' : 'toast-top'" :style="toastStyle"
            role="status" aria-live="polite">
            <div v-for="toast in toasts" :key="toast.id" class="alert flex items-center gap-2" :class="{
                'alert-success': toast.type === 'success',
                'alert-error': toast.type === 'error',
                'alert-info': toast.type === 'info' || !toast.type,
            }">
                <CircleCheck v-if="toast.type === 'success'" :size="24" />
                <CircleX v-else-if="toast.type === 'error'" :size="24" />
                <Info v-else :size="24" />

                <span>{{ toast.message }}</span>
            </div>
        </div>
    </Teleport>
</template>

<script setup>
import { CircleCheck, CircleX, Info } from '@lucide/vue'
import { nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import toasts from '../services/toasts'

const openDialog = shallowRef(null)
const toastStyle = ref({})
const anchorBottom = ref(false)
let observer

const dockClearance = () => {
    const dock = document.querySelector('nav.dock')
    if (!dock) return 0

    const rect = dock.getBoundingClientRect()
    // md:hidden leaves a 0×0 box; don't treat that as "the dock is at y=0".
    if (rect.height < 8 || rect.width < 8) return 0

    return Math.max(0, window.innerHeight - rect.top) + 8
}

// Room needed for one toast plus breathing space (alert ~48px + gaps).
const TOAST_ROOM = 64

const place = () => {
    const dialog = openDialog.value
    if (!dialog) {
        anchorBottom.value = false
        toastStyle.value = {}
        return
    }

    const gap = 8
    const dock = dockClearance()
    const box = dialog.querySelector('.modal-box')
    const footer = box?.querySelector('.modal-action')

    if (box && !footer) {
        // No sticky footer (e.g. the auth modal): the box bottom holds real content, so never
        // overlay it. Park the toast just below the box, else just above it.
        const rect = box.getBoundingClientRect()
        const below = window.innerHeight - dock - rect.bottom
        if (below >= TOAST_ROOM) {
            anchorBottom.value = false
            toastStyle.value = { top: `${rect.bottom + gap}px`, bottom: 'auto' }
            return
        }
        if (rect.top >= TOAST_ROOM) {
            anchorBottom.value = false
            toastStyle.value = { top: `${Math.max(rect.top - TOAST_ROOM + gap, gap)}px`, bottom: 'auto' }
            return
        }
    }

    // Sticky footer (FUN-30), or a box that fills the screen: stay above the footer and the dock.
    let clear = dock
    if (box) {
        const edge = (footer ?? box).getBoundingClientRect()
        const top = footer ? edge.top : edge.bottom
        clear = Math.max(clear, window.innerHeight - top + gap)
    }

    anchorBottom.value = true
    toastStyle.value = { bottom: `${Math.max(clear, 16)}px` }
}

const syncOpenDialog = () => {
    const open = [...document.querySelectorAll('dialog.modal[open]')]
    openDialog.value = open.at(-1) ?? null
    nextTick(place)
}

const removeToast = (id) => {
    const index = toasts.findIndex((t) => t.id === id)
    if (index !== -1) toasts.splice(index, 1)
}

onMounted(() => {
    syncOpenDialog()
    observer = new MutationObserver(syncOpenDialog)
    observer.observe(document.body, {
        subtree: true,
        attributes: true,
        attributeFilter: ['open'],
        childList: true,
    })
    window.addEventListener('resize', place)
})

onBeforeUnmount(() => {
    observer?.disconnect()
    window.removeEventListener('resize', place)
})

watch(
    () => toasts.map((toast) => toast.id).join(','),
    () => {
        syncOpenDialog()

        toasts.forEach((toast) => {
            if (!toast.timeoutId) {
                toast.timeoutId = setTimeout(() => removeToast(toast.id), toast.type === 'error' ? 4000 : 2500)
            }
        })
    },
)
</script>

<style scoped>
.toast {
    z-index: 1000;
}
</style>
