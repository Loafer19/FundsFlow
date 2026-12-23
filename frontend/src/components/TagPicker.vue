<template>
    <div class="min-w-0" :class="{ 'mb-4': !bare }">
        <div v-if="compact && !bare" class="text-sm text-base-content/60 mb-1">Tags</div>

        <label v-if="searchable && hasCatalog" class="input input-sm w-full border-base-300 mb-2">
            <Search :size="14" class="text-base-content/60" />
            <input v-model="query" type="search" placeholder="Search tags" aria-label="Search tags" />
        </label>

        <div v-if="!hasCatalog" class="text-sm text-base-content/60">No tags yet — create one first</div>

        <div v-else class="flex flex-col gap-2 min-w-0">
            <!-- Selected tags stay on top, so they are visible without scrolling the list. -->
            <div v-if="grouped && selectedTags.length" class="flex flex-wrap gap-1 pb-1" aria-label="Selected tags">
                <button v-for="tag in selectedTags" :key="'sel-' + tag.id" type="button"
                    class="badge badge-info gap-1 px-1.5 text-sm cursor-pointer max-w-full" :aria-pressed="true"
                    :aria-label="'Remove ' + [tag.emoji, tag.title].filter(Boolean).join(' ')" @click="toggle(tag.id)">
                    <span class="shrink-0">{{ tag.emoji }}</span>
                    <span class="truncate">{{ tag.title }}</span>
                    <X :size="12" class="shrink-0 opacity-70" aria-hidden="true" />
                </button>
            </div>

            <template v-for="section in sections" :key="section.key">
                <div v-if="section.label && section.tags.length"
                    class="text-[11px] font-medium uppercase tracking-wide text-base-content/50 mt-1">
                    {{ section.label }}
                </div>
                <div v-if="section.tags.length" class="tags-tree flex flex-col justify-start gap-1 min-w-0"
                    :class="[{ 'tags-tree-nested': !compact }, grouped && section.key === 'accounts' ? 'flex-row flex-wrap' : '']">
                    <div v-for="tag in section.tags" :key="tag.id" class="flex items-center gap-0.5 min-w-0"
                        :style="{ paddingLeft: (grouped && section.key === 'accounts' ? 0 : tag.depth * 20) + 'px' }">
                        <button v-if="tag.hasChildren" type="button" class="btn btn-ghost btn-xs btn-square shrink-0"
                            :aria-expanded="isExpanded(tag)" :aria-label="(isExpanded(tag) ? 'Collapse ' : 'Expand ') + tag.title"
                            @click="toggleExpanded(tag)">
                            <ChevronRight :size="14" class="transition-transform" :class="{ 'rotate-90': isExpanded(tag) }" />
                        </button>
                        <span v-else-if="hasTree && !(grouped && section.key === 'accounts')" class="w-6 shrink-0" aria-hidden="true"></span>

                        <button type="button" @click="toggle(tag.id)"
                            class="badge badge-info gap-0 px-1 text-lg cursor-pointer min-w-0 max-w-full"
                            :class="{ 'badge-soft': !has(tag.id), tooltip: tag.archived_at }"
                            :data-tip="tag.archived_at ? 'Archived tag' : undefined"
                            :aria-label="[tag.emoji, tag.title].filter(Boolean).join(' ')"
                            :aria-pressed="has(tag.id)">
                            <span class="shrink-0">{{ tag.emoji }}</span>
                            <span class="truncate">{{ tag.title }}</span>
                        </button>

                        <span v-if="tag.hasChildren && !isExpanded(tag)" class="text-xs text-base-content/40 ml-1 shrink-0">
                            {{ tag.childCount }}
                        </span>
                    </div>
                </div>
            </template>

            <div v-if="!visibleTags.length" class="text-sm text-base-content/60">No tags match</div>
        </div>
    </div>
</template>

<script setup>
import { ChevronRight, Search, X } from '@lucide/vue'
import { computed, ref } from 'vue'
import { useTagsStore } from '../services/tags.js'
import { haptic } from '../services/telegramWebApp.js'

const tagsStore = useTagsStore()

const modelValue = defineModel({ type: Array, default: () => [] })

const props = defineProps({
    // Pick at most one tag: a new click replaces the current selection (click again to clear).
    single: { type: Boolean, default: false },
    // Hide these ids (e.g. a tag cannot be its own parent).
    excludeIds: { type: Array, default: () => [] },
    // Form use: tree always visible, no nested scroll (the form body scrolls).
    compact: { type: Boolean, default: false },
    // The surrounding row already says "Tags" (a CollapseRow): no compact label, no bottom margin.
    bare: { type: Boolean, default: false },
    // Transaction form: accounts in their own section, selected tags pinned on top.
    grouped: { type: Boolean, default: false },
})

