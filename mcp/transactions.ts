// Pure helpers for MCP transaction payloads and responses: request bodies for create/update (splits,
// transfer fees / received amounts, location), early checks that mirror the backend rules
// (App\Support\TagSplits, App\Support\TransferData), and compact response shaping.
// Side-effect free so they can be unit-tested.

import { isSplit, isTransfer, type TagRecord, type TransactionRecord, transactionDay } from './analytics.ts'

export type SplitInput = { tag_id: number; amount: number }

export type LocationInput = { lat: number; lng: number; title?: string | null; address?: string | null }

export type MetricReadingInput = { tracker_id: number; value: number; note?: string | null }

export type TransactionWriteInput = {
    amount?: number
    at?: string
    note?: string | null
    tags?: number[]
    transaction_type_id?: number | null
    data?: Record<string, unknown>
    add_options?: boolean
    kind?: 'standard' | 'transfer'
    from_tag_id?: number | null
    to_tag_id?: number | null
    splits?: SplitInput[] | null
    fee?: number | null
    received_amount?: number | null
    fee_tag_id?: number | null
    location?: LocationInput | null
}

/** Drop keys whose value is undefined so JSON.stringify omits them (no null). */
export function compactPayload<T extends Record<string, unknown>>(payload: T): Record<string, unknown> {
    const out: Record<string, unknown> = {}
    for (const [key, value] of Object.entries(payload)) {
        if (value !== undefined) out[key] = value
    }
    return out
}

const hasTransferExtras = (row: TransactionWriteInput): boolean =>
    row.fee !== undefined || row.received_amount !== undefined || row.fee_tag_id !== undefined

const round2 = (value: number) => Math.round(value * 100) / 100

const isAccountTag = (tag: TagRecord): boolean => (tag.role ? tag.role === 'account' : Boolean(tag.calc_balance))

/**
 * Early MCP-side checks for one transaction payload; the backend re-validates everything.
 * On update the stored kind is only known to the backend, so kind-dependent checks apply only when
 * the payload itself says which kind it is. tags (optional) lets the checks tell accounts from categories.
 */
export function validateTransactionInput(
    row: TransactionWriteInput,
    mode: 'create' | 'update',
    tags?: TagRecord[],
    label = '',
): void {
    const fail = (message: string): never => {
        throw new Error(label ? label + ': ' + message : message)
    }

    const wantsTransfer = row.kind === 'transfer'
    const sidesGiven = row.from_tag_id != null || row.to_tag_id != null

    if (!wantsTransfer && sidesGiven && (row.kind === 'standard' || mode === 'create')) {
        fail('from_tag_id / to_tag_id need kind "transfer". For income/expense use tags.')
    }

    if (wantsTransfer) {
        if (row.splits != null && row.splits.length > 0)
            fail('A transfer cannot be split: splits are for income/expense rows.')
        if (row.tags?.length) fail('A transfer has no other tags: set from_tag_id and to_tag_id.')
        if (row.transaction_type_id != null) fail('A transfer has no transaction type.')
        if (mode === 'create') {
            if (row.from_tag_id == null || row.to_tag_id == null)
                fail('A transfer needs from_tag_id and to_tag_id (account tags).')
            if (row.amount == null) fail('A transfer needs an amount (positive).')
        }
        if (row.from_tag_id != null && row.from_tag_id === row.to_tag_id)
            fail('A transfer needs two different accounts.')
    } else if (hasTransferExtras(row) && (row.kind === 'standard' || mode === 'create')) {
        fail('fee, received_amount and fee_tag_id are only for transfers: set kind "transfer".')
    }

    if (row.fee != null && row.fee < 0) fail('A fee cannot be negative.')
    if (row.received_amount != null && row.received_amount < 0.01) fail('The received amount must be greater than 0.')
    if (row.fee_tag_id != null && row.fee !== undefined && !(Number(row.fee) > 0)) {
        fail('Enter the fee to give it a category (fee_tag_id needs fee > 0).')
    }

    if (tags) {
        const byId = new Map(tags.map((tag) => [tag.id, tag]))
        for (const [key, id] of [
            ['from_tag_id', row.from_tag_id],
            ['to_tag_id', row.to_tag_id],
        ] as const) {
            if (id == null) continue
            const tag = byId.get(id)
            if (!tag) fail(key + ' ' + id + ' is not one of your tags (see list_tags).')
            else if (!isAccountTag(tag) && mode === 'create')
                fail(key + ' ' + id + ' ("' + tag.title + '") is not an account tag.')
        }
        if (row.fee_tag_id != null) {
            const tag = byId.get(row.fee_tag_id)
            if (!tag) fail('fee_tag_id ' + row.fee_tag_id + ' is not one of your tags (see list_tags).')
            else if (isAccountTag(tag)) fail('A fee category must be a category, not an account.')
        }
    }

    if (row.splits != null && row.splits.length > 0) {
        const seen = new Set<number>()
        for (const split of row.splits) {
            if (seen.has(split.tag_id)) fail('Each tag can appear in a split only once (tag ' + split.tag_id + ').')
            seen.add(split.tag_id)
            if (!(round2(split.amount) >= 0.01))
                fail('A split amount must be greater than 0 (tag ' + split.tag_id + ').')
            if (row.tags && !row.tags.includes(split.tag_id)) {
                fail('Split tag ' + split.tag_id + " must be one of the transaction's tags: add it to tags.")
            }
        }

        if (tags) {
            const accountSplit = row.splits.find((split) => {
                const tag = tags.find((t) => t.id === split.tag_id)
                return tag != null && isAccountTag(tag)
            })
            if (accountSplit) fail('Only category tags can be split, not accounts (tag ' + accountSplit.tag_id + ').')

            if (row.tags) {
                const categories = row.tags.filter((id) => {
                    const tag = tags.find((t) => t.id === id)
                    return !tag || !isAccountTag(tag)
                })
                if (categories.length < 2) fail('A split needs at least two category tags, each with its own amount.')
                const splitParts = row.splits ?? []
                const missing = categories.filter((id) => !splitParts.some((split) => split.tag_id === id))
                if (missing.length)
                    fail('Enter an amount for every category tag in the split (missing: ' + missing.join(', ') + ').')
            }
        }

        if (row.splits.length < 2) fail('A split needs at least two category tags, each with its own amount.')

        if (row.amount != null) {
            const sum = round2(row.splits.reduce((acc, split) => acc + split.amount, 0))
            if (sum > round2(Math.abs(row.amount))) {
                fail(
                    'The split amounts add up to ' +
                        sum +
                        ', more than the transaction amount ' +
                        Math.abs(row.amount) +
                        '.',
                )
            }
        }
    }
}

