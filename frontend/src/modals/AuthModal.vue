<template>
    <dialog id="auth_modal" ref="dialogRef" class="modal" aria-labelledby="auth_modal_title" @close="onClosed">
        <div class="modal-box max-w-sm">
            <template v-if="mode === 'login' || mode === 'register'">
                <h2 id="auth_modal_title" class="sr-only">{{ mode === 'register' ? 'Create an account' : 'Log in' }}</h2>
                <div class="flex items-center gap-2 mb-4">
                    <div role="tablist" aria-label="Account" class="tabs tabs-box flex-1 justify-center">
                        <button v-for="tab in tabs" :key="tab.mode" type="button" role="tab" class="tab flex-1"
                            :class="{ 'tab-active': mode === tab.mode }" :aria-selected="mode === tab.mode"
                            :tabindex="mode === tab.mode ? 0 : -1" @click="setMode(tab.mode)"
                            @keydown.left.prevent="setMode(tab.mode === 'login' ? 'register' : 'login')"
                            @keydown.right.prevent="setMode(tab.mode === 'login' ? 'register' : 'login')">
                            {{ tab.label }}
                        </button>
                    </div>
                    <button type="button" class="btn btn-ghost btn-sm btn-square" aria-label="Close" @click="close">
                        <X :size="18" />
                    </button>
                </div>

                <form novalidate @submit.prevent="handleSubmit">
                    <input v-if="mode === 'register'" ref="nameInput" v-model="credentials.name" type="text"
                        placeholder="Name" aria-label="Name" autocomplete="name" class="input w-full mb-3" maxlength="255"
                        required @input="clearError" />

                    <input ref="emailInput" v-model="credentials.email" type="email" placeholder="Email" aria-label="Email"
                        autocomplete="email" class="input w-full mb-3" maxlength="255" required @input="clearError" />

                    <PasswordInput v-model="credentials.password"
                        :autocomplete="mode === 'register' ? 'new-password' : 'current-password'"
                        :invalid="Boolean(error)" @input="clearError" />

                    <p v-if="mode === 'register'" class="text-xs text-base-content/60 mt-1.5">At least 8 characters</p>
                    <div v-else class="flex justify-end mt-1.5">
                        <button type="button" class="link link-hover text-xs text-base-content/70" @click="setMode('forgot')">
                            Forgot password?
                        </button>
                    </div>

                    <AuthError :message="error" />

                    <button type="submit" class="btn btn-primary w-full mt-4" :disabled="authStore.isLoading">
                        <span v-if="authStore.isLoading" class="loading loading-spinner loading-sm"></span>
                        <UserPlus v-else-if="mode === 'register'" :size="20" />
                        <LogIn v-else :size="20" />
                        {{ mode === 'register' ? 'Create account' : 'Log in' }}
                    </button>
                </form>

                <div class="divider text-xs text-base-content/60 my-4">or</div>

                <div class="grid grid-cols-1 min-[360px]:grid-cols-3 gap-2">
                    <a :href="googleAuthUrl" class="btn btn-outline btn-sm border-base-300 gap-1.5 px-2"
                        aria-label="Continue with Google">
                        <svg height="16" width="16" aria-hidden="true" viewBox="-0.5 0 48 48" version="1.1">
                        <path
                        d="M9.82727273,24 C9.82727273,22.4757333 10.0804318,21.0144 10.5322727,19.6437333 L2.62345455,13.6042667 C1.08206818,16.7338667 0.213636364,20.2602667 0.213636364,24 C0.213636364,27.7365333 1.081,31.2608 2.62025,34.3882667 L10.5247955,28.3370667 C10.0772273,26.9728 9.82727273,25.5168 9.82727273,24"
                        fill="#FBBC05">
                        </path>
                        <path
                        d="M23.7136364,10.1333333 C27.025,10.1333333 30.0159091,11.3066667 32.3659091,13.2266667 L39.2022727,6.4 C35.0363636,2.77333333 29.6954545,0.533333333 23.7136364,0.533333333 C14.4268636,0.533333333 6.44540909,5.84426667 2.62345455,13.6042667 L10.5322727,19.6437333 C12.3545909,14.112 17.5491591,10.1333333 23.7136364,10.1333333"
                        fill="#EB4335">
                        </path>
                        <path
                        d="M23.7136364,37.8666667 C17.5491591,37.8666667 12.3545909,33.888 10.5322727,28.3562667 L2.62345455,34.3946667 C6.44540909,42.1557333 14.4268636,47.4666667 23.7136364,47.4666667 C29.4455,47.4666667 34.9177955,45.4314667 39.0249545,41.6181333 L31.5177727,35.8144 C29.3995682,37.1488 26.7323182,37.8666667 23.7136364,37.8666667"
                        fill="#34A853">
                        </path>
                        <path
                        d="M46.1454545,24 C46.1454545,22.6133333 45.9318182,21.12 45.6113636,19.7333333 L23.7136364,19.7333333 L23.7136364,28.8 L36.3181818,28.8 C35.6879545,31.8912 33.9724545,34.2677333 31.5177727,35.8144 L39.0249545,41.6181333 C43.3393409,37.6138667 46.1454545,31.6490667 46.1454545,24"
                        fill="#4285F4">
                        </path>
                        </svg>
                        Google
                    </a>
                    <a :href="githubAuthUrl" class="btn btn-outline btn-sm border-base-300 gap-1.5 px-2"
                        aria-label="Continue with GitHub">
                        <svg height="17" width="17" aria-hidden="true" fill="currentColor" viewBox="0 0 24 24" version="1.1">
                        <path
                        d="M12 1C5.9225 1 1 5.9225 1 12C1 16.8675 4.14875 20.9787 8.52125 22.4362C9.07125 22.5325 9.2775 22.2025 9.2775 21.9137C9.2775 21.6525 9.26375 20.7862 9.26375 19.865C6.5 20.3737 5.785 19.1912 5.565 18.5725C5.44125 18.2562 4.905 17.28 4.4375 17.0187C4.0525 16.8125 3.5025 16.3037 4.42375 16.29C5.29 16.2762 5.90875 17.0875 6.115 17.4175C7.105 19.0812 8.68625 18.6137 9.31875 18.325C9.415 17.61 9.70375 17.1287 10.02 16.8537C7.5725 16.5787 5.015 15.63 5.015 11.4225C5.015 10.2262 5.44125 9.23625 6.1425 8.46625C6.0325 8.19125 5.6475 7.06375 6.2525 5.55125C6.2525 5.55125 7.17375 5.2625 9.2775 6.67875C10.1575 6.43125 11.0925 6.3075 12.0275 6.3075C12.9625 6.3075 13.8975 6.43125 14.7775 6.67875C16.8813 5.24875 17.8025 5.55125 17.8025 5.55125C18.4075 7.06375 18.0225 8.19125 17.9125 8.46625C18.6138 9.23625 19.04 10.2125 19.04 11.4225C19.04 15.6437 16.4688 16.5787 14.0213 16.8537C14.42 17.1975 14.7638 17.8575 14.7638 18.8887C14.7638 20.36 14.75 21.5425 14.75 21.9137C14.75 22.2025 14.9563 22.5462 15.5063 22.4362C19.8513 20.9787 23 16.8537 23 12C23 5.9225 18.0775 1 12 1Z">
                        </path>
                        </svg>
                        GitHub
                    </a>
                    <button type="button" class="btn btn-outline btn-sm border-base-300 gap-1.5 px-2"
                        aria-label="Continue with Telegram" @click="setMode('telegram')">
                        <svg height="16" width="16" aria-hidden="true" viewBox="0 0 24 24">
                        <path fill="#26A5E4"
                        d="M11.944 0A12 12 0 0 0 0 12a12 12 0 0 0 12 12 12 12 0 0 0 12-12A12 12 0 0 0 12 0a12 12 0 0 0-.056 0zm4.962 7.224c.1-.002.321.023.465.14a.506.506 0 0 1 .171.325c.016.093.036.306.02.472-.18 1.898-.962 6.502-1.36 8.627-.168.9-.499 1.201-.82 1.23-.696.065-1.225-.46-1.9-.902-1.056-.693-1.653-1.124-2.678-1.8-1.185-.78-.417-1.21.258-1.91.177-.184 3.247-2.977 3.307-3.23.007-.032.014-.15-.056-.212s-.174-.041-.249-.024c-.106.024-1.793 1.14-5.061 3.345-.48.33-.913.49-1.302.48-.428-.008-1.252-.241-1.865-.44-.752-.245-1.349-.374-1.297-.789.027-.216.325-.437.893-.663 3.498-1.524 5.83-2.529 6.998-3.014 3.332-1.386 4.025-1.627 4.476-1.635z" />
                        </svg>
                        Telegram
                    </button>
                </div>
            </template>

            <template v-else-if="mode === 'telegram'">
                <ModalHeader title-id="auth_modal_title" :icon="Send">Log in with Telegram</ModalHeader>

                <p class="text-sm text-base-content/60 mb-4">
                    Open <a :href="telegramBotUrl" target="_blank" rel="noopener" class="link link-primary">the bot</a>, send
                    <code>/website</code>, and enter the code you get below
                </p>

                <form @submit.prevent="submitTelegramCode">
                    <input ref="codeInput" v-model="telegramCode" type="text" inputmode="text" autocomplete="one-time-code"
                        maxlength="9" placeholder="K7QM-2XPA" aria-label="Code from the bot"
                        class="input w-full font-mono uppercase tracking-wider" :class="{ 'input-error': error }"
                        @input="onCodeInput" />

                    <AuthError :message="error" />

                    <div class="modal-action justify-between">
                        <button type="button" class="btn btn-ghost" @click="setMode('login')">Back</button>
                        <button type="submit" class="btn btn-primary"
                            :disabled="authStore.isLoading || normalizeTelegramCode(telegramCode).length !== TELEGRAM_CODE_LENGTH">
                            <span v-if="authStore.isLoading" class="loading loading-spinner loading-sm"></span>
                            <LogIn v-else :size="20" />
                            Log in
                        </button>
                    </div>
                </form>
            </template>

            <template v-else-if="mode === 'forgot'">
                <ModalHeader title-id="auth_modal_title" :icon="KeyRound">Reset password</ModalHeader>

                <template v-if="!resetSentTo">
                    <p class="text-sm text-base-content/60 mb-4">Enter your account email and we'll send a link to set a new password.</p>

                    <form novalidate @submit.prevent="submitForgot">
                        <input ref="forgotInput" v-model="credentials.email" type="email" placeholder="Email"
                            aria-label="Email" autocomplete="email" class="input w-full" maxlength="255" required
                            :class="{ 'input-error': error }" @input="clearError" />

                        <AuthError :message="error" />

                        <button type="submit" class="btn btn-primary w-full mt-4"
                            :disabled="authStore.isLoading || !credentials.email.trim()">
                            <span v-if="authStore.isLoading" class="loading loading-spinner loading-sm"></span>
                            <Mail v-else :size="20" />
                            Send reset link
                        </button>
                    </form>
                </template>

                <div v-else role="status" class="flex flex-col gap-2 text-sm">
                    <div class="flex items-center gap-2 font-medium">
                        <MailCheck :size="20" class="text-success shrink-0" />
                        Check your email
                    </div>
                    <p class="text-base-content/70">
                        If an account exists for <span class="font-medium break-all">{{ resetSentTo }}</span>, a reset link
                        is on its way. It expires in 60 minutes.
                    </p>
                </div>

                <button type="button" class="btn btn-ghost btn-sm mt-4" @click="setMode('login')">
                    <ArrowLeft :size="16" />
                    Back to log in
                </button>
            </template>

            <template v-else-if="mode === 'reset'">
                <ModalHeader title-id="auth_modal_title" :icon="KeyRound">Set a new password</ModalHeader>

                <p class="text-sm text-base-content/60 mb-4">
                    For <span class="font-medium text-base-content break-all">{{ reset.email }}</span>
                </p>

                <form novalidate @submit.prevent="submitReset">
                    <PasswordInput ref="resetPassword" v-model="reset.password" autocomplete="new-password"
                        placeholder="New password" :invalid="Boolean(error)" @input="clearError" />
                    <p class="text-xs text-base-content/60 mt-1.5">At least 8 characters</p>

                    <AuthError :message="error">
                        <button v-if="resetExpired" type="button" class="link font-medium" @click="setMode('forgot')">
                            Request a new link
                        </button>
                    </AuthError>

                    <button type="submit" class="btn btn-primary w-full mt-4"
                        :disabled="authStore.isLoading || reset.password.length < 8">
                        <span v-if="authStore.isLoading" class="loading loading-spinner loading-sm"></span>
                        <KeyRound v-else :size="20" />
                        Update password
                    </button>
                </form>
            </template>
        </div>
        <form method="dialog" class="modal-backdrop">
            <button>close</button>
        </form>
    </dialog>
