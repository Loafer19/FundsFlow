import { defineStore } from 'pinia'
import api from './api.js'
import { refreshStores } from './bootstrap.js'
import { apiErrorMessage } from './formatters.js'
import { reportErrorMessage, requestReport } from './report.js'
import toasts from './toasts.js'

// Kept outside Pinia state: a reactive proxy of AbortSignal is rejected by fetch().
let controller = null

const apiBase = () => String(import.meta.env.VITE_API_URL ?? '').replace(/\/$/, '')

// Server-Sent Events over fetch (EventSource cannot POST or send the bearer token).
const parseEvents = (buffer, onEvent) => {
    const blocks = buffer.split(/\r?\n\r?\n/)
    const rest = blocks.pop() ?? ''

    for (const block of blocks) {
        let event = 'message'
        const data = []

        for (const line of block.split(/\r?\n/)) {
            if (line.startsWith(':')) continue
            if (line.startsWith('event:')) event = line.slice(6).trim()
            else if (line.startsWith('data:')) data.push(line.slice(5).replace(/^ /, ''))
        }

        if (!data.length) continue

        try {
            onEvent(event, JSON.parse(data.join('\n')))
        } catch {
            // ignore malformed event
        }
    }

    return rest
}

// A change from the turn was saved: its Confirm card went through (the success notice may land later
// in the transcript when an older card is confirmed, so it counts too).
const isApplied = (item) =>
    (item.kind === 'confirm' && item.status === 'confirmed') ||
    (item.kind === 'notice' && (item.applied === true || item.tone === 'success'))

export const lastTurnIndex = (items) => {
    for (let index = items.length - 1; index >= 0; index--) {
        if (items[index]?.role === 'user') return index
    }
    return -1
}

// Why the last turn can't be edited ('replace_last') or regenerated, or null when it can.
// Mirrors WebAgentSession::turnBlocker (the server decides; this only hides buttons that would fail).
export const rewindBlocker = (items, mode) => {
    const index = lastTurnIndex(items)
    if (index === -1) return 'none'
    const user = items[index]
    if (String(user.id).startsWith('local-')) return 'unsent'
    if (user.reply_to === 'receipt') return 'receipt'
    const turn = items.slice(index)
    if (turn.some(isApplied)) return 'applied'
    if (mode === 'regenerate') {
        if (user.photos || user.document) return 'photos'
        if (turn.some((item) => item.kind === 'confirm')) return 'confirm'
        if (!String(user.text ?? '').trim()) return 'empty'
    }
    return null
}

