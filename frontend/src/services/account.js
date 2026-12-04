import api from './api.js'
import { nowDateStr } from './formatters.js'

export const updateCredentials = (data) => api.put('/account/credentials', data)

export const updateProfile = (data) => api.patch('/account/profile', data)

export const deleteAccount = (email) => api.delete('/account', { data: { email } })

export const updatePreferences = (data) => api.patch('/account/preferences', data)

export const getAiQuota = () => api.get('/account/ai-quota')

export const getMcpTokenStatus = () => api.get('/account/mcp-token')

export const createMcpToken = () => api.post('/account/mcp-token')

export const revokeMcpToken = () => api.delete('/account/mcp-token')

export const downloadAccountExport = async () => {
    // blob: save server bytes as-is — no JSON.parse / stringify on the client
    const response = await api.get('/account/export', {
        responseType: 'blob',
        timeout: 60000,
    })
    const filename = `fundsflow-export-${nowDateStr()}.json`
    const url = URL.createObjectURL(response.data)
    const link = document.createElement('a')

    link.href = url
    link.download = filename
    link.click()
    setTimeout(() => URL.revokeObjectURL(url), 10000)
}
