// Quick add on phones: the most used categories and the account a new transaction starts on.
import { onBeforeUnmount, ref } from 'vue'

export const LAST_ACCOUNT_KEY = 'ff_last_account_tag_id'
export const NARROW_QUERY = '(max-width: 767px)'

/** A reactive media query (e.g. phones: NARROW_QUERY), cleaned up with the component. */
export const useMediaQuery = (query) => {
    const media = window.matchMedia?.(query)
    const matches = ref(Boolean(media?.matches))
    const update = (event) => {
        matches.value = event.matches
    }
    media?.addEventListener('change', update)
    onBeforeUnmount(() => media?.removeEventListener('change', update))
    return matches
}

/**
 * Up to `limit` category tags (not accounts, not archived) by how often the loaded transactions use
 * them; topped up with leaf categories, then any category, in tree order while there is little history.
 * `tags` is the active list in tree order (tagsStore.list()).
 */
export const frequentTags = (transactions, tags, limit = 6) => {
    const usable = tags.filter((tag) => !tag.archived_at && tag.role !== 'account')
    const byId = new Map(usable.map((tag) => [tag.id, tag]))
    const counts = new Map()
    const latest = new Map()

    for (const row of transactions) {
        if (row.kind === 'transfer') continue
        const at = String(row.at ?? '')
        for (const tag of row.tags ?? []) {
            if (tag.link_role === 'fee' || !byId.has(tag.id)) continue
            counts.set(tag.id, (counts.get(tag.id) ?? 0) + 1)
            if (at > (latest.get(tag.id) ?? '')) latest.set(tag.id, at)
        }
    }

    const ranked = [...counts.keys()]
        .sort((a, b) => counts.get(b) - counts.get(a) || (latest.get(b) ?? '').localeCompare(latest.get(a) ?? ''))
        .slice(0, limit)
        .map((id) => byId.get(id))

    if (ranked.length < limit) {
        const parents = new Set(usable.map((tag) => tag.parent_id).filter((id) => id != null))
        const leaves = usable.filter((tag) => !parents.has(tag.id))
        for (const tag of [...leaves, ...usable]) {
            if (ranked.length >= limit) break
            if (!ranked.includes(tag)) ranked.push(tag)
        }
    }

    return ranked
}

const storedAccountId = () => {
    try {
        const id = Number(localStorage.getItem(LAST_ACCOUNT_KEY))
        return Number.isInteger(id) && id > 0 ? id : null
    } catch {
        return null
    }
}

/** The account a new transaction starts on: the last one saved, else the newest transaction's, else the first. */
export const defaultAccountId = (accounts, transactions) => {
    if (!accounts.length) return null
    const ids = new Set(accounts.map((tag) => tag.id))
    const stored = storedAccountId()
    if (stored != null && ids.has(stored)) return stored

    let newest = null
    for (const row of transactions) {
        if (row.kind === 'transfer') continue
        const account = (row.tags ?? []).find((tag) => ids.has(tag.id))
        if (!account) continue
        const key = `${String(row.at ?? '')}|${String(row.id ?? 0).padStart(12, '0')}`
        if (!newest || key > newest.key) newest = { key, id: account.id }
    }

    return newest?.id ?? accounts[0].id
}

export const rememberAccount = (id) => {
    try {
        if (id != null) localStorage.setItem(LAST_ACCOUNT_KEY, String(id))
    } catch {
        // Private mode: the newest transaction still gives a sensible default.
    }
}
