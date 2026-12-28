<template>
    <LoadingBlock v-if="loading && !loaded" label="Loading wallet webhook…" />

    <section v-else class="flex flex-col gap-2 p-3 rounded-box bg-base-200" aria-labelledby="wallet_webhook_title">
        <div class="flex items-center gap-2">
            <span id="wallet_webhook_title" class="font-medium shrink-0 flex items-center gap-1">
                <Webhook :size="16" aria-hidden="true" />
                Wallet webhook
            </span>
            <span class="badge badge-sm ml-auto truncate max-w-[65%]" :class="statusBadge" data-testid="wallet-webhook-status">
                {{ statusLabel }}
            </span>
        </div>
        <p class="text-xs text-base-content/60">
            Log Apple Pay and Google Wallet payments from any bank automatically — iOS Shortcuts, MacroDroid or Tasker
            send each purchase to your personal URL.
        </p>

        <div v-if="!status.configured" class="flex justify-end">
            <button type="button" class="btn btn-primary btn-sm" :disabled="!!busy" @click="generate">
                <span v-if="busy === 'token'" class="loading loading-spinner loading-xs"></span>
                <KeyRound v-else :size="16" />
                Generate token
            </button>
        </div>

        <template v-else>
            <Transition name="ww-fade">
                <div v-if="plainToken" class="flex flex-col gap-2 rounded-box border border-warning/40 bg-warning/10 p-3"
                    role="status">
                    <div class="flex items-center gap-1.5 text-sm font-medium">
                        <TriangleAlert :size="16" class="text-warning shrink-0" aria-hidden="true" />
                        Copy now — the token won’t be shown again
                    </div>
                    <div v-for="item in secretRows" :key="item.key" class="flex flex-col gap-1">
                        <span class="text-xs text-base-content/60">{{ item.label }}</span>
                        <div class="flex items-center gap-1">
                            <code class="flex-1 min-w-0 text-[11px] font-mono break-all bg-base-100 rounded-box px-2 py-1.5">{{ item.value }}</code>
                            <button type="button" class="btn btn-ghost btn-xs btn-square shrink-0"
                                :aria-label="'Copy ' + item.label" @click="copy(item.value, item.key)">
                                <Check v-if="copied === item.key" :size="14" class="text-success" />
                                <Copy v-else :size="14" />
                            </button>
                        </div>
                    </div>
                </div>
            </Transition>

            <div v-if="!plainToken" class="flex items-center gap-2 rounded-box bg-base-100 px-2 py-1.5">
                <span class="flex-1 min-w-0 tooltip tooltip-top" :data-tip="status.webhook_url_base">
                    <code class="block text-xs font-mono truncate text-base-content/60">{{ status.webhook_url_base }}/{{ maskedToken }}</code>
                </span>
            </div>

            <div class="flex flex-col rounded-box bg-base-100 divide-y divide-base-200">
                <label class="flex items-center justify-between gap-3 px-3 py-2.5 cursor-pointer hover:bg-base-content/5 rounded-t-box">
                    <span class="text-sm">Accept transactions</span>
                    <input type="checkbox" class="toggle toggle-primary toggle-sm" aria-label="Accept transactions"
                        :checked="status.enabled" :disabled="!!busy" @change="save({ enabled: $event.target.checked })" />
                </label>
                <div class="flex items-center justify-between gap-3 px-3 py-2">
                    <label for="wallet_webhook_account" class="text-sm shrink-0">Default account</label>
                    <select id="wallet_webhook_account" class="select select-sm w-auto max-w-[60%] min-w-40"
                        :value="status.default_account_tag_id ?? ''" :disabled="!!busy"
                        @change="save({ default_account_tag_id: $event.target.value ? Number($event.target.value) : null })">
                        <option value="">No default account</option>
                        <option v-for="account in accounts" :key="account.id" :value="account.id">
                            {{ account.emoji }} {{ account.title }}
                        </option>
                    </select>
                </div>
                <label class="flex items-center justify-between gap-3 px-3 py-2.5 cursor-pointer hover:bg-base-content/5 rounded-b-box">
                    <span class="min-w-0">
                        <span class="text-sm block">Auto-match category from past merchants</span>
                        <span class="text-xs text-base-content/50 block">“Starbucks” gets the tags you gave Starbucks last time</span>
                    </span>
                    <input type="checkbox" class="toggle toggle-primary toggle-sm shrink-0"
                        aria-label="Auto-match category from past merchants"
                        :checked="status.auto_match_tags" :disabled="!!busy" @change="save({ auto_match_tags: $event.target.checked })" />
                </label>
            </div>

            <div class="flex flex-wrap items-center justify-end gap-1">
                <button type="button" class="btn btn-outline btn-error btn-xs" :disabled="!!busy" @click="revoke">
                    Revoke
                </button>
                <button type="button" class="btn btn-outline btn-xs" :disabled="!!busy" @click="generate">
                    <span v-if="busy === 'token'" class="loading loading-spinner loading-xs"></span>
                    <RefreshCw v-else :size="14" />
                    Rotate token
                </button>
                <button type="button" class="btn btn-primary btn-xs" :disabled="!!busy || !status.enabled" @click="sendTest">
                    <span v-if="busy === 'test'" class="loading loading-spinner loading-xs"></span>
                    <Zap v-else :size="14" />
                    Send test transaction
                </button>
            </div>
            <Transition name="ww-fade">
                <p v-if="lastTest" class="text-xs text-success flex items-center gap-1" role="status">
                    <CircleCheck :size="14" aria-hidden="true" />
                    {{ lastTest }}
                </p>
            </Transition>
        </template>

        <details class="rounded-box bg-base-100 px-3 py-2" :open="guideOpen" @toggle="guideOpen = $event.target.open">
            <summary class="text-sm font-medium cursor-pointer py-1 rounded-field hover:bg-base-200 -mx-1 px-1">Setup guide</summary>
            <div role="tablist" aria-label="Setup guide" class="tabs tabs-box tabs-sm mt-2 mb-3">
                <button v-for="item in guides" :key="item.id" type="button" role="tab" class="tab flex-1 flex-nowrap gap-1 px-2 whitespace-nowrap text-xs sm:text-sm"
                    :class="{ 'tab-active': guide === item.id }" :aria-selected="guide === item.id"
                    :tabindex="guide === item.id ? 0 : -1" @click="guide = item.id">
                    <component :is="item.icon" :size="14" aria-hidden="true" />
                    {{ item.label }}
                </button>
            </div>

            <div role="tabpanel" class="pb-2 ww-panel" :key="guide">
                <template v-if="guide === 'ios'">
                    <ol class="text-sm text-base-content/70 list-decimal pl-5 space-y-1.5 mb-3">
                        <li>Open <b>Shortcuts</b> → <b>Automation</b> → <b>+</b> → <b>Transaction</b>, pick your Wallet cards and choose <b>Run Immediately</b>.</li>
                        <li>Add the action <b>Get Contents of URL</b> and paste your webhook URL.</li>
                        <li>Tap <b>Show More</b>: Method <b>POST</b>, Request Body <b>JSON</b>, and add the fields below — insert <b>Shortcut Input</b> → Amount, Merchant and Card or Pass.</li>
                        <li>Pay with Apple Pay — the purchase shows up in FundsFlow a second later.</li>
                    </ol>
                </template>
                <template v-else-if="guide === 'android'">
                    <p class="text-xs font-medium text-base-content/80 mb-1">MacroDroid</p>
                    <ol class="text-sm text-base-content/70 list-decimal pl-5 space-y-1.5 mb-3">
                        <li>Trigger: <b>Notification Received</b> → app <b>Google Wallet</b> (or your bank’s app).</li>
                        <li>Action: <b>HTTP Request</b> → <b>POST</b> to your webhook URL, content type <b>application/json</b>, with the body below.</li>
                    </ol>
                    <p class="text-xs font-medium text-base-content/80 mb-1">Tasker</p>
                    <ol class="text-sm text-base-content/70 list-decimal pl-5 space-y-1.5 mb-3">
                        <li>Profile: <b>Event → UI → Notification</b>, owner app <b>Google Wallet</b>.</li>
                        <li>Task: <b>Net → HTTP Request</b>, method <b>POST</b>, your webhook URL, body <code class="text-xs">{"text":"%evtprm3","title":"%evtprm2","source":"tasker"}</code>.</li>
                    </ol>
                    <p class="text-xs text-base-content/60 mb-3">The amount and merchant are read from the notification, e.g. “Paid €4.50 at Cafe”.</p>
                </template>
                <template v-else>
                    <p class="text-sm text-base-content/70 mb-2">
                        Send the token as <code class="text-xs">Authorization: Bearer</code> or in the URL. Only
                        <code class="text-xs">amount</code> is required; <code class="text-xs">merchant</code>,
                        <code class="text-xs">account</code>, <code class="text-xs">tags</code>, <code class="text-xs">date</code>,
                        <code class="text-xs">type</code> (expense / income) and <code class="text-xs">id</code> are optional.
                    </p>
                </template>

                <div class="relative">
                    <pre class="text-[11px] font-mono bg-base-200 rounded-box p-2.5 pr-9 overflow-x-auto whitespace-pre-wrap break-all"
                        data-testid="wallet-webhook-snippet">{{ snippet }}</pre>
                    <button type="button" class="btn btn-ghost btn-xs btn-square absolute top-1.5 right-1.5"
                        :aria-label="guide === 'curl' ? 'Copy cURL command' : 'Copy JSON body'" @click="copy(snippet, 'snippet')">
                        <Check v-if="copied === 'snippet'" :size="14" class="text-success" />
                        <Copy v-else :size="14" />
                    </button>
                </div>
            </div>
        </details>
    </section>
