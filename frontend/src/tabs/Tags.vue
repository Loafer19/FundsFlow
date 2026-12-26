<template>
    <section class="min-w-0 max-w-5xl" aria-labelledby="tags_page_title">
            <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                <h2 id="tags_page_title" class="text-xl font-semibold tracking-tight">
                    Tags &amp; Accounts
                    <span v-if="active.length" class="font-normal text-base-content/50">· {{ active.length }}</span>
                </h2>
                <div class="flex items-center gap-2 max-sm:w-full">
                    <label v-if="searchable" class="input input-sm w-full sm:w-64 border-base-300">
                        <Search :size="14" class="text-base-content/60" />
                        <input v-model="query" type="search" placeholder="Search tags" aria-label="Search tags" />
                    </label>
                    <button type="button" @click="tagsStore.openForm()" class="btn btn-primary btn-sm shrink-0">
                        <Plus :size="20" />
                        New tag
                    </button>
                </div>
            </div>

            <EmptyState v-if="!active.length && !archived.length" :icon="Tag" title="No tags yet"
                description="Create a few to organize transactions" action-label="New tag"
                @action="tagsStore.openForm()">
                <div v-if="starterSets.length" class="flex flex-col gap-1">
                    <span class="text-sm text-base-content/80">Or start from a set</span>
                    <div class="flex flex-wrap justify-center gap-1.5">
                        <button v-for="set in starterSets" :key="set.title" type="button"
                            class="btn btn-sm btn-outline border-base-300" :disabled="Boolean(tagsStore.isLoading)"
                            @click="tagsStore.createSet(set)">
                            <span>{{ set.emoji }}</span>
                            {{ set.title }}
                            <span class="text-base-content/50 font-normal">{{ set.children.length + 1 }}</span>
                        </button>
                    </div>
                </div>
            </EmptyState>

            <div v-else>
                <div class="rounded-box border border-base-300 bg-base-100 p-2 sm:p-4">
                    <template v-for="(section, sectionIndex) in sections" :key="section.key">
                    <h3 v-if="section.label" class="tag-section-label" :class="{ 'mt-3': sectionIndex > 0 }">
                        {{ section.label }}
                        <span class="font-normal text-base-content/40">· {{ section.count }}</span>
                    </h3>
                    <ul v-if="section.rows.length" class="flex flex-col" role="tree" :aria-label="section.label || 'Tags'">
                        <li v-for="tag in section.rows" :key="tag.id" role="treeitem" :aria-level="tag.depth + 1"
                            :aria-expanded="tag.hasChildren ? isOpen(tag) : undefined"
                            class="flex items-center gap-1 border-b border-base-200 py-1 last:border-b-0"
                            :style="{ paddingLeft: `${tag.depth * 20}px` }">
                            <button v-if="tag.hasChildren" type="button" class="btn btn-ghost btn-xs btn-square shrink-0"
                                :aria-label="`${isOpen(tag) ? 'Collapse' : 'Expand'} ${tag.title}`" @click="toggle(tag)">
                                <ChevronRight :size="14" class="transition-transform duration-200"
                                    :class="{ 'rotate-90': isOpen(tag) }" />
                            </button>
                            <span v-else-if="hasTree" class="w-6 shrink-0" aria-hidden="true"></span>

                            <button type="button"
                                class="flex min-w-0 flex-1 items-center gap-2 rounded-field px-1 py-1 text-left transition-colors duration-200 hover:bg-base-200"
                                :aria-label="`Edit ${tag.title}`" @click="tagsStore.openForm(tag)">
                                <span v-if="tag.role === 'account'" class="tag-emoji-account shrink-0" data-tag-role="account">{{ tag.emoji }}</span>
                                <span v-else class="badge badge-soft badge-info text-xl py-4 px-2 shrink-0">{{ tag.emoji }}</span>
                                <span class="min-w-0 truncate">
                                    <template v-for="(part, index) in parts(tag.title)" :key="index">
                                        <mark v-if="part.hit" class="rounded-sm bg-warning/40 text-inherit">{{ part.text }}</mark>
                                        <template v-else>{{ part.text }}</template>
                                    </template>
                                </span>
                                <span v-if="tag.hasChildren && !isOpen(tag)" class="text-xs text-base-content/40 shrink-0">
                                    {{ tag.childCount }}
                                </span>
                            </button>

                            <!-- Option C: fixed columns on the right — “Account” pill, then the count badge. -->
                            <span v-if="hasAccounts" class="tag-account-pill"
                                :class="{ 'tag-slot': tag.role !== 'account' }"
                                :aria-hidden="tag.role !== 'account' ? 'true' : undefined" role="img"
                                :aria-label="tag.role === 'account' ? 'Account' : undefined">
                                <Wallet :size="11" stroke-width="2.25" aria-hidden="true" />
                                <span>Account</span>
                            </span>

                            <span v-if="tag.transactions_count !== undefined"
                                class="tag-count-pill tooltip tooltip-left"
                                :class="{ 'tag-slot': !showCount(tag) }"
                                :aria-hidden="!showCount(tag) ? 'true' : undefined"
                                :data-tip="showCount(tag) ? `${tag.transactions_count} transaction${tag.transactions_count === 1 ? '' : 's'}` : undefined">
                                {{ tag.transactions_count }}
                            </span>

                            <TagMenu :tag="tag" @edit="tagsStore.openForm(tag)" @add-child="tagsStore.openForm(null, tag.id)"
                                @archive="archive(tag)" />
                        </li>
                    </ul>
                    </template>
                    <p v-if="!visible.length && active.length" class="py-6 text-center text-sm text-base-content/60">
                        No tags match “{{ query.trim() }}”
                    </p>

                    <details v-if="archivedShown.length" class="mt-2 px-1" :open="!active.length || searching">
                        <summary class="text-xs text-base-content/60 cursor-pointer py-1">
                            Archived ({{ archivedShown.length }})
                        </summary>
                        <ul class="flex flex-col gap-1 mt-1">
                            <li v-for="tag in archivedShown" :key="tag.id" class="flex items-center gap-2 text-sm py-1">
                                <span v-if="tag.role === 'account'" class="tag-emoji-account tag-emoji-account-sm shrink-0 opacity-70" data-tag-role="account">{{ tag.emoji }}</span>
                                <span v-else class="badge badge-soft badge-neutral text-lg py-3 px-2">{{ tag.emoji }}</span>
                                <span class="flex-1 truncate text-base-content/70">{{ tag.title }}</span>
                                <button type="button" class="btn btn-ghost btn-xs" :disabled="Boolean(tagsStore.isLoading)"
                                    @click="tagsStore.restore(tag.id)">Restore</button>
                            </li>
                        </ul>
                    </details>
                </div>
            </div>
    </section>
