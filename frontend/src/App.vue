<template>
    <Toasts />
    <ConfirmDialog />
    <AuthModal />
    <TagFormModal />
    <TypeAnalyticsModal />
    <TransactionFormModal />
    <AttachmentPreviewModal />

    <BudgetAddModal />
    <BudgetEditModal />
    <RecurringFormModal />
    <SettingsDrawer />
    <OnboardingModal />
    <WhatsNewModal />
    <SupportModal v-if="authStore.isAuthenticated" />
    <AgentDrawer v-if="authStore.isAuthenticated" />

    <AppSidebar v-if="authStore.isAuthenticated" :sections="sidebarSections" :footer-items="sidebarFooter"
        :active-key="currentKey" v-model:collapsed="sidebarCollapsed" :user="authStore.user"
        :logging-out="authStore.isLoading" @select="selectSidebarItem" @add="transactionsStore.openForm()"
        @assistant="agentStore.toggle()" @home="goView('analytics')" @feedback="showModal('support_modal')"
        @logout="authStore.logout" />

    <div class="app-shell" :class="authStore.isAuthenticated ? (sidebarCollapsed ? 'lg:pl-[68px]' : 'lg:pl-[232px]') : ''">
    <div class="container mx-auto p-4 flex flex-col min-h-dvh"
        :class="{ 'max-lg:pb-[calc(6rem+env(safe-area-inset-bottom))] lg:pt-0 lg:px-6 lg:max-w-none': authStore.isAuthenticated }">
        <!-- Phones / tablets (and signed out): a compact header; on desktop the sidebar carries all of it. -->
        <header class="flex gap-2 justify-end mb-4 flex-wrap items-center" :class="{ 'lg:hidden': authStore.isAuthenticated }">
            <a href="/" class="mr-auto flex items-center gap-2 rounded-field hover:bg-base-200 px-1.5 py-1 -ml-1.5" @click.prevent="goHome">
                <img src="/logo.png" alt="" width="28" height="28" class="size-7 rounded-lg" />
                <span class="font-semibold">FundsFlow</span>
            </a>

            <a v-if="!authStore.isAuthenticated" href="/docs/" target="_blank" rel="noopener"
                class="btn btn-ghost btn-square tooltip tooltip-bottom" data-tip="Docs" aria-label="Docs (opens in a new tab)">
                <CircleHelp :size="24" />
            </a>

            <template v-if="authStore.isAuthenticated">
                <!-- Recurring, Tags & Accounts, Types, Import and Logout live in the More sheet, so the header stays on one row. -->
                <button type="button" @click="agentStore.toggle()"
                    class="btn btn-ghost btn-square tooltip tooltip-bottom" data-tip="Assistant (/)" aria-label="Assistant"
                    aria-keyshortcuts="/ Control+K Meta+K" :aria-expanded="agentStore.isOpen" data-agent-toggle>
                    <Sparkles :size="24" />
                </button>

                <button type="button" @click="openSettings()"
                    class="btn btn-ghost btn-square tooltip tooltip-bottom" data-tip="Settings" aria-label="Settings">
                    <Settings :size="24" />
                </button>
            </template>

            <button v-else-if="!isBootstrapping" @click="showModal('auth_modal')" class="btn btn-secondary">
                <LogIn :size="24" />
                Login
            </button>
        </header>

        <main>
            <!-- Desktop top bar (sticky): period, tag filter and Ask AI. On phones the same controls wrap under the header. -->
            <div class="app-topbar flex gap-2 mb-3 items-center flex-wrap"
                :class="{ 'lg:sticky lg:top-0 lg:z-30 lg:-mx-6 lg:px-6 lg:min-h-16 lg:py-2.5 lg:mb-4 lg:border-b lg:border-base-300 lg:bg-base-100/90 lg:backdrop-blur': authStore.isAuthenticated, 'max-lg:hidden': importRoute !== null || isStandaloneView }">
              <template v-if="importRoute === null && !isStandaloneView">
                <!-- Desktop: Week | Month | Year as text. -->
                <!-- Three equal columns and one font weight: switching changes colors only, never the width. -->
                <div class="period-switch hidden lg:inline-grid grid-cols-3 gap-[3px] h-9 box-border p-[3px] rounded-field border border-base-300 bg-base-100" role="radiogroup" aria-label="Date range type">
                    <button v-for="option in periodTypes" :key="option.value" type="button" role="radio"
                        class="btn btn-sm h-[28px] min-h-0 px-3.5 border-0 font-medium shadow-none"
                        :class="dateSelectionType === option.value ? 'btn-primary' : 'btn-ghost text-base-content/70'"
                        :aria-checked="dateSelectionType === option.value" @click="setDateSelectionType(option.value)">
                        {{ option.label }}
                    </button>
                </div>
                <!-- Phones: compact icon segments. -->
                <div class="join lg:hidden" role="radiogroup" aria-label="Date range type">
                    <button v-for="option in periodTypes" :key="option.value" type="button" role="radio"
                        class="join-item btn btn-square border-base-300 tooltip tooltip-bottom"
                        :class="dateSelectionType === option.value ? 'btn-primary' : 'bg-base-100 hover:bg-base-200'"
                        :data-tip="option.label" :aria-label="option.label"
                        :aria-checked="dateSelectionType === option.value" @click="setDateSelectionType(option.value)">
                        <component :is="option.icon" :size="18" />
                    </button>
                </div>

                <div class="flex items-center gap-1 min-w-0 max-sm:flex-1">
                    <button type="button" class="btn btn-ghost btn-square lg:btn-sm" @click="shiftPeriod(-1)"
                        aria-label="Previous period">
                        <ChevronLeft :size="20" />
                    </button>

                    <div class="min-w-0 flex-1 sm:flex-none" aria-label="Selected period">
                        <VueDatePicker v-model="selectedRange" hide-offset-dates :enable-time-picker="false" auto-apply
                            :transitions="false" :week-picker="dateSelectionType === 'week'"
                            :month-picker="dateSelectionType === 'month'" :year-picker="dateSelectionType === 'year'"
                            :week-numbers="{ type: 'local' }" :min-date="new Date('2000-01-05')" :clearable="false"
                            prevent-min-max-navigation :year-range="[2020, 2040]" :hide-input-icon="true" ref="datePicker">
                            <template #dp-input="{ isMenuOpen }">
                                <button type="button"
                                    class="btn btn-ghost w-full sm:w-52 px-2 text-base sm:text-lg lg:text-base lg:btn-sm lg:h-9 font-semibold gap-1 flex-nowrap"
                                    :aria-expanded="isMenuOpen" aria-haspopup="dialog">
                                    <span class="truncate sm:hidden">{{ periodLabelShort }}</span>
                                    <span class="truncate hidden sm:inline">{{ periodLabel }}</span>
                                    <ChevronDown :size="16" class="shrink-0 opacity-50 transition-transform"
                                        :class="{ 'rotate-180': isMenuOpen }" />
                                </button>
                            </template>
                        </VueDatePicker>
                    </div>

                    <button type="button" class="btn btn-ghost btn-square lg:btn-sm" @click="shiftPeriod(1)"
                        aria-label="Next period">
                        <ChevronRight :size="20" />
                    </button>
                </div>

                <PopoverMenu v-model="tagFilterOpen" label="Filter tags" root-class="max-md:basis-full max-md:w-full md:basis-auto">
                    <template #trigger="{ toggle, open }">
                        <button type="button"
                            class="btn border-base-300 text-base-content/50 text-sm max-md:w-full lg:btn-sm lg:h-9 lg:bg-base-100 lg:text-base-content/80 lg:font-medium"
                            :aria-expanded="open" aria-haspopup="dialog" @click="toggle">
                            <Tag :size="16" />
                            Filter tags
                            <span v-if="tagFilterBadgeCount" class="badge badge-outline badge-sm">{{ tagFilterBadgeCount }}</span>
                        </button>
                    </template>
                    <button type="button" class="badge badge-info gap-0 px-1 text-lg cursor-pointer mb-2 w-fit hover:opacity-80"
                        :class="{ 'badge-soft': !transactionsStore.filterUntagged }"
                        :aria-pressed="transactionsStore.filterUntagged"
                        @click="transactionsStore.filterUntagged = !transactionsStore.filterUntagged">
                        <span>🏷️</span>
                        <span>Untagged</span>
                    </button>
                    <TagPicker v-model="transactionsStore.selectedTagIds" />
                    <button v-if="transactionsStore.tagFilterActive" type="button" class="btn btn-ghost btn-xs"
                        @click="transactionsStore.clearTagFilter()">
                        Clear
                    </button>
                </PopoverMenu>

                <div v-if="tagFilterChips.length" class="flex flex-wrap items-center gap-1.5 max-md:basis-full">
                    <span v-for="chip in tagFilterChips" :key="chip.key" class="gap-1 pl-2 pr-0.5"
                        :class="chip.account ? 'badge h-auto rounded-md border border-base-content/20 bg-base-100 font-medium text-base-content shadow-xs' : 'badge badge-info'"
                        :data-tag-role="chip.account ? 'account' : 'category'">
                        {{ chip.emoji }} {{ chip.title }}
                        <button type="button" class="btn btn-ghost btn-xs btn-circle" :aria-label="`Remove ${chip.title} filter`"
                            @click="chip.remove()">
                            <X :size="12" />
                        </button>
                    </span>
                    <button v-if="tagFilterChips.length > 1" type="button" class="btn btn-ghost btn-xs"
                        @click="transactionsStore.clearTagFilter()">
                        Clear
                    </button>
                </div>
              </template>
                <div v-else-if="importRoute !== null" class="hidden lg:flex items-center gap-2 font-semibold">
                    <Upload :size="18" class="text-base-content/60" />
                    Import
                </div>

                <button v-if="authStore.isAuthenticated" type="button"
                    class="hidden lg:inline-flex btn btn-sm h-9 ml-auto gap-1.5 border-primary/40 bg-primary/10 hover:bg-primary/20 font-semibold"
                    :aria-expanded="agentStore.isOpen" aria-label="Ask AI" data-agent-toggle @click="agentStore.toggle()">
                    <Sparkles :size="16" />
                    Ask AI
                </button>
            </div>

            <ImportView v-if="importRoute !== null" :uuid="importRoute" />
            <template v-else>
            <GroupSegments v-if="!isStandaloneView || currentKey === 'recurring'" :groups="viewGroups" :active-group="activeGroup" :model-value="currentKey"
                @update:model-value="goView" />

            <!-- First data load: a loader instead of the tab (its empty state would flash). Invisible for the
                 first LOADER_DELAY_MS so fast loads show nothing. -->
            <BootLoader v-if="isBootstrapping" :class="{ invisible: !loaderVisible }" />
            <component v-else :is="selectedTab" :dateRange="getDateRange" :dateSelectionType
                @jump-to-month="handleJumpToMonth" @jump-to-list="handleJumpToList" />
            </template>
        </main>

        <AppFooter />

        <GroupDock v-if="authStore.isAuthenticated" :groups="viewGroups" :active-group="activeGroup"
            v-model:more-open="moreOpen" @select-group="selectGroup" @add="transactionsStore.openForm()"
            @import="goImport(); moreOpen = false" @recurring="goView('recurring')"
            @settings="openSettings(); moreOpen = false" @assistant="agentStore.toggle(); moreOpen = false"
            @tags="goView('tags-accounts')" @types="goView('types')" @feedback="showModal('support_modal'); moreOpen = false"
            @logout="authStore.logout" />
    </div>
    </div>