</template>

<script setup>
import { ArrowLeft, KeyRound, LogIn, Mail, MailCheck, Send, UserPlus, X } from '@lucide/vue'
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import AuthError from '../components/auth/AuthError.vue'
import PasswordInput from '../components/auth/PasswordInput.vue'
import ModalHeader from '../components/ModalHeader.vue'
import { useAuthStore } from './../services/auth.js'
import { withCampaign } from './../services/campaign.js'
import { useDialogOpen } from '../services/dialogOpen.js'
import { withSignupSource } from './../services/signupSource.js'
import { formatTelegramCode, normalizeTelegramCode, TELEGRAM_CODE_LENGTH } from './../services/telegramCode.js'
import { takeStashedInitData } from './../services/telegramWebApp.js'
import toasts from './../services/toasts.js'

const googleAuthUrl = withCampaign(withSignupSource(import.meta.env.VITE_API_URL + '/auth/google'))
const githubAuthUrl = withCampaign(withSignupSource(import.meta.env.VITE_API_URL + '/auth/github'))
const telegramBotUrl = `https://t.me/${import.meta.env.VITE_TELEGRAM_BOT_USERNAME}`

const tabs = [
    { mode: 'login', label: 'Log in' },
    { mode: 'register', label: 'Register' },
]

const authStore = useAuthStore()
const { isOpen } = useDialogOpen('auth_modal')