/** Body for POST /transactions (and bulk items). */
export function buildCreateBody(row: TransactionWriteInput): Record<string, unknown> {
    if (row.kind === 'transfer') {
        return compactPayload({
            kind: 'transfer',
            amount: row.amount == null ? undefined : Math.abs(row.amount),
            at: row.at,
            note: row.note,
            from_tag_id: row.from_tag_id,
            to_tag_id: row.to_tag_id,
            fee: row.fee,
            received_amount: row.received_amount,
            fee_tag_id: row.fee_tag_id,
            location: row.location,
        })
    }

    return compactPayload({
        amount: row.amount,
        at: row.at,
        note: row.note,
        tags: row.tags ?? [],
        transaction_type_id: row.transaction_type_id,
        data: row.data,
        add_options: row.add_options,
        splits: row.splits,
        location: row.location,
    })
}

/**
 * Body for PATCH /transactions/{id} (and bulk items). Omitted keys stay omitted (kept); explicit nulls
 * are kept so splits: null clears a split and location: null clears the place.
 */
export function buildUpdateBody(fields: TransactionWriteInput): Record<string, unknown> {
    const out: Record<string, unknown> = {}
    for (const [key, value] of Object.entries(fields)) {
        if (value !== undefined) out[key] = value
    }
    if (out.kind === 'transfer' && typeof out.amount === 'number') out.amount = Math.abs(out.amount)
    if (Object.keys(out).length === 0) throw new Error('Nothing to update: pass at least one field to change.')
    return out
}

// ── Response shaping ──────────────────────────────────────────────────────────────────────────

export type SlimTagRef = {
    id: number
    title: string | null
    role: 'category' | 'account' | null
    link_role?: 'from' | 'to' | 'fee' | null
    link_amount?: number | null
}

type RawTag = {
    id: number
    title?: string | null
    role?: 'category' | 'account'
    calc_balance?: boolean
    link_role?: 'from' | 'to' | 'fee' | null
    link_amount?: number | string | null
}

type RawTransaction = Omit<TransactionRecord, 'tags' | 'attachments'> & {
    tags?: RawTag[] | null
    attachments?: { id: number; name?: string; mime?: string; size?: number }[] | null
}

const unwrapResource = (payload: unknown): unknown =>
    payload && typeof payload === 'object' && !Array.isArray(payload) && 'data' in payload && !('id' in payload)
        ? (payload as { data: unknown }).data
        : payload