</template>

<script setup>
import VueDatePicker from '@vuepic/vue-datepicker'
import '@vuepic/vue-datepicker/dist/main.css'
import {
    ArrowLeftRight,
    Calendar,
    CalendarDays,
    CalendarFold,
    CalendarRange,
    ChartPie,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    CircleHelp,
    LayoutDashboard,
    List,
    LogIn,
    Repeat,
    Settings,
    Shapes,
    Sparkles,
    Tag,
    Tags,
    Target,
    TrendingUp,
    Upload,
    X,
} from '@lucide/vue'
import { computed, defineAsyncComponent, markRaw, nextTick, onMounted, provide, ref, watch } from 'vue'
import AgentDrawer from './components/AgentDrawer.vue'
import AppFooter from './components/AppFooter.vue'
import AppSidebar from './components/AppSidebar.vue'
import BootLoader from './components/BootLoader.vue'
import ConfirmDialog from './components/ConfirmDialog.vue'
import GroupDock from './components/GroupDock.vue'
import GroupSegments from './components/GroupSegments.vue'
import ImportView from './components/ImportView.vue'
import PopoverMenu from './components/PopoverMenu.vue'
import SettingsDrawer from './components/SettingsDrawer.vue'
import TagPicker from './components/TagPicker.vue'
import Toasts from './components/Toasts.vue'
import WhatsNewModal from './components/WhatsNewModal.vue'
import AttachmentPreviewModal from './modals/AttachmentPreviewModal.vue'
import AuthModal from './modals/AuthModal.vue'
import BudgetAddModal from './modals/BudgetAddModal.vue'
import BudgetEditModal from './modals/BudgetEditModal.vue'
import OnboardingModal from './modals/OnboardingModal.vue'
import RecurringFormModal from './modals/RecurringFormModal.vue'
import SupportModal from './modals/SupportModal.vue'
import TagFormModal from './modals/TagFormModal.vue'
import TransactionFormModal from './modals/TransactionFormModal.vue'
import TypeAnalyticsModal from './modals/TypeAnalyticsModal.vue'
import { useAgentStore } from './services/agent.js'
import { useAuthStore } from './services/auth.js'
import { bootstrapStores, isBootstrapping } from './services/bootstrap.js'
import { useBudgetsStore } from './services/budgets.js'
import { resetCachedNotice } from './services/cache.js'
import { askConfirm } from './services/confirmDialog.js'
import { parseLocalDate, toLocalDateStr } from './services/formatters.js'
import { closeSettings, openSettingsTab, showModal, viewRequest } from './services/modal.js'
import { reportOnboarding, shouldShowOnboarding, syncOnboardingFromUser } from './services/onboarding.js'
import { useRecurringTransactionsStore } from './services/recurringTransactions.js'
import { lazyImport } from './services/staleChunk.js'
import { useTagsStore } from './services/tags.js'
import { installTelegramChrome } from './services/telegramChrome.js'
import {
    getInitData,
    haptic,
    isTelegramWebApp,
    peekStashedInitData,
    stashInitData,
    takeStashedInitData,
    ready as telegramReady,
} from './services/telegramWebApp.js'
import { useTransactionsStore } from './services/transactions.js'
import { patchUiState, readUiState } from './services/uiState.js'
import { typesUnsaved } from './services/unsaved.js'
import { hasUnseenWhatsNew, markWhatsNewSeen } from './services/whatsNew.js'
import Analytics from './tabs/Analytics.vue'
import TabLoadError from './tabs/TabLoadError.vue'
import TabLoading from './tabs/TabLoading.vue'