const dialogRef = ref(null)
const nameInput = ref(null)
const emailInput = ref(null)
const codeInput = ref(null)
const forgotInput = ref(null)
const resetPassword = ref(null)

// login | register | telegram | forgot | reset
const mode = ref('login')
const error = ref('')
const telegramCode = ref('')
const resetSentTo = ref('')
const reset = ref({ token: '', email: '', password: '' })
const credentials = ref({ name: '', email: '', password: '' })

const resetExpired = computed(() => mode.value === 'reset' && /invalid or has expired/i.test(error.value))

const clearError = () => {
    error.value = ''
}

const focusFirst = async () => {
    await nextTick()
    if (mode.value === 'register') nameInput.value?.focus()
    else if (mode.value === 'login') emailInput.value?.focus()
    else if (mode.value === 'telegram') codeInput.value?.focus()
    else if (mode.value === 'forgot') forgotInput.value?.focus()
    else if (mode.value === 'reset') resetPassword.value?.focus()
}

const setMode = (next) => {
    error.value = ''
    if (next === 'forgot') resetSentTo.value = ''
    mode.value = next
    focusFirst()
}

watch(isOpen, (open) => {
    if (open) focusFirst()
})

const close = () => dialogRef.value?.close()

// URL hand-offs (reset link, Telegram code) run during setup, before the dialog is in the DOM.
let openWhenMounted = false
const openDialog = () => {
    const el = dialogRef.value ?? document.getElementById('auth_modal')
    if (!el) {
        openWhenMounted = true
        return
    }
    if (!el.open) el.showModal()
}

