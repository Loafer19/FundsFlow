<template>
    <aside class="app-sidebar hidden lg:flex fixed inset-y-0 left-0 z-40 flex-col border-r border-base-300 bg-base-200/40 backdrop-blur"
        :class="collapsed ? 'w-[68px]' : 'w-[232px]'" aria-label="Main navigation">
        <!-- Header: logo + ⌘K + collapse toggle -->
        <div class="flex items-center h-16 shrink-0 gap-1.5" :class="collapsed ? 'flex-col justify-center gap-1 h-auto py-3' : 'pl-3.5 pr-2.5'">
            <a href="/" class="flex items-center gap-2 min-w-0 rounded-field" :class="collapsed ? '' : 'flex-1'"
                :aria-label="collapsed ? 'FundsFlow' : undefined" @click.prevent="$emit('home')">
                <img src="/logo.png" alt="" width="28" height="28" class="size-7 rounded-lg shrink-0" />
                <span v-if="!collapsed" class="font-semibold tracking-tight truncate">FundsFlow</span>
            </a>
            <button v-if="!collapsed" type="button"
                class="btn btn-xs h-6 min-h-0 px-1.5 gap-1 border-base-300 bg-base-100 font-medium text-base-content/60 hover:text-base-content tooltip tooltip-bottom"
                :data-tip="'Assistant (' + shortcut + ')'" aria-label="Assistant" aria-keyshortcuts="Control+K Meta+K"
                data-agent-toggle @click="$emit('assistant')">
                                <span class="text-[11px]">{{ shortcut }}</span>
            </button>
            <button type="button" class="btn btn-ghost btn-xs btn-square text-base-content/50 hover:text-base-content tooltip"
                :class="collapsed ? 'tooltip-right mt-1' : 'tooltip-bottom'"
                :data-tip="collapsed ? 'Expand sidebar' : 'Collapse sidebar'"
                :aria-label="collapsed ? 'Expand sidebar' : 'Collapse sidebar'" :aria-expanded="!collapsed"
                @click="$emit('update:collapsed', !collapsed)">
                <ChevronsRight v-if="collapsed" :size="16" />
                <ChevronsLeft v-else :size="16" />
            </button>
        </div>

        <!-- Primary CTA -->
        <div class="shrink-0 pb-2" :class="collapsed ? 'flex justify-center' : 'px-3'">
            <button v-if="collapsed" type="button" class="btn btn-primary btn-square tooltip tooltip-right"
                data-tip="Add Transaction" aria-label="Add Transaction" @click="$emit('add')">
                <Plus :size="20" />
            </button>
            <button v-else type="button" class="btn btn-primary w-full gap-2 shadow-sm" @click="$emit('add')">
                <Plus :size="18" />
                Add Transaction
            </button>
        </div>

        <nav class="flex-1 min-h-0 px-2.5 pb-2 flex flex-col gap-px"
            :class="collapsed ? 'items-center overflow-visible' : 'overflow-y-auto'">
            <template v-for="section in sections" :key="section.id">
                <div v-if="section.label" class="shrink-0"
                    :class="collapsed ? 'my-2 h-px w-8 bg-base-300' : 'px-2.5 pt-4 pb-1 text-[11px] font-semibold uppercase tracking-wider text-base-content/40'"
                    :role="collapsed ? 'separator' : undefined">
                    <template v-if="!collapsed">{{ section.label }}</template>
                </div>
                <button v-for="item in section.items" :key="item.key" type="button"
                    class="sidebar-item" :class="[{ 'sidebar-item--active': item.key === activeKey }, collapsed ? 'sidebar-item--rail tooltip tooltip-right' : '']"
                    :data-tip="collapsed ? item.label : undefined" :aria-label="collapsed ? item.label : undefined"
                    :aria-current="item.key === activeKey ? 'page' : undefined" @click="$emit('select', item)">
                    <component :is="item.icon" :size="18" class="shrink-0" />
                    <span v-if="!collapsed" class="truncate">{{ item.label }}</span>
                </button>
            </template>
        </nav>

        <!-- Footer: Import, Settings, account -->
        <div class="shrink-0 border-t border-base-300 px-2.5 pt-2 pb-3 flex flex-col gap-px" :class="{ 'items-center': collapsed }">
            <button v-for="item in footerItems" :key="item.key" type="button"
                class="sidebar-item" :class="[{ 'sidebar-item--active': item.key === activeKey }, collapsed ? 'sidebar-item--rail tooltip tooltip-right' : '']"
                :data-tip="collapsed ? item.label : undefined" :aria-label="collapsed ? item.label : undefined"
                :aria-current="item.key === activeKey ? 'page' : undefined" @click="$emit('select', item)">
                <component :is="item.icon" :size="18" class="shrink-0" />
                <span v-if="!collapsed" class="truncate">{{ item.label }}</span>
            </button>

            <PopoverMenu v-model="profileOpen" label="Account menu" root-class="mt-1.5 flex w-full" :panel-class="collapsed ? 'w-56 !p-1' : 'w-[210px] !p-1'" :class="{ 'justify-center': collapsed }">
                <template #trigger="{ toggle, open }">
                    <button v-if="collapsed" type="button"
                        class="sidebar-item sidebar-item--rail !h-10 justify-center tooltip tooltip-right"
                        :class="{ 'tooltip-open-none': open, 'sidebar-item--active': open }" :data-tip="open ? undefined : userLabel"
                        :aria-label="userLabel + ' — account menu'" aria-haspopup="menu" :aria-expanded="open" @click="toggle">
                        <span class="flex size-7 items-center justify-center rounded-full bg-primary text-primary-content text-[11px] font-bold">{{ initial }}</span>
                    </button>
                    <button v-else type="button"
                        class="profile-trigger flex w-full items-center gap-2.5 rounded-field py-1.5 pl-2 pr-2 text-left"
                        :class="{ 'profile-trigger--open': open }" aria-haspopup="menu" :aria-expanded="open"
                        aria-label="Account menu" @click="toggle">
                        <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-primary text-primary-content text-[11px] font-bold">{{ initial }}</span>
                        <span class="min-w-0 flex-1 tooltip tooltip-top" :data-tip="userLabel">
                            <span class="block truncate text-sm font-medium">{{ userLabel }}</span>
                        </span>
                        <ChevronsUpDown :size="14" class="shrink-0 text-base-content/40" />
                    </button>
                </template>
                <template #default="{ close }">
                    <div role="menu" class="flex flex-col">
                        <div class="px-2.5 pt-1.5 pb-1.5 min-w-0">
                            <div class="truncate text-sm font-semibold">{{ userLabel }}</div>
                            <div v-if="user?.email && user.email !== userLabel" class="truncate text-xs text-base-content/50">{{ user.email }}</div>
                        </div>
                        <div class="my-1 h-px bg-base-300" role="separator"></div>
                        <a href="/docs/" target="_blank" rel="noopener" role="menuitem" class="profile-menu-item"
                            @click="close">
                            <CircleHelp :size="16" class="shrink-0" />
                            Docs
                            <ExternalLink :size="12" class="ml-auto text-base-content/40" />
                        </a>
                        <button type="button" role="menuitem" class="profile-menu-item" @click="close(); $emit('feedback')">
                            <LifeBuoy :size="16" class="shrink-0" />
                            Feedback
                        </button>
                        <div class="my-1 h-px bg-base-300" role="separator"></div>
                        <button type="button" role="menuitem" class="profile-menu-item profile-menu-item--danger"
                            :disabled="loggingOut" @click="close(); $emit('logout')">
                            <span v-if="loggingOut" class="loading loading-spinner loading-xs"></span>
                            <LogOut v-else :size="16" class="shrink-0" />
                            Log out
                        </button>
                    </div>
                </template>
            </PopoverMenu>
        </div>
    </aside>