export const useAgentStore = defineStore('agent', {
    state: () => ({
        isOpen: false,
        conversationId: null,
        items: [],
        draft: '',
        status: '',
        isStreaming: false,
        isLoadingHistory: false,
        historyLoaded: false,
        hasEarlier: false,
        earlierBefore: null,
        loadingEarlier: false,
        quota: null,
        busyPendingId: null,
        // What the user is looking at (published by App.vue): { tab, period_type, from, to, tag_ids, untagged }.
        screenContext: null,
        reportBusy: '',
    }),

    getters: {
        quotaExhausted: (state) => state.quota != null && state.quota.limit > 0 && state.quota.remaining < 1,
        // Id of the last item when Regenerate applies to it (an assistant answer or error ending the turn).
        regenerateTargetId(state) {
            if (state.isStreaming || this.quotaExhausted) return null
            const last = state.items[state.items.length - 1]
            if (!last || last.role === 'user') return null
            const answer =
                ['text', 'chart', 'show'].includes(last.kind) || (last.kind === 'notice' && last.tone === 'error')
            if (!answer || rewindBlocker(state.items, 'regenerate') !== null) return null
            return last.id
        },
    },

    actions: {
        open() {
            this.isOpen = true
            if (!this.historyLoaded) this.loadHistory()
        },

        close() {
            this.isOpen = false
        },

        toggle() {
            if (this.isOpen) this.close()
            else this.open()
        },

        async loadHistory() {
            this.isLoadingHistory = true

            try {
                const { data } = await api.get('/agent/history', { timeout: 15000 })
                this.conversationId = data.conversation_id ?? null
                this.items = Array.isArray(data.items) ? data.items : []
                this.quota = data.quota ?? null
                this.hasEarlier = Boolean(data.has_more)
                this.earlierBefore = data.next_before ?? null
                this.historyLoaded = true
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not load the assistant chat: '))
            } finally {
                this.isLoadingHistory = false
            }
        },

        // Older saved messages ("Load earlier"), prepended.
        async loadEarlier() {
            if (!this.hasEarlier || this.loadingEarlier || !this.earlierBefore) return
            this.loadingEarlier = true

            try {
                const { data } = await api.get('/agent/history', {
                    params: { before: this.earlierBefore },
                    timeout: 15000,
                })
                const known = new Set(this.items.map((item) => item.id))
                const older = (Array.isArray(data.items) ? data.items : []).filter((item) => !known.has(item.id))
                this.items = [...older, ...this.items]
                this.hasEarlier = Boolean(data.has_more)
                this.earlierBefore = data.next_before ?? null
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not load earlier messages: '))
            } finally {
                this.loadingEarlier = false
            }
        },

        // Quota only (after the daily reset passes while the drawer is open). Non-fatal on failure.
        async refreshQuota() {
            try {
                const { data } = await api.get('/account/ai-quota', { timeout: 15000 })
                if (!data || typeof data !== 'object') return
                this.quota = { ...this.quota, ...data, resets_at: data.resets_at ?? data.reset_at, hint: null }
            } catch {
                // keep the last known quota
            }
        },

        upsert(item) {
            if (!item || typeof item !== 'object') return
            const index = this.items.findIndex((existing) => existing.id === item.id)
            if (index === -1) this.items.push(item)
            else this.items[index] = item
        },

        handleEvent(event, data, localUserId) {
            switch (event) {
                case 'meta':
                    if (data.stale) this.items = this.items.filter((item) => item.id === localUserId)
                    this.conversationId = data.conversation_id ?? this.conversationId
                    break
                case 'user': {
                    const index = this.items.findIndex((item) => item.id === localUserId)
                    // Keep the in-memory thumbnails of the photos just sent (the server only stores a count).
                    if (index !== -1 && data.item) {
                        const { localImages } = this.items[index]
                        this.items[index] = localImages ? { ...data.item, localImages } : data.item
                    }
                    break
                }
                case 'delta':
                    this.draft += data.text ?? ''
                    this.status = ''
                    break
                case 'tool':
                    // Text streamed before a tool call is only a preamble; the real answer comes later.
                    this.draft = ''
                    this.status = data.label || 'Working'
                    break
                case 'answer':
                case 'notice':
                case 'show':
                case 'chart':
                case 'ask':
                    this.draft = ''
                    this.status = ''
                    this.upsert(data.item)
                    break
                case 'import_preview':
                    this.draft = ''
                    this.status = ''
                    this.upsert(data.item)
                    {
                        const url = data.item?.url
                        if (url) {
                            try {
                                const path = new URL(url, window.location.origin).pathname
                                if (window.location.pathname !== path) window.location.assign(path)
                            } catch {
                                /* ignore bad url */
                            }
                        }
                    }
                    break
                case 'confirm':
                    this.draft = ''
                    this.status = ''
                    for (const item of this.items) {
                        if (item.kind === 'confirm' && item.status === 'pending') item.status = 'outdated'
                    }
                    this.upsert(data.item)
                    break
                case 'quota':
                    this.quota = data
                    break
                case 'error':
                    // The matching notice item is pushed too; only surface errors that have no item.
                    if (!data.item_id && data.message) {
                        this.upsert({
                            id: crypto.randomUUID(),
                            role: 'assistant',
                            kind: 'notice',
                            tone: 'error',
                            text: data.message,
                        })
                    }
                    break
                case 'done':
                    if (data.conversation_id) this.conversationId = data.conversation_id
                    break
            }
        },

        // images: [{ file: Blob (downscaled JPEG), name, url (object URL for the bubble thumbnail) }]
        // document: a File or an array of Files (PDF, Word, CSV, Excel, JSON, OFX, QIF, HTML; up to
        // MAX_DOCUMENTS), alone or with photos (the server reads them together: one receipt with the
        // photos and PDFs attached, or one import)
        // rewind: { mode: 'replace_last' | 'regenerate', turnId } drops the last turn (here and on the
        // server) before sending; photos are never re-sent with it.
        async send(text, images = [], rewind = null, document = null) {
            const message = String(text ?? '').trim()
            const docs = rewind
                ? []
                : (Array.isArray(document) ? document : [document]).filter((doc) => doc instanceof Blob)
            const file = docs[0] ?? null
            const photos = rewind ? [] : Array.isArray(images) ? images.filter((image) => image?.file) : []
            if ((!message && !photos.length && !file) || this.isStreaming) return

            let dropped = null
            if (rewind) {
                const index = lastTurnIndex(this.items)
                if (index === -1 || this.items[index].id !== rewind.turnId || rewindBlocker(this.items, rewind.mode)) {
                    return false
                }
                dropped = this.items.splice(index)
            }

            const localUserId = `local-${crypto.randomUUID()}`
            this.items.push({
                id: localUserId,
                role: 'user',
                kind: 'text',
                text: message,
                ...(photos.length ? { photos: photos.length, localImages: photos.map((image) => image.url) } : {}),
                ...(file ? { document: { name: file.name || 'document', size: file.size } } : {}),
                ...(docs.length > 1
                    ? { documents: docs.map((doc) => ({ name: doc.name || 'document', size: doc.size })) }
                    : {}),
            })
            this.isStreaming = true
            this.draft = ''
            this.status = 'Thinking…'
            controller = new AbortController()

            try {
                const token = localStorage.getItem('token')
                const headers = {
                    Accept: 'text/event-stream',
                    ...(token ? { Authorization: `Bearer ${token}` } : {}),
                }
                let body

                if (photos.length || file) {
                    // multipart: the browser sets the boundary, so no Content-Type here.
                    body = new FormData()
                    body.append('message', message)
                    if (this.conversationId) body.append('conversation_id', this.conversationId)
                    if (this.screenContext) body.append('context', JSON.stringify(this.screenContext))
                    for (const image of photos) body.append('images[]', image.file, image.name || 'receipt.jpg')
                    if (docs.length === 1) body.append('document', file, file.name || 'document')
                    else for (const doc of docs) body.append('documents[]', doc, doc.name || 'document')
                } else {
                    headers['Content-Type'] = 'application/json'
                    body = JSON.stringify({
                        message,
                        conversation_id: this.conversationId,
                        ...(rewind ? { rewind: rewind.mode, turn_id: rewind.turnId } : {}),
                        ...(this.screenContext ? { context: this.screenContext } : {}),
                    })
                }

                const response = await fetch(`${apiBase()}/agent/chat`, {
                    method: 'POST',
                    headers,
                    body,
                    signal: controller.signal,
                })

                if (!response.ok || !response.body) {
                    let detail = ''
                    try {
                        detail = (await response.json())?.message ?? ''
                    } catch {
                        // non-JSON error body
                    }

                    if (response.status === 401) {
                        const { useAuthStore } = await import('./auth.js')
                        useAuthStore().clearSession()
                        toasts.info('Session expired, please log in again')
                    }

                    if (response.status === 429) detail = 'Too many messages. Wait a minute and try again.'
                    if (response.status === 413) {
                        if (file && photos.length)
                            detail = 'Those photos and files are too large together. Send fewer at once.'
                        else if (file) detail = 'That file is too large. Send a shorter period or split it.'
                        else detail = 'Those photos are too large. Try fewer or smaller ones.'
                    }

                    this.items = this.items.filter((item) => item.id !== localUserId)
                    if (dropped) this.items.push(...dropped)
                    if (rewind && response.status === 409 && detail) toasts.info(detail)
                    else toasts.error(detail || `Could not reach the assistant (${response.status})`)
                    return false
                }

                const reader = response.body.getReader()
                const decoder = new TextDecoder()
                let buffer = ''

                while (true) {
                    const { value, done } = await reader.read()
                    if (done) break
                    buffer += decoder.decode(value, { stream: true })
                    buffer = parseEvents(buffer, (event, data) => this.handleEvent(event, data, localUserId))
                }

                buffer += decoder.decode()
                parseEvents(`${buffer}\n\n`, (event, data) => this.handleEvent(event, data, localUserId))
                return true
            } catch (error) {
                if (error?.name !== 'AbortError') toasts.error('Lost connection to the assistant. Try again.')
                return true
            } finally {
                if (this.draft.trim()) {
                    // Stream ended without a final answer event (connection cut): keep what arrived.
                    this.items.push({ id: crypto.randomUUID(), role: 'assistant', kind: 'text', text: this.draft })
                }
                this.draft = ''
                this.status = ''
                this.isStreaming = false
                controller = null
            }
        },

        stop() {
            controller?.abort()
        },

        // Re-run the last user message; the server drops the old answer from the session history.
        regenerate() {
            if (!this.regenerateTargetId) return
            const user = this.items[lastTurnIndex(this.items)]
            return this.send(user.text, [], { mode: 'regenerate', turnId: user.id })
        },

        async resolve(item, action, { silent = false } = {}) {
            if (!item?.pending_id || this.busyPendingId) return
            this.busyPendingId = item.pending_id

            try {
                const { data } = await api.post(
                    '/agent/confirm',
                    { pending_id: item.pending_id, action },
                    { timeout: 30000 },
                )
                item.status = action === 'cancel' ? 'cancelled' : data.ok ? 'confirmed' : 'failed'
                this.upsert(data.item)

                // Background: the tabs pick the change up without a reload; several confirms share one fetch.
                if (data.refresh) refreshStores()
            } catch (error) {
                if (error?.response?.status === 409) {
                    item.status = 'outdated'
                    const data = error.response.data ?? {}
                    if (!silent) toasts.info(data.message || 'This preview is outdated')
                } else {
                    if (!silent) toasts.error(apiErrorMessage(error, 'Could not apply the change: '))
                }
            } finally {
                this.busyPendingId = null
            }
        },

        setScreenContext(context) {
            this.screenContext = context && typeof context === 'object' ? context : null
        },

        // Report card buttons: 'download' / 'print' return the PDF blob, 'telegram' sends it to the linked chat.
        async fetchReport(request, delivery = 'download') {
            if (!request || this.reportBusy) return null
            this.reportBusy = delivery

            try {
                if (delivery === 'telegram') {
                    toasts.success(await requestReport(request, 'telegram', '/agent/report'))
                    return null
                }

                return await requestReport(request, 'download', '/agent/report')
            } catch (error) {
                toasts.error(await reportErrorMessage(error))
                return null
            } finally {
                this.reportBusy = ''
            }
        },

        async reset() {
            this.stop()

            try {
                const { data } = await api.delete('/agent/conversation', { timeout: 15000 })
                this.conversationId = data.conversation_id ?? null
                this.quota = data.quota ?? this.quota
                this.items = []
                this.draft = ''
                this.status = ''
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not reset the chat: '))
            }
        },

        clearLocal() {
            this.stop()
            this.$reset()
        },
    },
})
