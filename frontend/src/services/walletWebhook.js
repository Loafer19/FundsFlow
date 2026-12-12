import api from './api.js'

// Personal transaction webhook: Apple Pay (iOS Shortcuts) and Google Wallet (MacroDroid / Tasker).
export const getWalletWebhook = () => api.get('/wallet-webhook')

export const createWalletWebhookToken = () => api.post('/wallet-webhook/token')

export const updateWalletWebhook = (data) => api.patch('/wallet-webhook', data)

export const revokeWalletWebhook = () => api.delete('/wallet-webhook')

export const sendWalletWebhookTest = () => api.post('/wallet-webhook/test')
