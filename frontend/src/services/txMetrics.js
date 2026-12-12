// Metric readings logged from Add / Edit Transaction: which trackers a transaction's tags bring in, how a
// typed value reads, and the live "what this reading means" preview (see MetricReadingsField.vue).

/** The tag ids and every tag above them: a tracker on "Utilities" also serves its sub-tag "Electricity". */
const withAncestors = (tagIds, tags) => {
    const byId = new Map(tags.map((tag) => [tag.id, tag]))
    const out = new Set()

    for (const id of tagIds) {
        let tag = byId.get(id)

        while (tag && !out.has(tag.id)) {
            out.add(tag.id)
            tag = tag.parent_id == null ? null : byId.get(tag.parent_id)
        }
    }

    return out
}

/** Trackers linked to any of the picked (non-account) tags or their parents, in the order of the Dashboard. */
export const trackersForTags = (trackers, tagIds, tags) => {
    if (!tagIds.length) return []
    const ids = withAncestors(tagIds, tags)

    return trackers.filter((tracker) => tracker.tag_id != null && ids.has(tracker.tag_id))
}

/** What the user typed: null when blank, NaN when it is not a number, else the number ("12 557,5" → 12557.5). */
export const parseReading = (raw) => {
    const text = String(raw ?? '')
        .replace(/[\s\u00a0\u202f]/g, '')
        .trim()

    if (text === '') return null

    const lastComma = text.lastIndexOf(',')
    const lastDot = text.lastIndexOf('.')
    const decimal = lastComma > lastDot ? ',' : '.'
    const normalized = decimal === ',' ? text.replace(/\./g, '').replace(',', '.') : text.replace(/,/g, '')

    if (!/^-?\d+(\.\d+)?$/.test(normalized)) return Number.NaN

    const value = Number(normalized)

    return Number.isFinite(value) && Math.abs(value) < 1e11 ? Math.round(value * 10000) / 10000 : Number.NaN
}

/** The newest reading (the API sends them newest first). */
export const latestReading = (tracker) => tracker.readings?.[0] ?? null

/** The reading a new one dated `date` follows: the newest on or before that day. */
export const readingBefore = (tracker, date) =>
    (tracker.readings ?? []).find((reading) => reading.recorded_at <= date) ?? null

/** A reading of this tracker already logged on this day. */
export const loggedOn = (tracker, date) => (tracker.readings ?? []).filter((reading) => reading.recorded_at === date)

/**
 * Preview of a typed value: a meter shows what was used since the reading before (and the cost per unit when the
 * transaction has an amount), a snapshot shows the change. { delta, cost, below, first } (all optional).
 */
export const previewReading = (tracker, value, date, amount) => {
    const previous = readingBefore(tracker, date)

    if (!previous) return { first: true }

    const delta = Math.round((value - Number(previous.value)) * 10000) / 10000

    if (tracker.mode === 'meter' && delta < 0) return { below: true, delta }

    const cost = tracker.mode === 'meter' && delta > 0 && amount > 0 ? amount / delta : null

    return { delta, cost }
}