// Analytics is the default tab (no charts) and ships in the main bundle; every other tab is
// its own chunk, so Chart.js only loads with Tags / Flow / Trend (or a chart in the assistant).
const lazyTab = (loader) =>
    markRaw(
        defineAsyncComponent({
            loader: lazyImport(loader),
            loadingComponent: TabLoading,
            errorComponent: TabLoadError,
            delay: 120,
            timeout: 30000,
        }),
    )

const BalanceTrend = lazyTab(() => import('./tabs/BalanceTrend.vue'))
const Budgets = lazyTab(() => import('./tabs/Budgets.vue'))
const CalendarTab = lazyTab(() => import('./tabs/Calendar.vue'))
const MoneyFlow = lazyTab(() => import('./tabs/MoneyFlow.vue'))
const TableTab = lazyTab(() => import('./tabs/TableTab.vue'))
const TagDistribution = lazyTab(() => import('./tabs/TagDistribution.vue'))
const TypesTab = lazyTab(() => import('./tabs/Types.vue'))
const TagsTab = lazyTab(() => import('./tabs/Tags.vue'))
const RecurringTab = lazyTab(() => import('./tabs/Recurring.vue'))

const authStore = useAuthStore()
const agentStore = useAgentStore()
const tagsStore = useTagsStore()
const transactionsStore = useTransactionsStore()
const recurringTransactionsStore = useRecurringTransactionsStore()
const budgetsStore = useBudgetsStore()