</template>

<script setup>
import { ChevronRight, Plus, Search, Tag, Wallet } from '@lucide/vue'
import { computed, onMounted, ref } from 'vue'
import EmptyState from '../components/EmptyState.vue'
import TagMenu from '../components/tags/TagMenu.vue'
import { askConfirm } from '../services/confirmDialog.js'
import { TAG_STARTER_SETS } from '../services/tagStarterSets.js'
import { useTagsStore } from '../services/tags.js'

const tagsStore = useTagsStore()

const active = computed(() => tagsStore.list())
const archived = computed(() => tagsStore.archived)

// Counts are read once per visit, so they are fresh without polling.
onMounted(() => tagsStore.refreshCounts())

// Starter sets: not offered when a tag with that title already exists.
const starterSets = computed(() =>
    TAG_STARTER_SETS.filter(
        (set) => !tagsStore.tags.some((tag) => tag.title.toLowerCase() === set.title.toLowerCase()),
    ),
)

// --- Search and the collapsible tree ---------------------------------------------------------
const SEARCH_FROM = 8
const query = ref('')
const searching = computed(() => query.value.trim() !== '')
const searchable = computed(() => active.value.length + archived.value.length >= SEARCH_FROM)
const needle = computed(() => query.value.trim().toLowerCase())

// Open parents stay open for the session (also across a reload).
const STORAGE_KEY = 'tags:expanded'
const readOpen = () => {
    try {
        return new Set(JSON.parse(sessionStorage.getItem(STORAGE_KEY) ?? '[]'))
    } catch {
        return new Set()
    }
}
const openIds = ref(readOpen())

const toggle = (tag) => {
    const next = new Set(openIds.value)
    if (next.has(tag.id)) next.delete(tag.id)
    else next.add(tag.id)
    openIds.value = next

    try {
        sessionStorage.setItem(STORAGE_KEY, JSON.stringify([...next]))
    } catch {
        // Private mode: the tree just forgets its state on reload.
    }
}

const isOpen = (tag) => searching.value || openIds.value.has(tag.id)

const tree = computed(() => {
    const list = active.value
    const parentOf = new Map(list.map((tag) => [tag.id, tag.parent_id]))
    const children = new Map()
    for (const tag of list)
        if (tag.parent_id != null) children.set(tag.parent_id, [...(children.get(tag.parent_id) ?? []), tag.id])

    const countBelow = (id) => (children.get(id) ?? []).reduce((sum, child) => sum + 1 + countBelow(child), 0)

    return {
        parentOf,
        rows: list.map((tag) => ({ ...tag, hasChildren: children.has(tag.id), childCount: countBelow(tag.id) })),
    }
})

const hasTree = computed(() => tree.value.rows.some((tag) => tag.hasChildren))

// The “Account” column only takes space when at least one tag is an account.
const hasAccounts = computed(() => active.value.some((tag) => tag.role === 'account'))

// A 0 on a parent folder (no direct transactions of its own) leaves the slot empty;
// a leaf with 0 keeps a subtle 0 badge, as before.
const showCount = (tag) => Boolean(tag.transactions_count) || !tag.hasChildren

