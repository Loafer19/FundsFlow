import { defineStore } from 'pinia'
import api from './api.js'
import { persistCache } from './cache.js'
import { apiErrorMessage, toLocalDateStr } from './formatters.js'
import { showModal } from './modal.js'
import { isOnboardingDone, markOnboardingDone } from './onboarding.js'
import { useTagsStore } from './tags.js'
import toasts from './toasts.js'
import { withoutTransfers } from './transfers.js'

const CACHE = 'transactions'

export const useTransactionsStore = defineStore('transactions', {
    state: () => ({
        transactions: [],
        // { transaction, at, goal } — one form modal for add and edit.
        transactionForm: null,
        tagFilterDraft: null,
        selectedTagIds: [],
        filterUntagged: false,
        attachmentPreview: null,
        isLoading: false,
    }),

    getters: {
        filteredByDateRange: (state) => (start, end) =>
            state.transactions.filter((t) => {
                const date = toLocalDateStr(t.at)
                return date >= toLocalDateStr(start) && date <= toLocalDateStr(end)
            }),
        tagFilterActive: (state) => state.selectedTagIds.length > 0 || state.filterUntagged,
        // Selected tags plus their child tags: picking a parent shows its children's transactions too.
        selectedTagIdSet: (state) => useTagsStore().expandIds(state.selectedTagIds),
        matchesTagFilter() {
            const selected = this.selectedTagIdSet

            return (transaction) => {
                if (!this.selectedTagIds.length && !this.filterUntagged) {
                    return true
                }

                const tags = transaction.tags
                if (this.filterUntagged && !tags?.length) {
                    return true
                }

                return Array.isArray(tags) && tags.some((t) => selected.has(t.id))
            }
        },
        filteredByDateRangeAndTags() {
            return (start, end) => this.filteredByDateRange(start, end).filter(this.matchesTagFilter)
        },
        // Income and expenses only: totals and charts skip transfers between accounts (a categorised transfer
        // fee joins as an expense row, see withoutTransfers).
        standardByDateRangeAndTags() {
            return (start, end) => withoutTransfers(this.filteredByDateRangeAndTags(start, end))
        },
        groupedByTags: (state) => () =>
            state.transactions.reduce((map, t) => {
                let i = 0
                do {
                    const id = t.tags[i]?.id

                    const group = map.get(id) ?? map.set(id, []).get(id)

                    group.push(t)
                } while (++i < t.tags.length)
                return map
            }, new Map()),
    },

    actions: {
        // transaction = null creates a new one; extras.at / extras.goal prefill the add form.
        openForm(transaction = null, extras = {}) {
            this.transactionForm = {
                transaction: transaction ?? null,
                at: extras.at ?? null,
                goal: extras.goal ?? null,
                draft: extras.draft ?? null,
                openedAt: Date.now(),
            }
            showModal('transaction_form_modal')
        },

        clearTagFilter() {
            this.selectedTagIds = []
            this.filterUntagged = false
        },

        setTagFilterFromDraft() {
            if (!this.tagFilterDraft) {
                return
            }

            this.selectedTagIds = [...this.tagFilterDraft]
            this.filterUntagged = false
            this.tagFilterDraft = null
        },

        persist() {
            persistCache(CACHE, this.transactions)
        },

        mergeTransaction(data) {
            const index = this.transactions.findIndex((t) => t.id === data.id)

            if (index === -1) {
                this.transactions.push(data)
            } else {
                this.transactions[index] = data
            }

            this.persist()
        },

        async create(raw, files = []) {
            this.isLoading = true

            try {
                const response = await api.post('/transactions', raw)
                let transaction = { ...response.data, attachments: response.data.attachments ?? [] }

                this.mergeTransaction(transaction)

                for (const file of files) {
                    const uploaded = await this.uploadAttachment(transaction.id, file, { silent: true })

                    if (!uploaded) {
                        toasts.error('Transaction saved, but could not upload some attachments')

                        break
                    }

                    transaction = this.transactions.find((t) => t.id === transaction.id) ?? transaction
                }

                if (!isOnboardingDone()) {
                    markOnboardingDone()
                }

                toasts.success(raw.kind === 'transfer' ? 'Transfer created!' : 'Transaction created!')

                return true
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not create transaction: '))

                return false
            } finally {
                this.isLoading = false
            }
        },

        async uploadAttachment(transactionId, file, { silent = false } = {}) {
            const form = new FormData()
            form.append('file', file)

            try {
                const response = await api.post(`/transactions/${transactionId}/attachments`, form, {
                    timeout: 60_000,
                })

                const index = this.transactions.findIndex((t) => t.id === transactionId)

                if (index !== -1) {
                    const current = this.transactions[index]
                    const attachments = [...(current.attachments ?? []), response.data]
                    this.transactions[index] = { ...current, attachments }
                    this.persist()
                }

                if (!silent) {
                    toasts.success('Attachment uploaded!')
                }

                return true
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not upload attachment: '))

                return false
            }
        },

        async deleteAttachment(transactionId, attachmentId) {
            try {
                await api.delete(`/transactions/${transactionId}/attachments/${attachmentId}`)

                const index = this.transactions.findIndex((t) => t.id === transactionId)

                if (index !== -1) {
                    const current = this.transactions[index]
                    const attachments = (current.attachments ?? []).filter((a) => a.id !== attachmentId)
                    this.transactions[index] = { ...current, attachments }
                    this.persist()
                }

                toasts.info('Attachment removed!')

                return true
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not delete attachment: '))

                return false
            }
        },

        openAttachmentPreview(transaction, attachmentId = null) {
            const attachments = transaction?.attachments ?? []
            if (!attachments.length) return

            const index = attachmentId
                ? Math.max(
                      0,
                      attachments.findIndex((a) => a.id === attachmentId),
                  )
                : 0

            this.attachmentPreview = {
                transactionId: transaction.id,
                attachments,
                index: index === -1 ? 0 : index,
            }
        },

        closeAttachmentPreview() {
            this.attachmentPreview = null
        },

        async fetchAttachmentBlob(transactionId, attachment) {
            const response = await api.get(`/transactions/${transactionId}/attachments/${attachment.id}`, {
                responseType: 'blob',
                timeout: 60_000,
            })

            const raw = response.data
            const type = attachment.mime || raw.type || 'application/octet-stream'
            const blob = raw instanceof Blob && raw.type === type ? raw : new Blob([raw], { type })

            return URL.createObjectURL(blob)
        },

        async update(raw) {
            this.isLoading = raw.id

            try {
                const response = await api.patch('/transactions/' + raw.id, raw)
                const existing = this.transactions.find((t) => t.id === raw.id)
                const attachments = response.data.attachments ?? existing?.attachments ?? []

                this.mergeTransaction({ ...response.data, attachments })

                toasts.success(response.data.kind === 'transfer' ? 'Transfer updated!' : 'Transaction updated!')

                return true
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not update transaction: '))

                return false
            } finally {
                this.isLoading = false
            }
        },

        async delete(id) {
            this.isLoading = id

            try {
                await api.delete('/transactions/' + id)

                const wasTransfer = this.transactions.find((t) => t.id === id)?.kind === 'transfer'
                this.transactions = this.transactions.filter((t) => t.id !== id)
                this.persist()

                toasts.info(wasTransfer ? 'Transfer deleted!' : 'Transaction deleted!')

                return true
            } catch (error) {
                toasts.error(apiErrorMessage(error, 'Could not delete transaction: '))

                return false
            } finally {
                this.isLoading = false
            }
        },

        sort(a, b, key = 'at', dir = 'desc') {
            if (key === 'at') {
                return dir === 'asc' ? new Date(a.at) - new Date(b.at) : new Date(b.at) - new Date(a.at)
            }

            if (key === 'amount') {
                return dir === 'asc' ? a.amount - b.amount : b.amount - a.amount
            }

            return 0
        },
    },
})
