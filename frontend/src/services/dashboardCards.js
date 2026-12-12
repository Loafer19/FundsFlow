import { defineStore } from 'pinia'
import { BUILTIN_KINDS, defaultBuiltinCards } from '../components/analytics/builtins.js'
import api from './api.js'
import { apiErrorMessage } from './formatters.js'
import toasts from './toasts.js'

// Analytics → My cards: the built-in widgets (Forecast, Insights… computed in the app, `builtin: true`)
// and the user's own stat / chart / pie cards. The numbers of the own cards are computed on the server
// for the Analytics date range (the same code the assistant and MCP use), so every load sends the range
// and the cards come back with their `data`. Every card has a `key`: its id, or a built-in's kind.
// Until the user changes the built-ins they have no rows (`id: null`); the first change writes them,
// so after such a change the list is loaded again for the new ids.
export const useDashboardCardsStore = defineStore('dashboardCards', {
    state: () => ({
        cards: [],
        loaded: false,
        isLoading: false,
        isSaving: false,
        range: null,
        // Card being edited in the editor modal (null = adding a new one); `draft` prefills a new card.
        editing: null,
        draft: null,
        editorOpen: false,
    }),

    getters: {
        // Before the first load: the default built-ins, so the widgets show right away.
        display: (state) => (state.loaded ? state.cards : defaultBuiltinCards()),
        // The user changed the built-in layout (rows exist); Reset to defaults goes back.
        customized: (state) => state.loaded && !state.cards.some((c) => c.builtin && c.id == null),
        hiddenBuiltins: (state) =>
            state.loaded ? BUILTIN_KINDS.filter((kind) => !state.cards.some((c) => c.kind === kind)) : [],
        customCount: (state) => state.cards.filter((c) => !c.builtin).length,
    },

    actions: {
        params(range = this.range) {
            return range ? { from: range.from, to: range.to } : {}
        },

        async load(range) {
            if (range) this.range = range
            const requested = JSON.stringify(this.range)
            this.isLoading = true

            try {
                const { data } = await api.get('/dashboard-cards', { params: this.params(), timeout: 20000 })
                // A newer range was requested while this one loaded: keep the newer answer.
                if (requested !== JSON.stringify(this.range)) return
                this.cards = Array.isArray(data) ? data : []
                this.loaded = true
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not load cards: '))
            } finally {
                this.isLoading = false
            }
        },

        replace(card) {
            const index = this.cards.findIndex((c) => c.key === card.key)
            if (index === -1) this.cards.push(card)
            else this.cards[index] = card
        },

        async create(payload) {
            this.isSaving = true

            try {
                const { data } = await api.post('/dashboard-cards', payload, { params: this.params() })
                this.replace(data)
                toasts.success('Card added!')

                return data
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not add card: '))

                return null
            } finally {
                this.isSaving = false
            }
        },

        async update(id, payload, message = 'Card updated!') {
            this.isSaving = true

            try {
                const { data } = await api.patch(`/dashboard-cards/${id}`, payload, { params: this.params() })
                this.replace(data)
                toasts.success(message)

                return data
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not update card: '))

                return null
            } finally {
                this.isSaving = false
            }
        },

        async setSize(card, size) {
            if (card.size === size) return
            const before = card.size
            const virtual = !this.customized && card.builtin
            card.size = size

            try {
                await api.patch(`/dashboard-cards/${card.key}`, { size })
                toasts.success('Card resized!')
                if (virtual) await this.load()
            } catch (error) {
                card.size = before
                toasts.error(apiErrorMessage(error, 'Could not resize card: '))
            }
        },

        async remove(card) {
            const index = this.cards.findIndex((c) => c.key === card.key)
            if (index === -1) return
            const virtual = !this.customized && card.builtin
            this.cards.splice(index, 1)

            try {
                await api.delete(`/dashboard-cards/${card.key}`)
                toasts.success(card.builtin ? 'Card removed!' : 'Card deleted!')
                if (virtual) await this.load()
            } catch (error) {
                this.cards.splice(index, 0, card)
                toasts.error(apiErrorMessage(error, 'Could not delete card: '))
            }
        },

        // Saves the order the grid already shows (the drag moved the cards locally). `keys` = card keys.
        async reorder(keys) {
            const before = this.cards.slice()
            const virtual = !this.customized
            const byKey = new Map(this.cards.map((c) => [c.key, c]))
            this.cards = keys.map((key) => byKey.get(key)).filter(Boolean)
            for (const [position, card] of this.cards.entries()) card.position = position

            try {
                await api.put('/dashboard-cards/order', { ids: keys })
                toasts.success('Cards reordered!')
                if (virtual) await this.load()
            } catch (error) {
                this.cards = before
                toasts.error(apiErrorMessage(error, 'Could not reorder cards: '))
            }
        },

        // Brings a removed built-in widget back (at the end; drag it where it belongs).
        async addBuiltin(kind) {
            this.isSaving = true

            try {
                const { data } = await api.post('/dashboard-cards', { kind }, { params: this.params() })
                this.replace(data)
                toasts.success('Card added!')

                return data
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not add card: '))

                return null
            } finally {
                this.isSaving = false
            }
        },

        // Built-in widgets back to their default places and sizes; own cards stay.
        async reset() {
            this.isSaving = true

            try {
                const { data } = await api.post('/dashboard-cards/reset', {}, { params: this.params() })
                this.cards = Array.isArray(data) ? data : []
                toasts.success('Cards reset!')
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not reset cards: '))
            } finally {
                this.isSaving = false
            }
        },

        // Live preview for the editor: nothing is saved. Errors come back as text for the preview pane.
        async preview(payload, signal) {
            const { data } = await api.post('/dashboard-cards/preview', payload, { params: this.params(), signal })

            return data
        },

        openEditor(card = null, draft = null) {
            this.editing = card
            this.draft = draft
            this.editorOpen = true
        },

        closeEditor() {
            this.editorOpen = false
            this.editing = null
            this.draft = null
        },
    },
})