const dateSelectionType = ref('month')
const datePicker = ref(null)
const selectedRange = ref(rangeFor('month'))
const selectedTab = ref(markRaw(Analytics))

const parseImportRoute = () => {
    const path = window.location.pathname.replace(/\/+$/, '') || '/'
    if (path === '/import') return ''
    const match = path.match(/^\/import\/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/i)
    return match ? match[1] : null
}
const importRoute = ref(parseImportRoute())
window.addEventListener('popstate', () => {
    importRoute.value = parseImportRoute()
})

// View keys stay stable (saved state, assistant context, report sections); only the labels changed:
// analytics = Dashboard, list = Transactions, tags = Breakdown, budgets = Goals & Limits.
const viewItems = {
    analytics: { key: 'analytics', label: 'Dashboard', icon: markRaw(LayoutDashboard), tab: Analytics },
    list: { key: 'list', label: 'Transactions', icon: markRaw(List), tab: TableTab },
    calendar: { key: 'calendar', label: 'Calendar', icon: markRaw(CalendarDays), tab: CalendarTab },
    flow: { key: 'flow', label: 'Flow', icon: markRaw(ArrowLeftRight), tab: MoneyFlow },
    trend: { key: 'trend', label: 'Trend', icon: markRaw(TrendingUp), tab: BalanceTrend },
    tags: { key: 'tags', label: 'Breakdown', icon: markRaw(ChartPie), tab: TagDistribution },
    budgets: { key: 'budgets', label: 'Goals & Limits', icon: markRaw(Target), tab: Budgets },
    // Pages of the Plan and Library sections: in the sidebar and in More, but in no dock group.
    recurring: { key: 'recurring', label: 'Recurring', icon: markRaw(Repeat), tab: RecurringTab },
    'tags-accounts': { key: 'tags-accounts', label: 'Tags & Accounts', icon: markRaw(Tags), tab: TagsTab },
    types: { key: 'types', label: 'Types', icon: markRaw(Shapes), tab: TypesTab },
}
// Phone dock groups (each group's views become segments under the period bar).
const viewGroups = [
    {
        id: 'overview',
        label: 'Overview',
        icon: markRaw(LayoutDashboard),
        items: [viewItems.analytics, viewItems.list, viewItems.calendar],
    },
    {
        id: 'insights',
        label: 'Insights',
        icon: markRaw(TrendingUp),
        items: [viewItems.flow, viewItems.trend, viewItems.tags],
    },
    // Goals & Limits and Recurring, like the desktop "Plan" section.
    { id: 'plan', label: 'Goals', icon: markRaw(Target), items: [viewItems.budgets, viewItems.recurring] },
]

