// Edit on an assistant Confirm card opens the matching form prefilled with the proposal.
// The proposal stays pending while the form is open: it is dismissed (silently) only after the
// form actually saves, and left as it was when the user closes the form without saving.
let current = null

export const AGENT_EDIT_SAVED = 'agent-edit-saved'

export const startAgentEdit = (item) => {
    current = { item, saved: false }
}

export const markAgentEditSaved = () => {
    if (current) current.saved = true
}

// Called when the form closes (saved or not).
export const endAgentEdit = () => {
    const done = current
    current = null
    if (done?.saved) window.dispatchEvent(new CustomEvent(AGENT_EDIT_SAVED, { detail: done.item }))
}

export const agentEditActive = () => current !== null