// Child tags sit collapsed under their parent. A parent opens on its chevron, and on its own when one of
// its descendants is selected or while searching; a chevron click overrides that automatic state.
const SEARCH_FROM = 9
const query = ref('')
const manual = ref({})

const searchable = computed(() => tagsStore.active.length >= SEARCH_FROM)

const has = (id) => modelValue.value.some((value) => Number(value) === Number(id))

const searching = computed(() => query.value.trim() !== '')

// Already-selected archived tags stay visible so an old record can keep or drop them.
const selectedArchived = computed(() => tagsStore.tags.filter((tag) => tag.archived_at && has(tag.id)))

const hasCatalog = computed(() => tagsStore.active.length || selectedArchived.value.length)

const tree = computed(() => {
    const list = [...tagsStore.list(), ...selectedArchived.value.map((tag) => ({ ...tag, depth: 0 }))]
    const children = {}
    for (const tag of list) {
        if (tag.parent_id != null) (children[tag.parent_id] ??= []).push(tag.id)
    }

    const descendants = (id) => (children[id] ?? []).flatMap((childId) => [childId, ...descendants(childId)])

    const excluded = new Set((props.excludeIds ?? []).map(Number))

    return list
        .filter((tag) => !excluded.has(Number(tag.id)))
        .map((tag) => ({
            ...tag,
            hasChildren: Boolean(children[tag.id]),
            childCount: (children[tag.id] ?? []).filter((id) => !excluded.has(Number(id))).length,
            descendantIds: descendants(tag.id).filter((id) => !excluded.has(Number(id))),
        }))
})

const hasTree = computed(() => tree.value.some((tag) => tag.hasChildren))

const isExpanded = (tag) => {
    if (searching.value) return true
    if (tag.id in manual.value) return manual.value[tag.id]
    return tag.descendantIds.some((id) => has(id))
}

const toggleExpanded = (tag) => {
    haptic.select()
    manual.value = { ...manual.value, [tag.id]: !isExpanded(tag) }
}

const visibleTags = computed(() => {
    const byId = Object.fromEntries(tree.value.map((tag) => [tag.id, tag]))

    if (searching.value) {
        const q = query.value.trim().toLowerCase()
        const matches = (tag) => tag.title.toLowerCase().includes(q)
        // A match keeps its ancestors on screen for context.
        return tree.value.filter((tag) => matches(tag) || tag.descendantIds.some((id) => matches(byId[id])))
    }

    const open = (tag) => {
        const parent = byId[tag.parent_id]
        return !parent || (isExpanded(parent) && open(parent))
    }

    return tree.value.filter(open)
})

const isAccount = (tag) => tag.role === 'account'

const selectedTags = computed(() =>
    [...tree.value.filter((tag) => has(tag.id))].sort(
        (a, b) =>
            modelValue.value.findIndex((v) => Number(v) === Number(a.id)) -
            modelValue.value.findIndex((v) => Number(v) === Number(b.id)),
    ),
)

// Grouped: accounts first (their own row), then categories. Ungrouped: one list, as before.
const sections = computed(() => {
    if (!props.grouped) return [{ key: 'all', label: '', tags: visibleTags.value }]
    const accounts = visibleTags.value.filter(isAccount).map((tag) => ({ ...tag, depth: 0 }))
    const categories = visibleTags.value.filter((tag) => !isAccount(tag))
    const both = accounts.length > 0 && categories.length > 0
    return [
        { key: 'accounts', label: both ? 'Accounts' : '', tags: accounts },
        { key: 'categories', label: both ? 'Categories' : '', tags: categories },
    ]
})

const toggle = (id) => {
    haptic.select()

    if (props.single) {
        modelValue.value = has(id) ? [] : [id]
        return
    }

    const index = modelValue.value.findIndex((value) => Number(value) === Number(id))

    if (index === -1) {
        modelValue.value.push(id)
    } else {
        modelValue.value.splice(index, 1)
    }
}
</script>

<style scoped>
.tags-tree-nested {
    max-height: 45vh;
    overflow-y: auto;
}

.badge {
    transition: all 0.2s ease;
}

.badge:hover {
    opacity: 0.8;
}
</style>