</template>

<script setup>
import {
    ChevronsLeft,
    ChevronsRight,
    ChevronsUpDown,
    CircleHelp,
    ExternalLink,
    LifeBuoy,
    LogOut,
    Plus,
} from '@lucide/vue'
import { computed, ref, watch } from 'vue'
import PopoverMenu from './PopoverMenu.vue'

const props = defineProps({
    // [{ id, label?, items: [{ key, label, icon }] }]; a section without a label has no heading.
    sections: { type: Array, required: true },
    footerItems: { type: Array, default: () => [] },
    activeKey: { type: String, default: '' },
    collapsed: { type: Boolean, default: false },
    user: { type: Object, default: null },
    loggingOut: { type: Boolean, default: false },
})
defineEmits(['select', 'add', 'assistant', 'home', 'feedback', 'logout', 'update:collapsed'])

const profileOpen = ref(false)
watch(
    () => props.collapsed,
    () => {
        profileOpen.value = false
    },
)

const isMac =
    typeof navigator !== 'undefined' && /Mac|iPhone|iPad/i.test(navigator.platform || navigator.userAgent || '')
const shortcut = isMac ? '⌘K' : 'Ctrl K'

const userLabel = computed(() => props.user?.name || props.user?.email || 'Account')
const initial = computed(() => (userLabel.value.trim()[0] || 'A').toUpperCase())
</script>