</template>

<script setup>
import {
    Apple,
    Braces,
    Check,
    CircleCheck,
    Copy,
    KeyRound,
    RefreshCw,
    Smartphone,
    TriangleAlert,
    Webhook,
    Zap,
} from '@lucide/vue'
import { computed, onMounted, ref } from 'vue'
import { askConfirm } from '../services/confirmDialog.js'
import { apiErrorMessage, formatDate, formatMoney } from '../services/formatters'
import { useTagsStore } from '../services/tags'
import toasts from '../services/toasts'
import { useTransactionsStore } from '../services/transactions'
import {
    createWalletWebhookToken,
    getWalletWebhook,
    revokeWalletWebhook,
    sendWalletWebhookTest,
    updateWalletWebhook,
} from '../services/walletWebhook.js'
import LoadingBlock from './LoadingBlock.vue'

const tagsStore = useTagsStore()
const transactionsStore = useTransactionsStore()

const status = ref({ configured: false, enabled: false, received_count: 0, webhook_url_base: '' })
const loading = ref(false)
const loaded = ref(false)
const busy = ref('')
const plainToken = ref('')
const plainUrl = ref('')
const copied = ref('')
const lastTest = ref('')
const guide = ref('ios')
const guideOpen = ref(true)

const guides = [
    { id: 'ios', label: 'Apple Pay (iOS)', icon: Apple },
    { id: 'android', label: 'Google Wallet (Android)', icon: Smartphone },
    { id: 'curl', label: 'JSON / cURL', icon: Braces },
]