onMounted(() => {
    if (openWhenMounted) openDialog()
})

// Closing always comes back to a clean login form (no Telegram/reset screen, no password).
const onClosed = () => {
    mode.value = 'login'
    error.value = ''
    telegramCode.value = ''
    resetSentTo.value = ''
    credentials.value.password = ''
    reset.value = { token: '', email: '', password: '' }
}

const maybeLinkTelegramWebApp = async () => {
    const initData = takeStashedInitData()

    if (!initData) return

    await authStore.linkTelegramWebApp(initData)
}

const dropFromHash = (keys) => {
    const params = new URLSearchParams(window.location.hash.replace(/^#/, ''))
    for (const key of keys) params.delete(key)
    const hash = params.toString()
    window.history.replaceState({}, '', window.location.pathname + window.location.search + (hash ? `#${hash}` : ''))
}

const consumeAuthHash = async () => {
    const params = new URLSearchParams(window.location.hash.replace(/^#/, ''))
    const token = params.get('token')
    const authError = params.get('auth_error')
    const resetToken = params.get('reset_token')

    if (token) {
        authStore.setToken(token)
        await authStore.checkAuth()
        await maybeLinkTelegramWebApp()
        dropFromHash(['token'])
    }

    if (authError) {
        toasts.error(authError)
        dropFromHash(['auth_error'])
    }

    // Password reset link from the email: the token stays in memory only.
    if (resetToken) {
        reset.value = { token: resetToken, email: params.get('email') ?? '', password: '' }
        dropFromHash(['reset_token', 'email'])
        mode.value = 'reset'
        openDialog()
    }
}

consumeAuthHash()

const consumeTelegramCodeQuery = async () => {
    const params = new URLSearchParams(window.location.search)
    const fromQuery = params.get('telegram_code')
    const hashParams = new URLSearchParams(window.location.hash.replace(/^#/, ''))
    const fromHash = hashParams.get('telegram_code')
    const raw = normalizeTelegramCode(fromQuery || fromHash)

    if (!raw) return

    mode.value = 'telegram'
    telegramCode.value = formatTelegramCode(raw)

    // Drop the code from the URL before login so a refresh cannot reuse it in the bar
    params.delete('telegram_code')
    const search = params.toString()
    const next = window.location.pathname + (search ? `?${search}` : '')
    window.history.replaceState({}, '', next)

    openDialog()

    const ok = await authStore.loginWithTelegramCode(raw)
    if (!ok) {
        error.value = authStore.lastError
        return
    }

    await maybeLinkTelegramWebApp()
    close()
}

consumeTelegramCodeQuery()

const localError = () => {
    const { name, email, password } = credentials.value

    if (mode.value === 'register' && !name.trim()) return 'Enter your name.'
    if (!email.trim()) return 'Enter your email.'
    if (!password) return 'Enter your password.'
    if (password.length < 8) return 'Password must be at least 8 characters.'

    return ''
}

const handleSubmit = async () => {
    error.value = localError()
    if (error.value) return

    const ok =
        mode.value === 'register'
            ? await authStore.register(credentials.value)
            : await authStore.login(credentials.value)

    if (!ok) {
        error.value = authStore.lastError
        return
    }

    await maybeLinkTelegramWebApp()

    credentials.value = { name: '', email: '', password: '' }
    close()
}

const onCodeInput = () => {
    telegramCode.value = formatTelegramCode(telegramCode.value)
    clearError()
}

const submitTelegramCode = async () => {
    const ok = await authStore.loginWithTelegramCode(normalizeTelegramCode(telegramCode.value))

    if (!ok) {
        error.value = authStore.lastError
        return
    }

    await maybeLinkTelegramWebApp()
    close()
}

const submitForgot = async () => {
    const email = credentials.value.email.trim()
    if (!email) return

    const ok = await authStore.forgotPassword(email)

    if (!ok) {
        error.value = authStore.lastError
        return
    }

    resetSentTo.value = email
}

const submitReset = async () => {
    const ok = await authStore.resetPassword({ ...reset.value })

    if (!ok) {
        error.value = authStore.lastError
        return
    }

    credentials.value = { name: '', email: reset.value.email, password: '' }
    reset.value = { token: '', email: '', password: '' }
    mode.value = 'login'
    await nextTick()
    document.querySelector('#auth_modal input[autocomplete="current-password"]')?.focus()
}
</script>
