<template>
    <!--
      DaisyUI: toast cannot sit above <dialog showModal()> via z-index (top layer).
      Official workaround: render toast inside the open dialog, outside modal-box.
      When a dialog is open the toast is anchored to the bottom, then shifted up so it
      sits above the modal's sticky footer and the mobile dock — not over the title,
      the footer actions, or Overview/Plan/Charts/Add/More.
      pointer-events-none so it never blocks a button underneath.
    -->
    <Teleport :disabled="!openDialog" :to="openDialog || 'body'">
        <div class="toast toast-center pointer-events-none"
            :class="openDialog ? 'toast-bottom' : 'toast-top'" :style="toastStyle"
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
let observer

const dockClearance = () => {
    const dock = document.querySelector('nav.dock')
    if (!dock) return 0

    const rect = dock.getBoundingClientRect()
    // md:hidden leaves a 0×0 box; don't treat that as "the dock is at y=0".
    if (rect.height < 8 || rect.width < 8) return 0

    return Math.max(0, window.innerHeight - rect.top) + 8
}

const place = () => {
    const dialog = openDialog.value
    if (!dialog) {
        toastStyle.value = {}
        return
    }

    const gap = 8
    let clear = dockClearance()
    const box = dialog.querySelector('.modal-box')
    if (box) {
        const footer = box.querySelector('.modal-action')
        const edge = (footer ?? box).getBoundingClientRect()
        const top = footer ? edge.top : edge.bottom
        clear = Math.max(clear, window.innerHeight - top + gap)
    }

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