// Desktop sidebar: views switch the tab, the rest open their manager (modal / drawer / route).
const sidebarSections = [
    { id: 'main', items: [viewItems.analytics, viewItems.list, viewItems.calendar] },
    { id: 'insights', label: 'Insights', items: [viewItems.flow, viewItems.trend, viewItems.tags] },
    {
        id: 'plan',
        label: 'Plan',
        items: [viewItems.budgets, viewItems.recurring],
    },
    {
        id: 'library',
        label: 'Library',
        items: [viewItems['tags-accounts'], viewItems.types],
    },
]
const sidebarFooter = [
    { key: 'import', label: 'Import', icon: markRaw(Upload), action: 'import' },
    { key: 'settings', label: 'Settings', icon: markRaw(Settings), action: 'settings' },
]

const SIDEBAR_KEY = 'ff:sidebar-collapsed'
const readSidebarCollapsed = () => {
    try {
        return localStorage.getItem(SIDEBAR_KEY) === '1'
    } catch {
        return false
    }
}
const sidebarCollapsed = ref(readSidebarCollapsed())
watch(sidebarCollapsed, (value) => {
    try {
        localStorage.setItem(SIDEBAR_KEY, value ? '1' : '0')
    } catch {
        // Private mode: the choice just lasts for this visit.
    }
})

function selectSidebarItem(item) {
    if (item.modal) return showModal(item.modal)
    if (item.action === 'import') return goImport()
    if (item.action === 'settings') return openSettings()
    goView(item.key)
}

const LAST_TABS_KEY = 'ff:last-tabs'
const defaultLastTabs = { overview: 'analytics', insights: 'flow', plan: 'budgets' }
const readLastTabs = () => {
    try {
        return { ...defaultLastTabs, ...JSON.parse(sessionStorage.getItem(LAST_TABS_KEY) || '{}') }
    } catch {
        return { ...defaultLastTabs }
    }
}
const lastByGroup = ref(readLastTabs())
watch(lastByGroup, (value) => sessionStorage.setItem(LAST_TABS_KEY, JSON.stringify(value)), { deep: true })

const moreOpen = ref(false)

const currentKey = computed(() => {
    if (importRoute.value !== null) return 'import'
    const found = Object.values(viewItems).find((item) => item.tab === selectedTab.value)
    return found?.key || 'analytics'
})
// Pages that belong to no dock group (they have no period bar or view segments).
const STANDALONE_VIEWS = ['recurring', 'tags-accounts', 'types']
const isStandaloneView = computed(() => importRoute.value === null && STANDALONE_VIEWS.includes(currentKey.value))
const activeGroup = computed(() => {
    if (importRoute.value !== null) return ''
    // Recurring keeps its standalone page (no period bar) but belongs to the Goals group on the dock.
    if (currentKey.value === 'recurring') return 'plan'
    if (isStandaloneView.value) return ''
    const group = viewGroups.find((g) => g.items.some((item) => item.key === currentKey.value))
    return group?.id || 'overview'
})

const leaveImport = () => {
    if (importRoute.value === null) return
    importRoute.value = null
    if (window.location.pathname !== '/') {
        window.history.pushState({}, '', '/')
    }
}

// Leaving the Types page with unsaved edits asks first; every other way out goes straight through.
const confirmLeaveTypes = () =>
    askConfirm({
        title: 'Discard changes?',
        message: "Your edits to the type haven't been saved.",
        actionLabel: 'Discard',
        danger: true,
    })
const guardLeave = (go) => {
    if (!typesUnsaved.value) return go()
    confirmLeaveTypes().then((ok) => {
        if (ok) {
            typesUnsaved.value = false
            go()
        }
    })
}

const goView = (key) => {
    if (!viewItems[key]) return
    if (key === currentKey.value) return switchView(key)
    guardLeave(() => switchView(key))
}