const visible = computed(() => {
    const { parentOf, rows } = tree.value

    if (searching.value) {
        // A match keeps its ancestors on screen for context.
        const keep = new Set()
        for (const tag of rows) {
            if (!tag.title.toLowerCase().includes(needle.value)) continue
            for (let id = tag.id; id != null; id = parentOf.get(id)) keep.add(id)
        }

        return rows.filter((tag) => keep.has(tag.id))
    }

    const shown = (tag) => {
        const parent = tag.parent_id
        return parent == null || (openIds.value.has(parent) && shown({ parent_id: parentOf.get(parent) }))
    }

    return rows.filter(shown)
})

// Accounts and categories as two sections. A subtree follows its root tag's role, so a child
// never leaves its parent (an account nested under a category stays indented in Categories).
const sections = computed(() => {
    const rows = visible.value
    if (!hasAccounts.value) return [{ key: 'all', label: '', rows, count: rows.length }]

    const byId = new Map(tree.value.rows.map((tag) => [tag.id, tag]))
    const rootIsAccount = (tag) => {
        let current = tag
        const seen = new Set()
        while (current.parent_id != null && byId.has(current.parent_id) && !seen.has(current.id)) {
            seen.add(current.id)
            current = byId.get(current.parent_id)
        }
        return current.role === 'account'
    }

    const accounts = rows.filter(rootIsAccount)
    const categories = rows.filter((tag) => !rootIsAccount(tag))
    // Counts cover the whole section (collapsed children included), or the matches while searching.
    const totals = searching.value ? rows : tree.value.rows
    const count = (list) => list.length

    return [
        { key: 'accounts', label: 'Accounts', rows: accounts, count: count(totals.filter(rootIsAccount)) },
        {
            key: 'categories',
            label: 'Categories',
            rows: categories,
            count: count(totals.filter((tag) => !rootIsAccount(tag))),
        },
    ].filter((section) => section.rows.length)
})

const archivedShown = computed(() =>
    searching.value ? archived.value.filter((tag) => tag.title.toLowerCase().includes(needle.value)) : archived.value,
)

// Title split around the search text, for the highlight.
const parts = (title) => {
    if (!searching.value) return [{ text: title, hit: false }]

    const at = title.toLowerCase().indexOf(needle.value)
    if (at === -1) return [{ text: title, hit: false }]

    return [
        { text: title.slice(0, at), hit: false },
        { text: title.slice(at, at + needle.value.length), hit: true },
        { text: title.slice(at + needle.value.length), hit: false },
    ].filter((part) => part.text)
}

// --- Archive ---------------------------------------------------------------------------------
const archive = async (tag) => {
    const ids = tagsStore.descendantIds(tag.id)
    const below = tagsStore.active.filter((item) => item.id !== tag.id && ids.has(item.id)).length

    const ok = await askConfirm({
        title: 'Archive tag?',
        message:
            `“${tag.title}”${below ? ` and ${below} sub-tag${below === 1 ? '' : 's'}` : ''} will be archived. ` +
            `Transactions keep their tags.${below ? " Restoring a parent doesn't restore its sub-tags." : ''}`,
        actionLabel: 'Archive',
        danger: true,
    })

    if (ok) tagsStore.archive(tag.id)
}
</script>

<style scoped>
.tag-section-label {
    padding: 4px 4px 2px;
    font-size: 11px;
    font-weight: 600;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    color: color-mix(in oklab, var(--color-base-content) 55%, transparent);
}

/* Account emoji: the neutral bordered mini-card surface used for account chips in transactions. */
.tag-emoji-account {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 40px;
    height: 40px;
    border-radius: var(--radius-md, 6px);
    border: 1px solid color-mix(in oklab, var(--color-base-content) 20%, transparent);
    background: color-mix(in oklab, var(--color-base-200) 70%, var(--color-base-100));
    font-size: 20px;
    line-height: 1;
    box-shadow: 0 1px 1px color-mix(in oklab, var(--color-base-content) 6%, transparent);
}

.tag-emoji-account-sm {
    width: 32px;
    height: 32px;
    font-size: 18px;
}

.tag-account-pill {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 4px;
    flex: none;
    width: 78px;
    height: 22px;
    padding: 0 8px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 500;
    line-height: 1;
    white-space: nowrap;
    color: var(--color-primary-content);
    background: color-mix(in oklab, var(--color-primary) 28%, var(--color-base-100));
}

.tag-count-pill {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: none;
    min-width: 28px;
    height: 22px;
    padding: 0 7px;
    border-radius: 999px;
    font-size: 12px;
    font-variant-numeric: tabular-nums;
    line-height: 1;
    color: color-mix(in oklab, var(--color-base-content) 60%, transparent);
    background: var(--color-base-200);
}

.tag-slot {
    visibility: hidden;
}

/* Narrow screens: the pill keeps only the wallet icon, so tag names keep their room. */
@media (max-width: 480px) {
    .tag-account-pill {
        width: 26px;
        padding: 0;
    }

    .tag-account-pill > span {
        display: none;
    }
}
</style>
