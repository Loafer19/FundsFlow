<template>
    <!-- Same daisyUI drawer as the assistant (AgentDrawer.vue): its 40% black overlay fade and the
         panel slide in from the right, instead of a custom backdrop that popped in and out. -->
    <div class="drawer drawer-end settings-drawer-root" :class="{ 'settings-drawer-expanded': settingsOpen }">
        <input id="settings_drawer" type="checkbox" class="drawer-toggle" tabindex="-1" aria-hidden="true"
            :checked="settingsOpen" @change="(event) => { if (!event.target.checked) closeSettings() }" />
        <div class="drawer-side settings-drawer-side z-[70]">
        <label for="settings_drawer" aria-label="Close settings" class="drawer-overlay" />
        <aside class="settings-panel relative h-dvh w-full max-w-3xl bg-base-100 shadow-xl flex flex-col"
            role="dialog" aria-modal="true" aria-labelledby="settings_drawer_title">
            <template v-if="rendered">
            <div class="flex items-center gap-2 px-4 py-3 border-b border-base-300 shrink-0 bg-base-100 z-10">
                <button v-if="compact && tab" type="button" class="btn btn-ghost btn-sm btn-square" aria-label="Back"
                    @click="tab = ''">
                    <ChevronLeft :size="18" />
                </button>
                <h2 id="settings_drawer_title" class="card-title flex-1 truncate mb-0">
                    <SettingsIcon :size="22" class="shrink-0" />
                    {{ compact && currentSection ? currentSection.title : 'Settings' }}
                </h2>
                <button type="button" class="btn btn-ghost btn-sm btn-square" aria-label="Close" @click="closeSettings">
                    <X :size="18" />
                </button>
            </div>

            <ul v-if="compact && !tab" class="flex-1 min-h-0 overflow-y-auto overflow-x-hidden flex flex-col gap-1 p-3">
                    <li v-for="item in sections" :key="item.id">
                        <button type="button"
                            class="w-full text-left rounded-box border border-base-300 bg-base-100 px-4 py-3 flex items-center gap-3 hover:bg-base-200"
                            @click="tab = item.id">
                            <span class="shrink-0 rounded-lg p-1.5 bg-primary/15 text-primary">
                                <component :is="item.icon" :size="18" />
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block font-medium">{{ item.title }}</span>
                                <span class="block text-sm text-base-content/60">{{ item.hint }}</span>
                            </span>
                            <ChevronRight :size="18" class="text-base-content/40" />
                        </button>
                    </li>
                </ul>

            <div v-else class="flex flex-1 min-h-0">
                    <nav class="hidden md:flex w-48 shrink-0 flex-col gap-1 overflow-y-auto p-4 pr-0" aria-label="Settings sections">
                        <button v-for="item in sections" :key="item.id" type="button"
                            class="btn btn-ghost justify-start gap-2 font-medium h-auto min-h-10 py-2"
                            :class="activeSection === item.id ? 'bg-primary/15 text-primary' : 'text-base-content/80'"
                            @click="tab = item.id">
                            <component :is="item.icon" :size="18" />
                            {{ item.title }}
                        </button>
                    </nav>

                    <div class="flex-1 min-w-0 min-h-0 overflow-y-auto overflow-x-hidden p-4">
                        <template v-if="activeSection === 'appearance'">
                    <div v-if="homeScreenOffer" class="p-3 rounded-box bg-base-200 mb-3 flex items-center gap-3">
                        <span class="shrink-0 rounded-lg p-1.5 bg-primary/15 text-primary">
                            <Smartphone :size="18" />
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block font-medium text-sm">Home screen</span>
                            <span class="block text-xs text-base-content/60">Open FundsFlow straight from your phone's home screen</span>
                        </span>
                        <button type="button" class="btn btn-primary btn-sm shrink-0" @click="addToHomeScreen">
                            Add
                        </button>
                    </div>

                    <div class="p-3 rounded-box bg-base-200 mb-3">
                        <label for="formatDate" class="font-medium text-sm block mb-2">Date</label>
                        <select v-model="formatDate" class="select select-sm w-full" id="formatDate">
                            <optgroup v-for="(options, group) in formatDateOptions" :key="group" :label="group">
                                <option v-for="option in options" :key="option" :value="option">
                                    {{ dateFormatChoice(option) }}
                                </option>
                            </optgroup>
                        </select>
                    </div>

                    <div class="p-3 rounded-box bg-base-200 mb-3">
                        <div class="font-medium text-sm mb-2">Money</div>
                        <div class="flex flex-wrap gap-1.5 mb-3" role="group" aria-label="Money format">
                            <button v-for="(value, title) in formatMoneyOptions" :key="value" type="button"
                                class="btn btn-sm"
                                :class="formatMoney === value ? 'btn-primary' : 'btn-outline'"
                                :aria-pressed="formatMoney === value" @click="formatMoney = value">
                                {{ title }}
                            </button>
                        </div>
                        <label class="flex items-center justify-between gap-3 cursor-pointer rounded-field px-1 -mx-1 hover:bg-base-content/5">
                            <span class="text-sm">Show decimals</span>
                            <input v-model="decimals" type="checkbox" class="toggle toggle-primary toggle-sm" />
                        </label>
                    </div>

                    <div class="p-3 rounded-box bg-base-200 mb-3">
                        <div class="flex items-center justify-between gap-2 mb-2">
                            <label for="timezone" class="font-medium text-sm">Timezone</label>
                            <span class="text-xs text-base-content/60 font-mono shrink-0">{{ timezoneNowPreview }}</span>
                        </div>
                        <select v-model="timezone" class="select select-sm w-full" id="timezone">
                            <option v-for="tz in timezoneChoices" :key="tz" :value="tz">{{ tz }}</option>
                        </select>
                    </div>

                
                            
                    <template v-if="favoriteThemes.length">
                        <div class="text-xs text-base-content/60 mb-2">Favorites</div>
                        <div class="grid grid-cols-2 gap-2 mb-3">
                            <button v-for="theme in favoriteThemes" :key="'fav-' + theme" type="button"
                                class="theme-swatch btn btn-ghost h-auto min-h-0 p-3 gap-2 justify-start border w-full"
                                :class="themeSelected === theme ? 'border-primary' : 'border-base-300'"
                                :aria-label="themeLabel(theme)" :aria-pressed="themeSelected === theme"
                                @click="themeSelected = theme">
                                <span class="theme-chips flex gap-0.5 shrink-0" :data-theme="theme">
                                    <span class="chip bg-primary"></span>
                                    <span class="chip bg-secondary"></span>
                                    <span class="chip bg-accent"></span>
                                    <span class="chip bg-base-100 border border-base-300"></span>
                                </span>
                                <span class="text-sm truncate flex-1 text-left">{{ themeLabel(theme) }}</span>
                                <span class="text-sm shrink-0 hover:opacity-70" role="button" tabindex="0"
                                    :aria-label="'Unfavorite ' + theme"
                                    @click.stop="toggleFavorite(theme)"
                                    @keydown.enter.stop.prevent="toggleFavorite(theme)">★</span>
                            </button>
                        </div>
                        <hr class="border-base-300 mb-3" />
                    </template>

                    <div class="grid grid-cols-2 gap-2">
                        <button v-for="theme in otherThemes" :key="theme" type="button"
                            class="theme-swatch btn btn-ghost h-auto min-h-0 p-3 gap-2 justify-start border w-full"
                            :class="themeSelected === theme ? 'border-primary' : 'border-base-300'"
                            :aria-label="themeLabel(theme)" :aria-pressed="themeSelected === theme"
                            @click="themeSelected = theme">
                            <span class="theme-chips flex gap-0.5 shrink-0" :data-theme="theme">
                                <span class="chip bg-primary"></span>
                                <span class="chip bg-secondary"></span>
                                <span class="chip bg-accent"></span>
                                <span class="chip bg-base-100 border border-base-300"></span>
                            </span>
                            <span class="text-sm truncate flex-1 text-left">{{ themeLabel(theme) }}</span>
                            <span class="text-sm shrink-0 opacity-50 hover:opacity-100" role="button" tabindex="0"
                                :aria-label="'Favorite ' + theme"
                                @click.stop="toggleFavorite(theme)"
                                @keydown.enter.stop.prevent="toggleFavorite(theme)">☆</span>
                        </button>
                    </div>
                
                        </template>

                        <template v-else-if="activeSection === 'account'">
                    <form @submit.prevent="saveProfile" class="mb-4">
                        <label for="profile_name" class="font-medium text-sm block mb-2">Name</label>
                        <div class="flex gap-2">
                            <input id="profile_name" v-model="profileName" type="text" placeholder="Your name"
                                autocomplete="name" class="input w-full" :class="{ 'input-error': profileError }"
                                maxlength="255" required />
                            <button type="submit" class="btn btn-primary" :disabled="savingProfile || !profileDirty">
                                <span v-if="savingProfile" class="loading loading-spinner loading-xs"></span>
                                Save
                            </button>
                        </div>
                        <p v-if="profileError" class="text-error text-sm mt-1">{{ profileError }}</p>
                    </form>

                    <form @submit.prevent="saveCredentials" class="mb-4">
                        <div class="font-medium text-sm mb-2">Login credentials</div>
                        <input v-model="credentialsForm.email" type="email" placeholder="Email" aria-label="Email"
                            class="input w-full" :class="credentialErrors.email ? 'input-error mb-1' : 'mb-4'"
                            maxlength="255" required />
                        <p v-if="credentialErrors.email" class="text-error text-sm mb-4">{{ credentialErrors.email }}</p>
                        <input v-model="credentialsForm.password" type="password" placeholder="New password"
                            aria-label="New password" class="input w-full"
                            :class="credentialErrors.password ? 'input-error mb-1' : 'mb-4'" minlength="8"
                            maxlength="255" required />
                        <p v-if="credentialErrors.password" class="text-error text-sm mb-4">{{ credentialErrors.password }}</p>
                        <div class="flex justify-end">
                            <button type="submit" class="btn btn-primary btn-sm" :disabled="savingCredentials">
                                <span v-if="savingCredentials" class="loading loading-spinner loading-xs"></span>
                                <KeyRound v-else :size="20" />
                                Save
                            </button>
                        </div>
                    </form>

                    <div class="flex flex-col gap-2 mb-6">
                        <div v-for="provider in oauthProviders" :key="provider.id"
                            class="flex items-center gap-2 p-3 rounded-box bg-base-200">
                            <span class="font-medium w-24 shrink-0">{{ provider.title }}</span>
                            <span v-if="provider.identity" class="badge badge-success badge-sm">Linked</span>
                            <span v-else class="badge badge-ghost badge-sm">Not linked</span>
                            <span v-if="provider.label"
                                class="ml-auto text-xs text-base-content/50 truncate max-w-[40%] tooltip tooltip-left"
                                :data-tip="provider.label">{{ provider.label }}</span>
                            <a v-if="!provider.identity" :href="provider.url" class="btn btn-primary btn-xs ml-auto">Link</a>
                            <span v-else class="tooltip tooltip-left before:max-w-52 before:text-left shrink-0" :class="{ 'ml-auto': !provider.label }"
                                :data-tip="canUnlink ? null : unlinkBlockedTip" :tabindex="canUnlink ? null : 0">
                                <button type="button" class="btn btn-outline btn-xs" :disabled="!canUnlink || unlinking !== ''"
                                    :aria-label="'Unlink ' + provider.title" @click="unlinkIdentity(provider.id, provider.title)">
                                    <span v-if="unlinking === provider.id" class="loading loading-spinner loading-xs"></span>
                                    Unlink
                                </button>
                            </span>
                        </div>
                    </div>

                    <div class="rounded-box border border-error/40 p-3">
                        <div class="font-medium text-sm text-error mb-1 flex items-center gap-1.5">
                            <TriangleAlert :size="16" aria-hidden="true" />
                            Danger zone
                        </div>
                        <p class="text-xs text-base-content/60 mb-3">
                            Permanently delete your account with all transactions, tags, budgets and connections.
                            Download a backup first if you may need it.
                        </p>
                        <div class="flex justify-end">
                            <button type="button" class="btn btn-error btn-outline btn-sm" :disabled="deletingAccount"
                                @click="deleteAccount">
                                <span v-if="deletingAccount" class="loading loading-spinner loading-xs"></span>
                                <Trash2 v-else :size="16" />
                                Delete account
                            </button>
                        </div>
                    </div>
                        </template>

                        <template v-else-if="activeSection === 'connections'">
                    <div class="flex items-center gap-2 p-3 rounded-box bg-base-200 mb-3">
                        <span class="font-medium w-24 shrink-0">Telegram</span>
                        <template v-if="telegramIdentity">
                            <span class="badge badge-success badge-sm">Linked</span>
                            <span v-if="telegramLinkLabel"
                                class="ml-auto text-xs text-base-content/50 truncate max-w-[40%] tooltip tooltip-left"
                                :data-tip="telegramLinkLabel">{{ telegramLinkLabel }}</span>
                            <span class="tooltip tooltip-left before:max-w-52 before:text-left shrink-0" :class="{ 'ml-auto': !telegramLinkLabel }"
                                :data-tip="canUnlink ? null : unlinkBlockedTip" :tabindex="canUnlink ? null : 0">
                                <button type="button" class="btn btn-outline btn-xs" :disabled="!canUnlink || unlinking !== ''"
                                    aria-label="Unlink Telegram" @click="unlinkIdentity('telegram', 'Telegram')">
                                    <span v-if="unlinking === 'telegram'" class="loading loading-spinner loading-xs"></span>
                                    Unlink
                                </button>
                            </span>
                        </template>
                        <template v-else>
                            <span class="badge badge-ghost badge-sm">Not linked</span>
                            <button type="button"
                                class="btn btn-primary btn-xs ml-auto tooltip tooltip-left before:max-w-48"
                                @click="openTelegramLink" :disabled="generatingTelegramLink"
                                data-tip="Link Telegram to add transactions from chat">
                                Open Bot
                                <span v-if="generatingTelegramLink"
                                    class="loading loading-spinner loading-xs"></span>
                                <Send v-else :size="14" />
                            </button>
                        </template>
                    </div>

                    <div class="flex flex-col gap-2 p-3 rounded-box bg-base-200 mb-3">
                        <div class="flex items-center gap-2">
                            <span class="font-medium w-24 shrink-0 flex items-center gap-1">
                                <Bot :size="16" aria-hidden="true" />
                                MCP
                            </span>
                            <span v-if="mcpTokenActive" class="badge badge-success badge-sm">Token active</span>
                            <span v-else class="badge badge-ghost badge-sm">No token</span>
                        </div>
                        <div class="flex items-center gap-1 text-xs text-base-content/60">
                            <span>Personal token for MCP clients<template v-if="mcpTokenActive && mcpCreatedLabel"> · created
                                {{ mcpCreatedLabel }}</template></span>
                            <span class="tooltip before:max-w-56 before:text-left"
                                :data-tip="mcpHint" tabindex="0" role="img" :aria-label="mcpHint">
                                <Info :size="14" />
                            </span>
                        </div>
                        <code
                            class="block text-[11px] font-mono break-all bg-base-100 rounded-box px-2 py-1.5 text-base-content/60">{{
                                mcpPlainToken ? mcpConnectionUrl : mcpUrl }}</code>
                        <template v-if="mcpPlainToken">
                            <div class="text-xs text-warning">
                                Token is in the URL. Revoke anytime if it leaks.
                            </div>
                        </template>
                        <div class="flex flex-wrap justify-end gap-1">
                            <button type="button" class="btn btn-outline btn-xs" :disabled="mcpTokenBusy"
                                @click="generateMcpToken">
                                <span v-if="mcpTokenBusy" class="loading loading-spinner loading-xs"></span>
                                {{ mcpTokenActive || mcpPlainToken ? 'Regenerate' : 'Generate token' }}
                            </button>
                            <button v-if="mcpPlainToken" type="button" class="btn btn-primary btn-xs"
                                @click="copyMcpConnectionUrl">
                                {{ mcpCopied === 'url' ? 'Copied' : 'Copy connection URL' }}
                            </button>
                            <button v-if="mcpTokenActive || mcpPlainToken" type="button"
                                class="btn btn-outline btn-error btn-xs" :disabled="mcpTokenBusy"
                                @click="revokeMcpTokenAction">
                                Revoke
                            </button>
                        </div>
                    </div>

                    <div class="p-3 rounded-box bg-base-200 mb-3">
                        <div class="flex items-center justify-between gap-2 mb-1">
                            <span class="font-medium text-sm">AI assists today</span>
                            <span v-if="aiQuotaLoading" class="loading loading-spinner loading-xs"></span>
                            <span v-else class="text-sm font-mono tabular-nums">
                                {{ aiQuotaUsed }} / {{ aiQuotaLimit }}
                            </span>
                        </div>
                        <p class="text-xs text-base-content/60">
                            Receipts, voice and text help<template v-if="aiQuotaResetLabel"> · resets
                                {{ aiQuotaResetLabel }}</template>
                        </p>
                    </div>

                    <div class="mb-4">
                        <BankSync :key="bankKey" />
                    </div>

                    <div class="mb-4">
                        <WalletWebhook :key="bankKey" />
                    </div>

                    <div class="font-medium text-sm mb-2">Assistant memory</div>
                    <p class="text-sm text-base-content/60 mb-3">Things the assistant remembers about you between chats. Remove anything you don't want it to use.</p>
                    <label class="flex items-center justify-between gap-3 cursor-pointer mb-3">
                        <span class="text-sm">Let the assistant notice patterns and save guesses</span>
                        <input v-model="memoryInferences" type="checkbox" class="toggle toggle-primary toggle-sm"
                            @change="saveMemoryInferences" />
                    </label>
                    <form class="flex gap-2 mb-3" @submit.prevent="addMemory">
                        <input v-model="memoryDraft" type="text" maxlength="200" class="input input-sm flex-1"
                            placeholder="e.g. Salary arrives on the 5th" aria-label="New memory" />
                        <button type="submit" class="btn btn-sm btn-primary" :disabled="!memoryDraft.trim() || memoryBusy">Add</button>
                    </form>
                    <p v-if="!memories.length" class="text-sm text-base-content/50 mb-6">Nothing remembered yet.</p>
                    <ul v-else class="flex flex-col divide-y divide-base-200 mb-6">
                        <li v-for="memory in memories" :key="memory.id" class="flex items-center gap-2 py-1.5 text-sm">
                            <span class="min-w-0 flex-1 break-words">{{ memory.body }}</span>
                            <span v-if="memory.kind === 'guess'" class="badge badge-ghost badge-xs shrink-0"
                                :title="`Guess · ${memory.band} confidence`">Guess</span>
                            <button v-if="memory.kind === 'guess'" type="button" class="btn btn-ghost btn-xs"
                                @click="confirmMemory(memory)">Keep</button>
                            <button type="button" class="btn btn-ghost btn-xs" :aria-label="`Remove memory: ${memory.body}`"
                                @click="removeMemory(memory)">Remove</button>
                        </li>
                    </ul>
                        </template>

                        <template v-else-if="activeSection === 'data'">
                    <div class="grid grid-cols-2 gap-2 mb-4">
                        <button type="button"
                            class="text-left rounded-box border border-base-300 bg-base-100 px-3 py-3 flex items-center gap-3 hover:bg-base-200"
                            @click="openView('tags-accounts')">
                            <span class="shrink-0 rounded-lg p-1.5 bg-info/15 text-info">
                                <Tags :size="18" />
                            </span>
                            <span class="min-w-0">
                                <span class="block font-medium">Tags &amp; Accounts</span>
                                <span class="block text-xs text-base-content/60">Categories and accounts</span>
                            </span>
                        </button>
                        <button type="button"
                            class="text-left rounded-box border border-base-300 bg-base-100 px-3 py-3 flex items-center gap-3 hover:bg-base-200"
                            @click="openView('types')">
                            <span class="shrink-0 rounded-lg p-1.5 bg-warning/15 text-warning">
                                <Shapes :size="18" />
                            </span>
                            <span class="min-w-0">
                                <span class="block font-medium">Types</span>
                                <span class="block text-xs text-base-content/60">Custom fields like liters or rating</span>
                            </span>
                        </button>
                    </div>

                    <button type="button"
                        class="w-full text-left rounded-box border border-base-300 bg-base-100 px-4 py-3 flex items-center gap-3 mb-4 hover:bg-base-200"
                        @click="openImportPreview">
                        <span class="shrink-0 rounded-lg p-1.5 bg-primary/15 text-primary">
                            <FileUp :size="18" />
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block font-medium">Import statement</span>
                            <span class="block text-sm text-base-content/60">Review a bank file before anything is saved</span>
                        </span>
                    </button>

                    <div class="font-medium text-sm mb-2">Report</div>
                    <p class="text-sm text-base-content/60 mb-3 break-words whitespace-normal">{{ reportPeriodLabel }}</p>
                    <div class="p-3 rounded-box bg-base-200 grid grid-cols-2 gap-x-6 gap-y-2 mb-4">
                        <label v-for="(title, key) in reportSectionTitles" :key="key"
                            class="flex items-center justify-between gap-3 cursor-pointer rounded-field px-1 -mx-1 hover:bg-base-content/5">
                            <span class="text-sm">{{ title }}</span>
                            <input v-model="reportSections[key]" type="checkbox" class="toggle toggle-primary toggle-sm" />
                        </label>
                    </div>
                    <div class="flex flex-wrap justify-end gap-2 mb-6">
                        <button type="button" class="btn btn-outline btn-sm"
                            :disabled="!reportHasSection || reportBusy !== ''"
                            @click="sendReportToTelegram">
                            <span v-if="reportBusy === 'telegram'" class="loading loading-spinner loading-xs"></span>
                            <Send v-else :size="20" />
                            Send to Telegram
                        </button>
                        <button v-if="!inTelegram" type="button" class="btn btn-primary btn-sm"
                            :disabled="!reportHasSection || reportBusy !== ''"
                            @click="downloadReport">
                            <span v-if="reportBusy === 'download'" class="loading loading-spinner loading-xs"></span>
                            <Download v-else :size="20" />
                            Download PDF
                        </button>
                    </div>

                    <div class="font-medium text-sm mb-2">Backup</div>
                    <p class="text-sm text-base-content/60 mb-3">Tags, transactions with attachment details, budgets, recurring rules and transaction types, as one JSON file</p>
                    <div v-if="!inTelegram" class="flex justify-end">
                        <button type="button" class="btn btn-primary btn-sm" :disabled="exporting" @click="exportData">
                            <span v-if="exporting" class="loading loading-spinner loading-xs"></span>
                            <Download v-else :size="20" />
                            Download JSON
                        </button>
                    </div>
                        </template>

                        <SupportRequests v-else-if="activeSection === 'support'" :key="supportKey" />
                    </div>
            </div>

            </template>
        </aside>
        </div>
    </div>