const switchView = (key) => {
    const item = viewItems[key]
    if (!item) return
    selectedTab.value = item.tab
    const group = viewGroups.find((g) => g.items.some((entry) => entry.key === key))
    if (group) lastByGroup.value[group.id] = key
    moreOpen.value = false
    leaveImport()
}

const selectGroup = (id) => {
    moreOpen.value = false
    const group = viewGroups.find((g) => g.id === id)
    const last = lastByGroup.value[id]
    // Saved tabs from the old grouping may point outside the group now.
    const key = group?.items.some((item) => item.key === last) ? last : group?.items[0]?.key
    if (key) goView(key)
}

const goHome = () => {
    moreOpen.value = false
    guardLeave(leaveImport)
}

const openSettings = () => openSettingsTab()

const goImport = () => {
    moreOpen.value = false
    closeSettings()
    guardLeave(() => {
        window.history.pushState({}, '', '/import')
        importRoute.value = ''
    })
}

// Other parts of the app (Settings, old modal calls) ask for a page through the modal service.
watch(viewRequest, (request) => {
    if (request) goView(request.key)
})

watch(currentKey, (key) => {
    const group = viewGroups.find((g) => g.items.some((item) => item.key === key))
    if (group) lastByGroup.value[group.id] = key
})

watch(selectedTab, () => haptic.select())

const periodTypes = [
    { value: 'week', label: 'Week', icon: markRaw(CalendarRange) },
    { value: 'month', label: 'Month', icon: markRaw(Calendar) },
    { value: 'year', label: 'Year', icon: markRaw(CalendarFold) },
]

// Switching Week / Month / Year keeps the period on screen: Month → Year stays in the viewed year,
// Year → Month opens today's month in the current year (January otherwise). The range is set here,
// not in a watcher on the type, so callers that pick a range themselves (handleJumpToMonth) keep it.
function setDateSelectionType(type) {
    if (dateSelectionType.value === type) return

    haptic.select()
    const { currentStart, currentEnd } = getDateRange.value
    const inRange = (date) => date >= currentStart && date <= currentEnd
    // The Calendar's selected day wins over today, so Month -> Week stays on the day being looked at.
    const focus = calendarDay.value ? parseLocalDate(calendarDay.value) : null
    const today = new Date()
    selectRange(type, focus && inRange(focus) ? focus : inRange(today) ? today : currentStart)
}

function selectRange(type, date) {
    dateSelectionType.value = type
    selectedRange.value = rangeFor(type, date)
    nextTick(() => datePicker.value?.parseModel())
}

// Set by the Calendar tab while it is open.
const calendarDay = ref(null)
provide('calendarDay', calendarDay)

const uiReady = ref(false)

const restoreUiState = () => {
    const saved = readUiState()

    if (['week', 'month', 'year'].includes(saved.periodType) && saved.periodDate) {
        try {
            selectRange(saved.periodType, parseLocalDate(saved.periodDate))
        } catch {
            // Ignore a bad stored date and keep the default period.
        }
    }

    const validIds = new Set(tagsStore.tags.map((tag) => tag.id))
    transactionsStore.selectedTagIds = (saved.tagIds || []).filter((id) => validIds.has(id))
    transactionsStore.filterUntagged = !!saved.untagged
    uiReady.value = true
}

const resetUiState = () => {
    uiReady.value = false
    selectRange('month', new Date())
    transactionsStore.clearTagFilter()
}

const tagFilterChips = computed(() => {
    const chips = tagsStore.tags
        .filter((tag) => transactionsStore.selectedTagIds.includes(tag.id))
        .map((tag) => ({
            key: tag.id,
            emoji: tag.emoji,
            title: tag.title,
            account: tag.role === 'account',
            remove: () => {
                transactionsStore.selectedTagIds = transactionsStore.selectedTagIds.filter((id) => id !== tag.id)
            },
        }))

    if (transactionsStore.filterUntagged) {
        chips.unshift({
            key: 'untagged',
            emoji: '🏷️',
            title: 'Untagged',
            remove: () => {
                transactionsStore.filterUntagged = false
            },
        })
    }

    return chips
})

const tagFilterOpen = ref(false)

const tagFilterBadgeCount = computed(
    () => transactionsStore.selectedTagIds.length + (transactionsStore.filterUntagged ? 1 : 0),
)

watch(
    () => transactionsStore.tagFilterDraft,
    () => {
        transactionsStore.setTagFilterFromDraft()
    },
    { immediate: true },
)

const LOADER_DELAY_MS = 180
const loaderVisible = ref(false)
let loaderTimer = null

// The delay counts from mount (or from a later login), not from setup, so it measures what the user waits.
function armLoader(busy) {
    clearTimeout(loaderTimer)
    loaderVisible.value = false
    if (busy) loaderTimer = setTimeout(() => (loaderVisible.value = true), LOADER_DELAY_MS)
}