const accounts = computed(() => tagsStore.accounts)

const maskedToken = computed(() => (status.value.token_prefix ? status.value.token_prefix + '••••••••' : '<token>'))

const statusLabel = computed(() => {
    const s = status.value
    if (!s.configured) return 'Not configured'
    const parts = [s.enabled ? 'Active' : 'Paused', s.received_count + ' received']
    if (s.last_received_at) parts.push('Last ' + formatDate(s.last_received_at))
    return parts.join(' · ')
})

const statusBadge = computed(() => {
    if (!status.value.configured) return 'badge-ghost'
    return status.value.enabled ? 'badge-success' : 'badge-warning'
})

const secretRows = computed(() => [
    { key: 'url', label: 'Webhook URL', value: plainUrl.value },
    { key: 'token', label: 'Bearer token', value: plainToken.value },
])

const snippet = computed(() => {
    if (guide.value === 'ios') {
        return JSON.stringify(
            { amount: '‹Amount›', merchant: '‹Merchant›', card: '‹Card or Pass›', source: 'apple_pay' },
            null,
            2,
        )
    }
    if (guide.value === 'android') {
        return JSON.stringify({ text: '[notification]', title: '[notification_title]', source: 'macrodroid' }, null, 2)
    }
    const base = status.value.webhook_url_base || 'https://…/api/webhooks/wallet'
    const body = JSON.stringify({ amount: '120.50', merchant: 'Silpo', account: 'Mono Black', tags: 'Groceries' })
    return (
        'curl -X POST ' +
        base +
        ' \\\n  -H "Authorization: Bearer ' +
        (plainToken.value || '<your-token>') +
        '" \\\n  -H "Content-Type: application/json" \\\n  -d \'' +
        body +
        "'"
    )
})