/** Compact transaction: the API fields that matter, with slim tag refs instead of full nested tags. */
export function slimTransaction(input: unknown): Record<string, unknown> {
    const tx = unwrapResource(input) as RawTransaction
    if (!tx || typeof tx !== 'object') return input as Record<string, unknown>

    const transfer = isTransfer(tx)
    const out: Record<string, unknown> = {
        id: tx.id,
        at: transactionDay(tx.at) || tx.at,
        amount: tx.amount,
        kind: tx.kind ?? 'standard',
    }

    if (transfer) {
        out.transfer_from_tag_id = tx.transfer_from_tag_id ?? null
        out.transfer_to_tag_id = tx.transfer_to_tag_id ?? null
        if (tx.transfer_fee) out.transfer_fee = tx.transfer_fee
        if (tx.transfer_received_amount != null && tx.transfer_received_amount !== tx.amount) {
            out.transfer_received_amount = tx.transfer_received_amount
        }
        if (tx.transfer_fee_tag_id != null) out.transfer_fee_tag_id = tx.transfer_fee_tag_id
    } else if (tx.splits?.length || isSplit(tx)) {
        out.splits = tx.splits ?? null
    }

    if (tx.note) out.note = tx.note
    out.source = tx.source ?? null
    if (tx.transaction_type_id != null) {
        out.transaction_type_id = tx.transaction_type_id
        out.field_values = tx.data ?? {}
    }
    if (tx.location) out.location = tx.location

    out.tags = (tx.tags ?? []).map((tag): SlimTagRef => {
        const ref: SlimTagRef = {
            id: tag.id,
            title: tag.title ?? null,
            role: tag.role ?? (tag.calc_balance ? 'account' : 'category'),
        }
        if (tag.link_role != null) ref.link_role = tag.link_role
        if (tag.link_amount != null) ref.link_amount = Number(tag.link_amount)
        return ref
    })

    const attachments = tx.attachments ?? []
    if (attachments.length) {
        out.attachments = attachments.map((file) => ({
            id: file.id,
            name: file.name,
            mime: file.mime,
            size: file.size,
        }))
    }

    return out
}

const listOf = (payload: unknown): unknown[] | null => {
    if (Array.isArray(payload)) return payload
    if (payload && typeof payload === 'object' && Array.isArray((payload as { data?: unknown }).data)) {
        return (payload as { data: unknown[] }).data
    }
    return null
}

/** Slim every transaction in a list response (plain array or {data: [...]}). */
export function slimTransactionList(payload: unknown): unknown {
    const list = listOf(payload)
    return list ? list.map(slimTransaction) : payload
}

/** Slim the transactions inside a bootstrap response, leaving the rest as is. */
export function slimBootstrap(payload: unknown): unknown {
    if (!payload || typeof payload !== 'object') return payload
    const body = payload as Record<string, unknown>
    if (!Array.isArray(body.transactions)) return payload
    return { ...body, transactions: body.transactions.map(slimTransaction) }
}

// ── List filters ─────────────────────────────────────────────────────────────────────────────

export type ListFilters = {
    kind?: 'standard' | 'transfer'
    q?: string
    source?: string
    has_attachments?: boolean
    has_location?: boolean
    has_splits?: boolean
}

export function applyListFilters<T extends TransactionRecord>(rows: T[], filters: ListFilters): T[] {
    const needle = filters.q?.trim().toLowerCase()

    return rows.filter((row) => {
        if (filters.kind && (row.kind ?? 'standard') !== filters.kind) return false
        if (filters.source && (row.source ?? '') !== filters.source) return false
        if (filters.has_attachments != null && (row.attachments?.length ?? 0) > 0 !== filters.has_attachments)
            return false
        if (filters.has_location != null && Boolean(row.location) !== filters.has_location) return false
        if (filters.has_splits != null && isSplit(row) !== filters.has_splits) return false
        if (needle) {
            const inNote = (row.note ?? '').toLowerCase().includes(needle)
            const inTags = (row.tags ?? []).some((tag) => (tag.title ?? '').toLowerCase().includes(needle))
            if (!inNote && !inTags) return false
        }
        return true
    })
}

// ── Metric readings logged with a transaction ────────────────────────────────────────────────

export type TrackerRecord = {
    id: number
    title?: string
    unit?: string
    readings?: { id: number; value: number | string; recorded_at: string }[]
}

/** Readings to post: skips one already logged on that day with the same value (like the web form). */
export function readingsToLog(
    requested: MetricReadingInput[],
    trackers: TrackerRecord[],
    date: string,
): { post: MetricReadingInput[]; skipped: { tracker_id: number; reason: string }[] } {
    const post: MetricReadingInput[] = []
    const skipped: { tracker_id: number; reason: string }[] = []
    const seen = new Set<number>()

    for (const reading of requested) {
        if (seen.has(reading.tracker_id)) {
            skipped.push({ tracker_id: reading.tracker_id, reason: 'duplicate tracker in metric_readings' })
            continue
        }
        seen.add(reading.tracker_id)
        const tracker = trackers.find((item) => item.id === reading.tracker_id)
        if (!tracker) {
            skipped.push({ tracker_id: reading.tracker_id, reason: 'unknown tracker (see list_metric_trackers)' })
            continue
        }
        const exists = (tracker.readings ?? []).some(
            (row) => row.recorded_at.slice(0, 10) === date && Number(row.value) === reading.value,
        )
        if (exists) {
            skipped.push({ tracker_id: reading.tracker_id, reason: 'already logged on ' + date + ' with this value' })
            continue
        }
        post.push(reading)
    }

    return { post, skipped }
}
