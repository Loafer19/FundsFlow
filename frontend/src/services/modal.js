import { ref } from 'vue'

export const settingsOpen = ref(false)
/** Settings tab to switch to on the next open (e.g. "support" from the Feedback form). */
export const settingsTabRequest = ref(null)

/** A page view the app should switch to ({ key, at }); App.vue watches it. */
export const viewRequest = ref(null)
export const showView = (key) => {
    viewRequest.value = { key, at: Date.now() }
}

const PAGE_MODALS = { types_modal: 'types', tags_modal: 'tags-accounts', recurring_modal: 'recurring' }

export const showModal = (id) => {
    if (id === 'settings_modal') {
        settingsOpen.value = true
        return
    }
    // Types, Tags & Accounts and Recurring used to be dialogs; they are pages now.
    if (PAGE_MODALS[id]) {
        showView(PAGE_MODALS[id])
        return
    }
    document.getElementById(id)?.showModal()
}

export const openSettingsTab = (tab) => {
    settingsTabRequest.value = tab
    settingsOpen.value = true
}

export const closeSettings = () => {
    settingsOpen.value = false
}