const apply = (data) => {
    status.value = { ...status.value, ...data }
}

const refresh = async () => {
    loading.value = true
    try {
        const { data } = await getWalletWebhook()
        apply(data)
        loaded.value = true
    } catch (error) {
        toasts.error(apiErrorMessage(error, 'Could not load the wallet webhook: '))
    } finally {
        loading.value = false
    }
}

const copy = async (value, key) => {
    try {
        await navigator.clipboard.writeText(value)
        copied.value = key
        window.setTimeout(() => {
            if (copied.value === key) copied.value = ''
        }, 1500)
    } catch {
        toasts.error('Could not copy')
    }
}

const generate = async () => {
    if (status.value.configured) {
        const ok = await askConfirm({
            title: 'Rotate webhook token',
            message:
                'The old URL and token stop working immediately. Update your Shortcuts, MacroDroid or Tasker automation afterwards.',
            actionLabel: 'Rotate',
            danger: true,
        })
        if (!ok) return
    }
    busy.value = 'token'
    try {
        const { data } = await createWalletWebhookToken()
        plainToken.value = data.token
        plainUrl.value = data.webhook_url
        apply(data)
        toasts.success(data.message || 'Webhook token created!')
    } catch (error) {
        toasts.error(apiErrorMessage(error, 'Could not create the token: '))
    } finally {
        busy.value = ''
    }
}

const save = async (patch) => {
    busy.value = 'save'
    try {
        const { data } = await updateWalletWebhook(patch)
        apply(data)
        toasts.success(data.message || 'Webhook settings saved!')
    } catch (error) {
        toasts.error(apiErrorMessage(error, 'Could not save: '))
        await refresh()
    } finally {
        busy.value = ''
    }
}

const revoke = async () => {
    const ok = await askConfirm({
        title: 'Revoke webhook token',
        message: 'Your phone automations will stop logging payments until you generate a new token.',
        actionLabel: 'Revoke',
        danger: true,
    })
    if (!ok) return
    busy.value = 'revoke'
    try {
        const { data } = await revokeWalletWebhook()
        plainToken.value = ''
        plainUrl.value = ''
        lastTest.value = ''
        apply(data)
        toasts.success(data.message || 'Webhook token revoked.')
    } catch (error) {
        toasts.error(apiErrorMessage(error, 'Could not revoke: '))
    } finally {
        busy.value = ''
    }
}

const sendTest = async () => {
    busy.value = 'test'
    try {
        const { data } = await sendWalletWebhookTest()
        if (data.status) apply(data.status)
        const tx = data.transaction
        if (tx?.id) transactionsStore.mergeTransaction(tx)
        const account = (tx?.tags || []).find((tag) => tag.role === 'account')
        lastTest.value = tx
            ? tx.note +
              ' · ' +
              formatMoney(tx.amount) +
              (account ? ' → ' + account.title : '') +
              (data.duplicate ? ' (already sent)' : '')
            : ''
        if (data.duplicate) toasts.info(data.message)
        else toasts.success(data.message || 'Test transaction created!')
    } catch (error) {
        toasts.error(apiErrorMessage(error, 'Test failed: '))
    } finally {
        busy.value = ''
    }
}

onMounted(refresh)
</script>

<style scoped>
.ww-fade-enter-active,
.ww-fade-leave-active {
    transition: opacity 0.2s ease, transform 0.2s ease;
}
.ww-fade-enter-from,
.ww-fade-leave-to {
    opacity: 0;
    transform: translateY(-2px);
}
.ww-panel {
    animation: ww-in 0.2s ease;
}
@keyframes ww-in {
    from {
        opacity: 0;
    }
    to {
        opacity: 1;
    }
}
</style>