watch(isBootstrapping, armLoader)

onMounted(async () => {
    const onKeydown = (event) => {
        if (event.key === 'Escape') moreOpen.value = false
    }
    window.addEventListener('keydown', onKeydown)
    armLoader(isBootstrapping.value)
    await restoreSession()

    // No session after all (bad token, Telegram sign-in needed): show the app as signed out.
    if (!authStore.isAuthenticated) isBootstrapping.value = false
})

async function restoreSession() {
    if (isTelegramWebApp()) {
        telegramReady()
        installTelegramChrome()

        const initData = getInitData()

        if (initData) {
            isBootstrapping.value = true
            const result = await authStore.loginWithTelegramWebApp(initData)

            if (result === true) {
                return
            }

            if (result === 'needs_auth') {
                stashInitData(initData)
            }
        }
    }

    const ok = await authStore.checkAuth()

    if (ok && isTelegramWebApp()) {
        const initData = peekStashedInitData() || getInitData()

        if (initData) {
            await authStore.linkTelegramWebApp(initData)
            takeStashedInitData()
        }

        return
    }

    if (peekStashedInitData()) {
        showModal('auth_modal')
    }
}

watch(
    () => authStore.isAuthenticated,
    async (auth) => {
        if (auth) {
            resetCachedNotice()
            await bootstrapStores()

            syncOnboardingFromUser(authStore.user)
            if (shouldShowOnboarding(transactionsStore.transactions.length, authStore.user)) {
                // A brand-new account starts on the current version: no "What's new" for it.
                markWhatsNewSeen()
                showModal('onboarding_modal')
                reportOnboarding('welcome')
            } else if (hasUnseenWhatsNew.value) {
                showModal('whats_new_modal')
            }

            restoreUiState()
        } else {
            isBootstrapping.value = false
            resetUiState()
            tagsStore.tags = []
            transactionsStore.transactions = []
            budgetsStore.budgets = []
            recurringTransactionsStore.rules = []
            agentStore.clearLocal()
        }
    },
)

function shiftPeriod(delta) {
    haptic.select()

    if (dateSelectionType.value === 'week') {
        const start = new Date(selectedRange.value[0])
        const end = new Date(selectedRange.value[1])
        start.setDate(start.getDate() + delta * 7)
        end.setDate(end.getDate() + delta * 7)
        selectedRange.value = [start, end]
    } else if (dateSelectionType.value === 'month') {
        const date = new Date(selectedRange.value.year, selectedRange.value.month + delta, 1)
        selectedRange.value = { month: date.getMonth(), year: date.getFullYear() }
    } else {
        selectedRange.value = selectedRange.value + delta
    }

    datePicker.value?.parseModel()
}
// Year view month card → that month of the viewed year.
function handleJumpToMonth(date) {
    haptic.select()
    selectRange('month', date)
}

// "Open in List" from a tab (Analytics) or a Flow bar ({ groupBy, date }): a week / month bar moves the
// date picker to that week / month; a day bar keeps the period and narrows the List to that day.
const listDay = ref(null)
provide('listDay', listDay)

function handleJumpToList(bar) {
    if (bar?.groupBy === 'week' || bar?.groupBy === 'month') {
        selectRange(bar.groupBy, parseLocalDate(bar.date))
    }
    selectedTab.value = markRaw(TableTab)
    listDay.value = bar?.groupBy === 'day' ? bar.date : null
}

// The day filter only lives while the List shows the period it was picked in.
watch([selectedRange, dateSelectionType], () => {
    listDay.value = null
})
watch(selectedTab, (tab) => {
    if (tab !== TableTab) listDay.value = null
})

function rangeFor(type, date = new Date()) {
    const anchor = new Date(date)

    if (type === 'week') {
        const day = anchor.getDay()
        const daysFromMonday = day === 0 ? 6 : day - 1
        const start = new Date(anchor)
        start.setDate(anchor.getDate() - daysFromMonday)
        start.setHours(0, 0, 0, 0)

        const end = new Date(start)
        end.setDate(start.getDate() + 6)
        end.setHours(23, 59, 59, 999)

        return [start, end]
    }

    if (type === 'month') {
        return { month: anchor.getMonth(), year: anchor.getFullYear() }
    }

    return anchor.getFullYear()
}

