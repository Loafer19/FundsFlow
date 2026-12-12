import { defineStore } from 'pinia'
import api from './api.js'
import { useDashboardCardsStore } from './dashboardCards.js'
import { apiErrorMessage } from './formatters.js'
import toasts from './toasts.js'

// Analytics → My cards → Metric tracker: numbers logged by hand (a meter such as electricity kWh or car
// km, or a snapshot such as investments). Each tracker has one card in My cards (kind metric_tracker);
// every change sends back the card computed for the Analytics range, so it updates in place.
export const useMetricTrackersStore = defineStore('metricTrackers', {
    state: () => ({
        trackers: [],
        loaded: false,
        isLoading: false,
        isSaving: false,
        // History / Edit drawer.
        drawerId: null,
    }),

    getters: {
        byId: (state) => (id) => (id == null ? null : (state.trackers.find((t) => t.id === Number(id)) ?? null)),
    },

    actions: {
        cards() {
            return useDashboardCardsStore()
        },

        upsert(tracker) {
            if (!tracker) return
            const index = this.trackers.findIndex((t) => t.id === tracker.id)
            if (index === -1) this.trackers.push(tracker)
            else this.trackers[index] = tracker
        },

        applyCards(cards) {
            for (const card of cards ?? []) this.cards().replace(card)
        },

        async load() {
            this.isLoading = true

            try {
                const { data } = await api.get('/metric-trackers')
                this.trackers = Array.isArray(data) ? data : []
                this.loaded = true
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not load trackers: '))
            } finally {
                this.isLoading = false
            }
        },

        async create(payload) {
            this.isSaving = true

            try {
                const { data } = await api.post('/metric-trackers', payload, { params: this.cards().params() })
                this.upsert(data.tracker)
                this.cards().replace(data.card)
                toasts.success('Tracker created!')

                return data.tracker
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not create tracker: '))

                return null
            } finally {
                this.isSaving = false
            }
        },

        async update(id, payload) {
            this.isSaving = true

            try {
                const { data } = await api.patch(`/metric-trackers/${id}`, payload, { params: this.cards().params() })
                this.upsert(data.tracker)
                this.applyCards(data.cards)
                toasts.success('Tracker updated!')

                return data.tracker
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not update tracker: '))

                return null
            } finally {
                this.isSaving = false
            }
        },

        // The tracker, its readings and its card.
        async remove(id) {
            this.isSaving = true
            const cards = this.cards()
            const before = cards.cards.slice()
            cards.cards = cards.cards.filter((c) => !(c.kind === 'metric_tracker' && c.config?.tracker_id === id))

            try {
                await api.delete(`/metric-trackers/${id}`)
                this.trackers = this.trackers.filter((t) => t.id !== id)
                if (this.drawerId === id) this.drawerId = null
                toasts.success('Tracker deleted!')

                return true
            } catch (error) {
                cards.cards = before
                toasts.error(apiErrorMessage(error, 'Could not delete tracker: '))

                return false
            } finally {
                this.isSaving = false
            }
        },

        // quiet: the caller (Add Transaction) shows one toast for all its readings.
        async addReading(id, payload, { quiet = false } = {}) {
            this.isSaving = true

            try {
                const { data } = await api.post(`/metric-trackers/${id}/readings`, payload, {
                    params: this.cards().params(),
                })
                this.upsert(data.tracker)
                this.applyCards(data.cards)
                if (!quiet) toasts.success('Reading added!')

                return true
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not add reading: '))

                return false
            } finally {
                this.isSaving = false
            }
        },

        async deleteReading(id, readingId) {
            this.isSaving = true

            try {
                const { data } = await api.delete(`/metric-trackers/${id}/readings/${readingId}`, {
                    params: this.cards().params(),
                })
                this.upsert(data.tracker)
                this.applyCards(data.cards)
                toasts.success('Reading deleted!')

                return true
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not delete reading: '))

                return false
            } finally {
                this.isSaving = false
            }
        },

        async openDrawer(id) {
            this.drawerId = id
            await this.load()
        },

        closeDrawer() {
            this.drawerId = null
        },
    },
})