</template>

<script setup>
import {
    Bot,
    Cable,
    ChevronLeft,
    ChevronRight,
    Database,
    Download,
    FileUp,
    Info,
    KeyRound,
    LifeBuoy,
    Palette,
    Send,
    Settings as SettingsIcon,
    Shapes,
    Smartphone,
    Tags,
    Trash2,
    TriangleAlert,
    UserRound,
    X,
} from '@lucide/vue'
import { computed, inject, markRaw, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import {
    createMcpToken,
    deleteAccount as deleteAccountRequest,
    downloadAccountExport,
    getAiQuota,
    getMcpTokenStatus,
    revokeMcpToken,
    updateCredentials,
    updatePreferences,
    updateProfile,
} from '../services/account'
import api from '../services/api'
import { useAuthStore } from '../services/auth'
import { askConfirm } from '../services/confirmDialog.js'
import {
    apiErrorMessage,
    apiFieldErrors,
    dateFormatExample,
    dateFormatLabels,
    formatDateOptions,
    formatDateTime,
    formatMoneyOptions,
    timezoneOptions,
    toLocalDateStr,
} from '../services/formatters'
import { openTelegramLinkBot, unlinkIdentity as unlinkIdentityRequest } from '../services/identities'
import { goToImport } from '../services/imports.js'
import { closeSettings, settingsOpen, settingsTabRequest, showModal, showView } from '../services/modal'
import { reportErrorMessage, requestReport, saveBlob } from '../services/report.js'
import settings, {
    updateDateFormat,
    updateDecimals,
    updateMoneyFormat,
    updateTheme,
    updateTimezone,
} from '../services/settings'
import { useTagsStore } from '../services/tags'
import {
    addToHomeScreen,
    checkHomeScreenStatus,
    isTelegramWebApp,
    onTelegramEvent,
    supportsHomeScreen,
} from '../services/telegramWebApp.js'
import toasts from '../services/toasts'
import { useTransactionsStore } from '../services/transactions'
import BankSync from './BankSync.vue'
import SupportRequests from './SupportRequests.vue'
import WalletWebhook from './WalletWebhook.vue'

const authStore = useAuthStore()

const sections = [
    { id: 'appearance', title: 'Appearance', hint: 'Date, money, timezone and theme', icon: markRaw(Palette) },
    {
        id: 'account',
        title: 'Account',
        hint: 'Name, login, password, linked accounts and account deletion',
        icon: markRaw(UserRound),
    },
    {
        id: 'connections',
        title: 'Connections',
        hint: 'Telegram, MCP, Monobank, wallet webhook, AI quota and assistant memory',
        icon: markRaw(Cable),
    },
    {
        id: 'data',
        title: 'Data & reports',
        hint: 'Tags and types, import a statement, export a backup, or download a report',
        icon: markRaw(Database),
    },
    { id: 'support', title: 'Support', hint: 'Feedback and requests', icon: markRaw(LifeBuoy) },
]
const TAB_ALIASES = {
    formatting: 'appearance',
    theme: 'appearance',
    accounts: 'account',
    bank: 'connections',
    report: 'data',
}
const tab = ref('appearance')
const compact = ref(typeof window !== 'undefined' && window.innerWidth < 768)
const currentSection = computed(() => sections.find((item) => item.id === tab.value) ?? null)
const activeSection = computed(() => tab.value || (!compact.value ? 'appearance' : ''))
const supportKey = ref(0)
const bankKey = ref(0)
const exporting = ref(false)

// Assistant memory (long-term notes the assistant keeps between chats).
const memories = ref([])
const memoryInferences = ref(true)
const memoryDraft = ref('')
const memoryBusy = ref(false)
const loadMemories = async () => {
    try {
        const { data } = await api.get('/account/memory')
        memories.value = Array.isArray(data.memories) ? data.memories : []
        memoryInferences.value = data.inferences !== false
    } catch {
        // Non-fatal: the section just stays empty.
    }
}
const saveMemoryInferences = async () => {
    try {
        await api.patch('/account/memory/settings', { inferences: memoryInferences.value })
    } catch {
        memoryInferences.value = !memoryInferences.value
    }
}
const addMemory = async () => {
    const body = memoryDraft.value.trim()
    if (!body) return
    memoryBusy.value = true
    try {
        await api.post('/account/memory', { body })
        memoryDraft.value = ''
        await loadMemories()
    } finally {
        memoryBusy.value = false
    }
}
const confirmMemory = async (memory) => {
    await api.post(`/account/memory/${memory.id}/confirm`)
    await loadMemories()
}
const removeMemory = async (memory) => {
    await api.delete(`/account/memory/${memory.id}`)
    memories.value = memories.value.filter((m) => m.id !== memory.id)
}
watch(settingsOpen, (open) => {
    if (open) loadMemories()
})
const reportBusy = ref('')

const aiQuotaLoading = ref(false)
const aiQuotaUsed = ref(0)
const aiQuotaLimit = ref(0)
const aiQuotaResetAt = ref(null)

const aiQuotaResetLabel = computed(() => {
    if (!aiQuotaResetAt.value) return ''
    return formatDateTime(aiQuotaResetAt.value)
})

const refreshAiQuota = async () => {
    aiQuotaLoading.value = true
    try {
        const { data } = await getAiQuota()
        aiQuotaUsed.value = Number(data?.used ?? 0)
        aiQuotaLimit.value = Number(data?.limit ?? 0)
        aiQuotaResetAt.value = data?.reset_at ?? null
    } catch {
        // Non-fatal: keep last known / zeros
    } finally {
        aiQuotaLoading.value = false
    }
}

const formatDateFn = inject('formatDate')
const insightDateRange = inject('insightDateRange')
const insightDateSelectionType = inject('insightDateSelectionType')
const transactionsStore = useTransactionsStore()
const tagsStore = useTagsStore()
const reportSections = ref({
    analytics: true,
    calendar: true,
    budgets: true,
    tags: true,
    flow: true,
    trend: true,
    list: true,
})
const reportSectionTitles = {
    analytics: 'Dashboard',
    calendar: 'Calendar',
    budgets: 'Goals & Limits',
    tags: 'Breakdown',
    flow: 'Flow',
    trend: 'Trend',
    list: 'Transactions',
}
const reportHasSection = computed(() => Object.values(reportSections.value).some(Boolean))
const reportDateSelectionType = computed(() => {
    const raw = insightDateSelectionType?.value ?? insightDateSelectionType ?? 'month'
    return typeof raw === 'string' ? raw : 'month'
})
const periodTypeLabel = (type) => {
    if (type === 'week') return 'Week'
    if (type === 'year') return 'Year'
    return 'Month'
}
const selectedTagTitles = computed(() => {
    const parts = []
    if (transactionsStore.filterUntagged) parts.push('🏷️ Untagged')
    const ids = transactionsStore.selectedTagIds || []
    if (ids.length) {
        const all = tagsStore.list()
        for (const id of ids) {
            const tag = all.find((t) => t.id === id)
            parts.push(tag ? `${tag.emoji ? tag.emoji + ' ' : ''}${tag.title}` : `#${id}`)
        }
    }
    return parts
})
const reportPeriodLabel = computed(() => {
    const range = insightDateRange?.value ?? insightDateRange
    if (!range?.currentStart || !range?.currentEnd) return ''
    const rawType = insightDateSelectionType?.value ?? insightDateSelectionType ?? 'month'
    const type = typeof rawType === 'string' ? rawType : 'month'
    const period = `${periodTypeLabel(type)} · ${formatDateFn(range.currentStart)} – ${formatDateFn(range.currentEnd)}`
    const tags = selectedTagTitles.value
    if (!tags.length) return `${period} · All tags`
    return `${period} · ${tags.join(', ')}`
})
// The PDF is rendered by the backend from the same ReportDocument (SPA print mode via Gotenberg),
// in the current theme, period type, dates and tag filter.
const reportRequest = () => {
    const range = insightDateRange?.value ?? insightDateRange
    return {
        from: toLocalDateStr(range.currentStart),
        to: toLocalDateStr(range.currentEnd),
        period_type: reportDateSelectionType.value,
        sections: { ...reportSections.value },
        tag_ids: [...(transactionsStore.selectedTagIds || [])],
        untagged: Boolean(transactionsStore.filterUntagged),
    }
}

const runReport = async (delivery) => {
    if (!reportHasSection.value || reportBusy.value) return null
    reportBusy.value = delivery
    try {
        return await requestReport(reportRequest(), delivery)
    } catch (error) {
        if (error?.response?.status === 422 && error.response.data?.needs_link) {
            toasts.info('Link Telegram first, then send the report again')
            tab.value = 'connections'
        } else {
            toasts.error(await reportErrorMessage(error))
        }
        return null
    } finally {
        reportBusy.value = ''
    }
}

const downloadReport = async () => {
    const request = reportRequest()
    const blob = await runReport('download')
    if (blob) saveBlob(blob, `fundsflow-report-${request.from}_${request.to}.pdf`)
}

const sendReportToTelegram = async () => {
    const message = await runReport('telegram')
    if (message) toasts.success(message)
}

const formatDate = ref(settings.dateFormat)
const formatMoney = ref(settings.moneyFormat)
const decimals = ref(settings.decimals)
const timezone = ref(settings.timezone)

const themeOptions = [
    'acid',
    'autumn',
    'bumblebee',
    'caramellatte',
    'corporate',
    'cupcake',
    'lofi',
    'light',
    'cyberpunk',
    'cmyk',
    'winter',
    'emerald',
    'garden',
    'lemonade',
    'fantasy',
    'nord',
    'pastel',
    'retro',
    'silk',
    'valentine',
    'wireframe',
    'abyss',
    'aqua',
    'black',
    'business',
    'coffee',
    'dark',
    'dim',
    'dracula',
    'forest',
    'halloween',
    'luxury',
    'night',
    'sunset',
    'synthwave',
]

const themeSelected = ref(settings.theme)
const favoriteThemes = ref(JSON.parse(localStorage.getItem('theme:favorites') || '[]'))

const themeLabel = (theme) => theme.charAt(0).toUpperCase() + theme.slice(1)

const otherThemes = computed(() => themeOptions.filter((theme) => !favoriteThemes.value.includes(theme)))

const toggleFavorite = (theme) => {
    const next = favoriteThemes.value.includes(theme)
        ? favoriteThemes.value.filter((t) => t !== theme)
        : [...favoriteThemes.value, theme]
    favoriteThemes.value = next
    localStorage.setItem('theme:favorites', JSON.stringify(next))
}

const syncFromSettings = () => {
    formatDate.value = settings.dateFormat
    formatMoney.value = settings.moneyFormat
    decimals.value = settings.decimals
    timezone.value = settings.timezone
    themeSelected.value = settings.theme
    credentialsForm.value.email = authStore.user?.email ?? ''
    profileName.value = authStore.user?.name ?? ''
    profileError.value = ''
}

const onModalClose = () => {
    document.documentElement.setAttribute('data-theme', settings.theme)
    mcpPlainToken.value = ''
    syncFromSettings()
}

const resolveTab = (value) => TAB_ALIASES[value] || value || ''

const openDrawer = () => {
    syncFromSettings()
    const requested = settingsTabRequest.value
    settingsTabRequest.value = null
    if (requested) {
        tab.value = resolveTab(requested)
    } else if (compact.value) {
        tab.value = ''
    } else if (!tab.value) {
        tab.value = 'appearance'
    }
    supportKey.value++
    bankKey.value++
    if (activeSection.value === 'connections') {
        refreshMcpTokenStatus()
    }
    if (activeSection.value === 'connections') {
        refreshAiQuota()
    }
}

const onKeydown = (event) => {
    if (event.key === 'Escape' && settingsOpen.value) {
        event.stopPropagation()
        closeSettings()
    }
}

const syncCompact = () => {
    compact.value = window.innerWidth < 768
}

onMounted(() => {
    syncCompact()
    window.addEventListener('resize', syncCompact)
    document.addEventListener('keydown', onKeydown)
    if (settingsOpen.value) openDrawer()
})

onBeforeUnmount(() => {
    clearTimeout(unmountTimer)
    window.removeEventListener('resize', syncCompact)
    document.removeEventListener('keydown', onKeydown)
})

// The panel content stays mounted while the drawer slides out (200ms, styles/motion.css), then
// unmounts (as v-if did before).
const rendered = ref(settingsOpen.value)
let unmountTimer = null

watch(settingsOpen, (open) => {
    clearTimeout(unmountTimer)
    if (open) {
        rendered.value = true
        openDrawer()
    } else {
        onModalClose()
        unmountTimer = setTimeout(() => {
            rendered.value = false
        }, 260)
    }
})

const openManager = (id) => {
    closeSettings()
    showModal(id)
}

const openView = (key) => {
    closeSettings()
    showView(key)
}

const openImportPreview = () => {
    closeSettings()
    window.history.pushState({}, '', '/import')
    window.dispatchEvent(new PopStateEvent('popstate'))
}

// "05.12.2026 · DD.MM.YYYY": today in that format, then what the format is.
const dateFormatChoice = (key) => `${dateFormatExample(key)} · ${dateFormatLabels[key] ?? key}`

// The picker's list lacks UTC (and a saved zone this browser doesn't list): keep the chosen one selectable.
const timezoneChoices = computed(() => {
    const all = timezoneOptions.includes(timezone.value) ? timezoneOptions : [timezone.value, ...timezoneOptions]

    return all.includes('UTC') ? all : ['UTC', ...all]
})

const timezoneNowPreview = computed(() => {
    try {
        return new Intl.DateTimeFormat('en-GB', {
            timeZone: timezone.value,
            hour: '2-digit',
            minute: '2-digit',
            timeZoneName: 'short',
        }).format(new Date())
    } catch {
        return ''
    }
})

const generatingTelegramLink = ref(false)

const identityFor = (provider) => authStore.user?.identities?.find((identity) => identity.provider === provider) ?? null

const inTelegram = isTelegramWebApp()

// Mini App only (Bot API 8.0+): offer a home-screen shortcut until it is added.
const homeScreenOffer = ref(false)
let offHomeScreen = () => {}
if (supportsHomeScreen()) {
    checkHomeScreenStatus((status) => {
        homeScreenOffer.value = status !== 'added' && status !== 'unsupported'
    })
    offHomeScreen = onTelegramEvent('homeScreenAdded', () => {
        homeScreenOffer.value = false
        toasts.success('Shortcut added!')
    })
}
onBeforeUnmount(() => offHomeScreen())
const telegramIdentity = computed(() => identityFor('telegram'))
const googleIdentity = computed(() => identityFor('google'))
const githubIdentity = computed(() => identityFor('github'))

const telegramLinkLabel = computed(() => {
    const meta = telegramIdentity.value?.meta

    if (!meta) return ''
    if (meta.username) return `@${meta.username}`
    if (meta.first_name) return meta.first_name

    return ''
})

const googleLabel = computed(() => googleIdentity.value?.meta?.name || googleIdentity.value?.meta?.nickname || '')
const githubLabel = computed(() => githubIdentity.value?.meta?.name || githubIdentity.value?.meta?.nickname || '')

const mcpUrl = 'https://mcp.fundsflow.fun/mcp'
const mcpHint =
    'Prefer the Authorization: Bearer header when the client supports headers. Grok.com has no header field: paste the connection URL as the only MCP URL and skip OAuth.'
const mcpCopied = ref('')
const mcpPlainToken = ref('')
const mcpTokenActive = ref(false)
const mcpTokenBusy = ref(false)
const mcpCreatedAt = ref('')
const mcpCreatedLabel = computed(() => (mcpCreatedAt.value ? formatDateFn(mcpCreatedAt.value) : ''))

const mcpConnectionUrl = computed(() =>
    mcpPlainToken.value ? `${mcpUrl}?token=${encodeURIComponent(mcpPlainToken.value)}` : mcpUrl,
)

const copyText = async (value, key) => {
    try {
        await navigator.clipboard.writeText(value)
        mcpCopied.value = key
        window.setTimeout(() => {
            if (mcpCopied.value === key) mcpCopied.value = ''
        }, 1500)
    } catch {
        toasts.error('Could not copy')
    }
}

const copyMcpConnectionUrl = () => copyText(mcpConnectionUrl.value, 'url')

const refreshMcpTokenStatus = async () => {
    if (!authStore.isAuthenticated) {
        mcpTokenActive.value = false
        return
    }

    try {
        const response = await getMcpTokenStatus()
        mcpTokenActive.value = !!response.data.active
        mcpCreatedAt.value = response.data.created_at ?? ''
    } catch {
        mcpTokenActive.value = false
    }
}

const generateMcpToken = async () => {
    if (mcpTokenActive.value || mcpPlainToken.value) {
        const ok = await askConfirm({
            title: 'Regenerate MCP token',
            message: 'The old token will stop working immediately. Anything still using it will be disconnected.',
            actionLabel: 'Regenerate',
            danger: true,
        })
        if (!ok) return
    }

    mcpTokenBusy.value = true

    try {
        const response = await createMcpToken()
        mcpPlainToken.value = response.data.token
        mcpTokenActive.value = true
        mcpCreatedAt.value = response.data.created_at ?? new Date().toISOString()
        toasts.success(response.data.message || 'MCP token created!')
    } catch (error) {
        toasts.error(apiErrorMessage(error, 'Could not create MCP token: '))
    } finally {
        mcpTokenBusy.value = false
    }
}

const revokeMcpTokenAction = async () => {
    const ok = await askConfirm({
        title: 'Revoke MCP token',
        message: 'The token will stop working immediately. Anything still using it will be disconnected.',
        actionLabel: 'Revoke',
        danger: true,
    })
    if (!ok) return

    mcpTokenBusy.value = true

    try {
        await revokeMcpToken()
        mcpPlainToken.value = ''
        mcpTokenActive.value = false
        mcpCreatedAt.value = ''
        toasts.success('MCP token revoked!')
    } catch (error) {
        toasts.error(apiErrorMessage(error, 'Could not revoke MCP token: '))
    } finally {
        mcpTokenBusy.value = false
    }
}

watch(tab, (next) => {
    if (next === 'connections') {
        refreshMcpTokenStatus()
    }
    if (next === 'connections') {
        refreshAiQuota()
    }
})

const openTelegramLink = async () => {
    generatingTelegramLink.value = true

    try {
        await openTelegramLinkBot()
    } catch (error) {
        toasts.error(apiErrorMessage(error, 'Could not generate link: '))
    } finally {
        generatingTelegramLink.value = false
    }
}

const credentialsForm = ref({ email: '', password: '' })
const credentialErrors = ref({ email: '', password: '' })
const savingCredentials = ref(false)
const googleAuthUrl = import.meta.env.VITE_API_URL + '/auth/google'
const githubAuthUrl = import.meta.env.VITE_API_URL + '/auth/github'

const saveCredentials = async () => {
    savingCredentials.value = true
    credentialErrors.value = { email: '', password: '' }

    try {
        const response = await updateCredentials(credentialsForm.value)

        authStore.user = response.data.user

        toasts.success('Credentials saved!')
        credentialsForm.value = { email: response.data.user.email, password: '' }
    } catch (error) {
        const fields = apiFieldErrors(error)
        credentialErrors.value = { email: fields.email || '', password: fields.password || '' }

        if (!credentialErrors.value.email && !credentialErrors.value.password) {
            toasts.error(apiErrorMessage(error, 'Could not save: '))
        }
    } finally {
        savingCredentials.value = false
    }
}

const profileName = ref(authStore.user?.name ?? '')
const profileError = ref('')
const savingProfile = ref(false)
const profileDirty = computed(
    () => profileName.value.trim() !== '' && profileName.value.trim() !== (authStore.user?.name ?? ''),
)

const saveProfile = async () => {
    savingProfile.value = true
    profileError.value = ''

    try {
        const response = await updateProfile({ name: profileName.value.trim() })

        authStore.user = response.data.user
        profileName.value = response.data.user.name
        toasts.success('Name saved!')
    } catch (error) {
        profileError.value = apiFieldErrors(error).name || ''

        if (!profileError.value) {
            toasts.error(apiErrorMessage(error, 'Could not save: '))
        }
    } finally {
        savingProfile.value = false
    }
}

// Another way to sign in must remain: a password the user chose, or another linked login.
const canUnlink = computed(() => !!authStore.user?.has_password || (authStore.user?.identities?.length ?? 0) > 1)
const unlinkBlockedTip = 'Set a password above or link another login first, so you can still sign in'
const unlinking = ref('')

const oauthProviders = computed(() => [
    { id: 'google', title: 'Google', identity: googleIdentity.value, label: googleLabel.value, url: googleAuthUrl },
    { id: 'github', title: 'GitHub', identity: githubIdentity.value, label: githubLabel.value, url: githubAuthUrl },
])

const unlinkIdentity = async (provider, title) => {
    const ok = await askConfirm({
        title: `Unlink ${title}`,
        message:
            provider === 'telegram'
                ? 'The bot will stop recording transactions to this account, and you will not be able to log in with Telegram.'
                : `You will not be able to log in with ${title} anymore. You can link it again later.`,
        actionLabel: 'Unlink',
        danger: true,
    })
    if (!ok) return

    unlinking.value = provider

    try {
        const response = await unlinkIdentityRequest(provider)
        authStore.user = response.data.user
        toasts.success(`${title} unlinked!`)
    } catch (error) {
        toasts.error(apiErrorMessage(error, `Could not unlink ${title}: `))
    } finally {
        unlinking.value = ''
    }
}

const deletingAccount = ref(false)

const deleteAccount = async () => {
    const email = authStore.user?.email ?? ''
    const ok = await askConfirm({
        title: 'Delete account',
        message: 'This permanently deletes your account and all its data. It cannot be undone.',
        actionLabel: 'Delete account',
        danger: true,
        confirmText: email,
        confirmHint: 'Type your email to confirm',
    })
    if (!ok) return

    deletingAccount.value = true

    try {
        await deleteAccountRequest(email)
        closeSettings()
        authStore.clearSession()
        toasts.success('Account deleted!')
    } catch (error) {
        toasts.error(apiErrorMessage(error, 'Could not delete account: '))
    } finally {
        deletingAccount.value = false
    }
}

const exportData = async () => {
    exporting.value = true

    try {
        await downloadAccountExport()
        toasts.success('Export downloaded!')
    } catch (error) {
        toasts.error(apiErrorMessage(error, 'Could not export: '))
    } finally {
        exporting.value = false
    }
}

// Appearance applies the moment you change it; the server sync waits for the changes to settle,
// so a run of clicks is one request and one toast.
let syncTimer = null

const syncPreferences = async () => {
    syncTimer = null

    if (authStore.isAuthenticated) {
        try {
            const response = await updatePreferences({
                moneyFormat: settings.moneyFormat,
                dateFormat: settings.dateFormat,
                decimals: settings.decimals,
                timezone: settings.timezone,
                theme: settings.theme,
            })

            if (response.data?.user) {
                authStore.user = response.data.user
            }
        } catch {
            toasts.info('Saved locally, but could not sync formatting preferences')
            return
        }
    }

    toasts.success('Settings saved!')
}

const applyPreference = (apply, value, current) => {
    if (value === current) return

    apply(value)
    clearTimeout(syncTimer)
    syncTimer = setTimeout(syncPreferences, 800)
}

watch(formatDate, (value) => applyPreference(updateDateFormat, value, settings.dateFormat))
watch(formatMoney, (value) => applyPreference(updateMoneyFormat, value, settings.moneyFormat))
watch(decimals, (value) => applyPreference(updateDecimals, value, settings.decimals))
watch(timezone, (value) => applyPreference(updateTimezone, value, settings.timezone))
watch(themeSelected, (value) => applyPreference(updateTheme, value, settings.theme))

onBeforeUnmount(() => {
    if (syncTimer) {
        clearTimeout(syncTimer)
        syncPreferences()
    }
})
</script>

<style scoped>
/* Like .agent-drawer-root: off the layout while closed; the fixed .drawer-side still animates out. */
.settings-drawer-root {
    position: fixed;
    inset: auto 0 0 auto;
    z-index: 70;
    width: 0;
    height: 0;
    overflow: hidden;
    pointer-events: none;
}
.settings-drawer-root.settings-drawer-expanded {
    inset: 0;
    width: 100%;
    height: 100dvh;
    pointer-events: auto;
}

.theme-chips {
    border-radius: 0.35rem;
    overflow: hidden;
    padding: 0.2rem;
    background: var(--color-base-200);
}

.chip {
    width: 0.7rem;
    height: 0.7rem;
    border-radius: 999px;
    display: inline-block;
}
</style>