const getDateRange = computed(() => {
    let currentStart
    let currentEnd
    let previousStart
    let previousEnd

    switch (dateSelectionType.value) {
        case 'week': {
            currentStart = new Date(selectedRange.value[0])
            currentEnd = new Date(selectedRange.value[1])

            previousStart = new Date(currentStart)
            previousStart.setDate(currentStart.getDate() - 7)
            previousEnd = new Date(currentStart)
            previousEnd.setDate(currentStart.getDate() - 1)
            previousEnd.setHours(23, 59, 59, 999)
            break
        }

        case 'month': {
            const monthDate = new Date(selectedRange.value.year, selectedRange.value.month)

            currentStart = new Date(monthDate.getFullYear(), monthDate.getMonth(), 1)
            currentEnd = new Date(monthDate.getFullYear(), monthDate.getMonth() + 1, 0, 23, 59, 59)

            previousStart = new Date(monthDate.getFullYear(), monthDate.getMonth() - 1, 1)
            previousEnd = new Date(monthDate.getFullYear(), monthDate.getMonth(), 0, 23, 59, 59)
            break
        }

        case 'year': {
            const year = selectedRange.value

            currentStart = new Date(year, 0, 1)
            currentEnd = new Date(year, 11, 31, 23, 59, 59)

            previousStart = new Date(year - 1, 0, 1)
            previousEnd = new Date(year - 1, 11, 31, 23, 59, 59)
            break
        }
    }

    return { currentStart, currentEnd, previousStart, previousEnd }
})
provide('insightDateRange', getDateRange)

watch(
    [
        dateSelectionType,
        getDateRange,
        () => [...transactionsStore.selectedTagIds],
        () => transactionsStore.filterUntagged,
    ],
    () => {
        if (!uiReady.value || !authStore.isAuthenticated) return

        patchUiState({
            periodType: dateSelectionType.value,
            periodDate: toLocalDateStr(getDateRange.value.currentStart),
            tagIds: [...transactionsStore.selectedTagIds],
            untagged: transactionsStore.filterUntagged,
        })
    },
)

const formatPeriodLabel = (monthStyle) => {
    const { currentStart: start, currentEnd: end } = getDateRange.value

    if (dateSelectionType.value === 'year') return String(start.getFullYear())
    if (dateSelectionType.value === 'month') {
        return start.toLocaleDateString('en-US', { month: monthStyle, year: 'numeric' })
    }

    const sameYear = start.getFullYear() === end.getFullYear()
    const sameMonth = sameYear && start.getMonth() === end.getMonth()
    const month = (d) => d.toLocaleDateString('en-US', { month: 'short' })

    if (sameMonth) return `${month(start)} ${start.getDate()}–${end.getDate()}, ${end.getFullYear()}`
    if (sameYear) return `${month(start)} ${start.getDate()} – ${month(end)} ${end.getDate()}, ${end.getFullYear()}`

    return `${month(start)} ${start.getDate()}, ${start.getFullYear()} – ${month(end)} ${end.getDate()}, ${end.getFullYear()}`
}
const periodLabel = computed(() => formatPeriodLabel('long'))
const periodLabelShort = computed(() => formatPeriodLabel('short'))
provide('insightDateSelectionType', dateSelectionType)

// Screen context for the assistant drawer: which tab, period and tag filter the user is looking at.
const AGENT_TAB_KEYS = new Map([
    [Analytics, 'analytics'],
    [CalendarTab, 'calendar'],
    [Budgets, 'budgets'],
    [TagDistribution, 'tags'],
    [MoneyFlow, 'money_flow'],
    [BalanceTrend, 'balance_trend'],
    [TableTab, 'table'],
    [RecurringTab, 'recurring'],
    [TagsTab, 'tags_accounts'],
    [TypesTab, 'types'],
])
const ymd = (date) => {
    if (!(date instanceof Date) || Number.isNaN(date.getTime())) return null
    const pad = (n) => String(n).padStart(2, '0')
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
}
const agentScreenContext = computed(() => {
    const { currentStart, currentEnd } = getDateRange.value
    const from = ymd(currentStart)
    const to = ymd(currentEnd)
    const tagIds = (transactionsStore.selectedTagIds ?? []).filter((id) => Number.isInteger(id)).slice(0, 50)

    return {
        tab: AGENT_TAB_KEYS.get(selectedTab.value) ?? null,
        period_type: dateSelectionType.value,
        ...(from && to ? { from, to } : {}),
        ...(tagIds.length ? { tag_ids: tagIds } : {}),
        ...(transactionsStore.filterUntagged ? { untagged: true } : {}),
    }
})
watch(agentScreenContext, (context) => agentStore.setScreenContext(context), { immediate: true })
</script>

<style scoped>
.tabs-box {
    box-shadow: none;
}

.tab {
    border: var(--border) solid var(--color-base-300) !important;
    border-radius: var(--radius-field) !important;
    box-shadow: none;
}
</style>
