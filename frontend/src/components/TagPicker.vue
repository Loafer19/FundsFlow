<template>
    <div v-if="tagsStore.active.length || selectedArchived.length" class="mb-4 min-w-0">
        <div v-if="compact" class="flex flex-wrap items-center gap-1.5 mb-2">
            <span v-for="tag in selectedTags" :key="tag.id"
                class="badge badge-info gap-1 pl-2 pr-0.5 min-w-0 max-w-full">
                <span class="truncate">{{ tag.emoji }} {{ tag.title }}</span>
                <button type="button" class="btn btn-ghost btn-xs btn-circle shrink-0"
                    :aria-label="`Remove ${tag.title}`" @click="toggle(tag.id)">
                    <X :size="12" />
                </button>
            </span>
            <button type="button" class="btn btn-sm border-base-300 shrink-0" :aria-expanded="pickerOpen"
                aria-label="Tags" @click="pickerOpen = !pickerOpen">
                Tags
            </button>
        </div>

        <label v-if="searchable && showTree" class="input input-sm w-full border-base-300 mb-2">
            <Search :size="14" class="text-base-content/60" />
            <input v-model="query" type="search" placeholder="Search tags" aria-label="Search tags" />
        </label>

        <div v-if="showTree" class="tags-tree flex flex-col justify-start gap-1 min-w-0"
            :class="{ 'tags-tree-nested': !compact }">
            <div v-for="tag in visibleTags" :key="tag.id" class="flex items-center gap-0.5 min-w-0"
                :style="{ paddingLeft: `${tag.depth * 20}px` }">
                <button v-if="tag.hasChildren" type="button" class="btn btn-ghost btn-xs btn-square shrink-0"
                    :aria-expanded="isExpanded(tag)" :aria-label="`${isExpanded(tag) ? 'Collapse' : 'Expand'} ${tag.title}`"
                    @click="toggleExpanded(tag)">
                    <ChevronRight :size="14" class="transition-transform" :class="{ 'rotate-90': isExpanded(tag) }" />
                </button>
                <span v-else-if="hasTree" class="w-6 shrink-0" aria-hidden="true"></span>

                <button type="button" @click="toggle(tag.id)" class="badge badge-info gap-0 px-1 text-lg cursor-pointer min-w-0 max-w-full"
                    :class="{ 'badge-soft': !modelValue.includes(tag.id), tooltip: tag.archived_at }"
                    :data-tip="tag.archived_at ? 'Archived tag' : undefined"
                    :aria-label="[tag.emoji, tag.title].filter(Boolean).join(' ')"
                    :aria-pressed="modelValue.includes(tag.id)">
                    <span class="shrink-0">{{ tag.emoji }}</span>
                    <span class="truncate">{{ tag.title }}</span>
                </button>

                <span v-if="tag.hasChildren && !isExpanded(tag)" class="text-xs text-base-content/40 ml-1">
                    {{ tag.childCount }}
                </span>
            </div>

            <div v-if="!visibleTags.length" class="text-sm text-base-content/60">No tags match</div>
        </div>
    </div>
    <div v-else class="text-sm text-base-content/60 mb-4">No tags yet — create one first</div>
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
    // Selected chips + a Tags button; the tree is hidden until opened (transaction form).
    compact: { type: Boolean, default: false },
})

// Child tags sit collapsed under their parent. A parent opens on its chevron, and on its own when one of
// its descendants is selected or while searching; a chevron click overrides that automatic state.
const SEARCH_FROM = 9
const query = ref('')
const manual = ref({})
const pickerOpen = ref(false)

const searchable = computed(() => tagsStore.active.length >= SEARCH_FROM)
const showTree = computed(() => !props.compact || pickerOpen.value)

const selectedTags = computed(() =>
    modelValue.value.map((id) => tagsStore.tags.find((tag) => tag.id === id)).filter(Boolean),
)

const searching = computed(() => query.value.trim() !== '')

// Already-selected archived tags stay visible so an old record can keep or drop them.
const selectedArchived = computed(() =>
    tagsStore.tags.filter((tag) => tag.archived_at && modelValue.value.includes(tag.id)),
)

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
    return tag.descendantIds.some((id) => modelValue.value.includes(id))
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

const toggle = (id) => {
    haptic.select()

    if (props.single) {
        modelValue.value = modelValue.value.includes(id) ? [] : [id]
        return
    }

    const index = modelValue.value.indexOf(id)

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