<style scoped>
.app-sidebar {
    transition: width 0.2s ease;
}

.sidebar-item {
    display: flex;
    align-items: center;
    gap: 0.625rem;
    width: 100%;
    height: 2.25rem;
    padding: 0 0.625rem;
    border-radius: var(--radius-field);
    font-size: 0.875rem;
    font-weight: 500;
    text-align: left;
    color: color-mix(in oklab, var(--color-base-content) 80%, transparent);
    cursor: pointer;
    transition:
        background-color 0.2s ease,
        color 0.2s ease;
}

.sidebar-item :deep(svg) {
    color: color-mix(in oklab, var(--color-base-content) 55%, transparent);
    transition: color 0.2s ease;
}

.sidebar-item:hover {
    background-color: color-mix(in oklab, var(--color-base-content) 6%, transparent);
    color: var(--color-base-content);
}

.sidebar-item:focus-visible {
    outline: 2px solid var(--color-primary);
    outline-offset: 1px;
}

.sidebar-item--active,
.sidebar-item--active:hover {
    background-color: color-mix(in oklab, var(--color-primary) 28%, transparent);
    color: var(--color-base-content);
    font-weight: 600;
}

.sidebar-item--active :deep(svg) {
    color: var(--color-base-content);
}

.sidebar-item--rail {
    width: 2.75rem;
    height: 2.5rem;
    justify-content: center;
    padding: 0;
}

.profile-trigger {
    cursor: pointer;
    transition: background-color 0.2s ease;
}

.profile-trigger:hover,
.profile-trigger--open {
    background-color: color-mix(in oklab, var(--color-base-content) 6%, transparent);
}

.profile-trigger:focus-visible {
    outline: 2px solid var(--color-primary);
    outline-offset: 1px;
}

.profile-menu-item {
    display: flex;
    align-items: center;
    gap: 0.625rem;
    width: 100%;
    height: 2.125rem;
    padding: 0 0.625rem;
    border-radius: var(--radius-field);
    font-size: 0.875rem;
    font-weight: 500;
    text-align: left;
    cursor: pointer;
    transition:
        background-color 0.2s ease,
        color 0.2s ease;
}

.profile-menu-item:hover,
.profile-menu-item:focus-visible {
    background-color: color-mix(in oklab, var(--color-base-content) 6%, transparent);
}

.profile-menu-item--danger {
    color: var(--color-error);
}

.profile-menu-item--danger:hover,
.profile-menu-item--danger:focus-visible {
    background-color: color-mix(in oklab, var(--color-error) 10%, transparent);
}
</style>
