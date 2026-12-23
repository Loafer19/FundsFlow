// Pure helpers for MCP analytics tools. Kept free of I/O so agent-test can check them
// against fixtures. Period math uses calendar days (UTC date arithmetic) and a
// precomputed "today" in the user's timezone — the same whole-day idea as PeriodRange.

export const PERIOD_PRESETS = [
    'this_week',
    'last_week',
    'this_month',
    'last_month',
    'last_7_days',
    'last_30_days',
    'this_quarter',
    'last_quarter',
    'this_year',
    'last_year',
] as const

export type PeriodPreset = (typeof PERIOD_PRESETS)[number]

export type TagRecord = {
    id: number
    parent_id: number | null
    title: string
    emoji?: string | null
    calc_balance?: boolean
    role?: 'category' | 'account'
    initial_balance?: number | null
    archived_at?: string | null
}

export type LinkRole = 'from' | 'to' | 'fee' | null

/** A tag as nested on a transaction: link_role / link_amount describe the tag_transaction link. */
export type TransactionTagRef = {
    id: number
    title?: string | null
    role?: 'category' | 'account'
    link_role?: LinkRole
    link_amount?: number | string | null
}

export type TransactionRecord = {
    id: number
    at: string
    amount: number
    note?: string | null
    source?: string | null
    transaction_type_id?: number | null
    kind?: 'standard' | 'transfer'
    transfer_from_tag_id?: number | null
    transfer_to_tag_id?: number | null
    splits?: { tag_id: number; amount: number }[] | null
    transfer_fee?: number | null
    transfer_received_amount?: number | null
    transfer_fee_tag_id?: number | null
    location?: unknown
    data?: Record<string, unknown> | null
    tags?: TransactionTagRef[] | null
    attachments?: unknown[] | null
}

/** A move between two account tags: not income, not an expense. */
export const isTransfer = (transaction: TransactionRecord): boolean => transaction.kind === 'transfer'

const linkAmount = (tag: TransactionTagRef | undefined | null): number | null =>
    tag?.link_amount == null || tag.link_amount === '' ? null : Number(tag.link_amount)

const linkOf = (transaction: TransactionRecord, role: 'from' | 'to' | 'fee'): TransactionTagRef | null =>
    transaction.tags?.find((tag) => tag.link_role === role) ?? null

const transferSide = (transaction: TransactionRecord, side: 'from' | 'to'): number | null => {
    const id = side === 'from' ? transaction.transfer_from_tag_id : transaction.transfer_to_tag_id
    if (id != null) return id
    return linkOf(transaction, side)?.id ?? null
}

/** What left the 'from' account of a transfer (sent + fee). Mirrors splits.js transferDebited. */
export const transferDebited = (transaction: TransactionRecord): number => {
    const linked = linkAmount(linkOf(transaction, 'from'))
    if (linked != null) return linked
    const sent = Math.abs(Number(transaction.amount) || 0)
    return transaction.transfer_fee != null ? money(sent + Number(transaction.transfer_fee)) : sent
}

/** What arrived on the 'to' account of a transfer. Mirrors splits.js transferReceived. */
export const transferReceived = (transaction: TransactionRecord): number => {
    const linked = linkAmount(linkOf(transaction, 'to'))
    if (linked != null) return linked
    if (transaction.transfer_received_amount != null) return Number(transaction.transfer_received_amount)
    return Math.abs(Number(transaction.amount) || 0)
}

/** The fee's category tag on a transfer, if any. */
export const feeTagId = (transaction: TransactionRecord): number | null => {
    if (!isTransfer(transaction)) return null
    return linkOf(transaction, 'fee')?.id ?? transaction.transfer_fee_tag_id ?? null
}

/** A categorised transfer fee (positive): spending of that category. 0 when the fee has no category. */
export const feeShare = (transaction: TransactionRecord): number => {
    if (!isTransfer(transaction)) return 0
    const linked = linkAmount(linkOf(transaction, 'fee'))
    if (linked != null) return linked
    return transaction.transfer_fee_tag_id != null ? Math.max(0, Number(transaction.transfer_fee) || 0) : 0
}

/**
 * Signed contribution of a row to a tag set (a tag with its sub-tags): the whole amount when a matching
 * tag has no part of its own (an unsplit row, an account), otherwise the matching split parts (at most the
 * whole amount). A transfer contributes only its categorised fee (as an expense). Mirrors splits.js tagShare.
 */
export const tagShare = (transaction: TransactionRecord, ids: Set<number>): number => {
    if (isTransfer(transaction)) {
        const fee = feeTagId(transaction)
        return fee != null && ids.has(fee) ? -feeShare(transaction) : 0
    }

    const amount = Number(transaction.amount) || 0
    let sum = 0
    let matched = false

    for (const tag of transaction.tags ?? []) {
        // A fee link never sits on a standard row; transfer sides never count here.
        if (!ids.has(tag.id) || (tag.link_role != null && tag.link_role !== 'fee')) continue
        matched = true
        const part = linkAmount(tag)
        if (part == null) return amount
        sum += part
    }

    if (!matched) return 0

    return money(Math.min(Math.abs(amount), sum) * Math.sign(amount))
}

/** Whether a standard row splits its amount across category tags. */
export const isSplit = (transaction: TransactionRecord): boolean =>
    !isTransfer(transaction) &&
    ((transaction.splits?.length ?? 0) > 0 ||
        (transaction.tags ?? []).some((tag) => tag.link_role == null && tag.link_amount != null))

const isAccount = (tag: TagRecord): boolean => (tag.role ? tag.role === 'account' : Boolean(tag.calc_balance))

export type TagBalanceRow = {
    id: number
    parent_id: number | null
    title: string
    emoji: string | null
    /** All time only (null for a period): the money on the account before its first transaction. */
    initial_balance: number | null
    income: number
    expense: number
    transfers_in: number
    transfers_out: number
    /** The balance: initial_balance + income + expense + transfers_in - transfers_out. */
    net: number
    transactions: number
}

export type FlowTotals = {
    income: number
    expense: number
    net: number
    transactions: number
}

export type PeriodBounds = {
    from: string
    to: string
    label: string
    preset: PeriodPreset | null
    previousFrom: string
    previousTo: string
}

const YMD = /^\d{4}-\d{2}-\d{2}/

export const money = (value: number): number => Math.round(value * 100) / 100

export const transactionDay = (at: unknown): string => {
    if (typeof at === 'string' && YMD.test(at)) return at.slice(0, 10)
    if (at instanceof Date && !Number.isNaN(at.getTime())) return at.toISOString().slice(0, 10)

    return ''
}

const parseYmd = (value: string): Date => {
    const parts = value.split('-').map(Number)
    const year = parts[0] ?? 0
    const month = parts[1] ?? 1
    const day = parts[2] ?? 1

    return new Date(Date.UTC(year, month - 1, day))
}

const formatYmd = (date: Date): string => date.toISOString().slice(0, 10)

const addDays = (date: Date, days: number): Date => {
    const next = new Date(date)
    next.setUTCDate(next.getUTCDate() + days)

    return next
}

const startOfWeek = (date: Date): Date => {
    // ISO / Carbon default: Monday.
    const day = date.getUTCDay()
    const fromMonday = day === 0 ? 6 : day - 1

    return addDays(date, -fromMonday)
}

const startOfMonth = (date: Date): Date => new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth(), 1))

const endOfMonth = (date: Date): Date => new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth() + 1, 0))

const startOfQuarter = (date: Date): Date => {
    const month = Math.floor(date.getUTCMonth() / 3) * 3

    return new Date(Date.UTC(date.getUTCFullYear(), month, 1))
}

const endOfQuarter = (date: Date): Date => {
    const month = Math.floor(date.getUTCMonth() / 3) * 3

    return new Date(Date.UTC(date.getUTCFullYear(), month + 3, 0))
}

const startOfYear = (date: Date): Date => new Date(Date.UTC(date.getUTCFullYear(), 0, 1))

const endOfYear = (date: Date): Date => new Date(Date.UTC(date.getUTCFullYear(), 11, 31))

const monthLabel = (date: Date): string =>
    date.toLocaleDateString('en-US', { month: 'long', year: 'numeric', timeZone: 'UTC' })

const quarterLabel = (date: Date): string => `Q${Math.floor(date.getUTCMonth() / 3) + 1} ${date.getUTCFullYear()}`

export const todayInTimeZone = (timeZone: string, now = new Date()): string => {
    try {
        return new Intl.DateTimeFormat('en-CA', {
            timeZone,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
        }).format(now)
    } catch {
        return new Intl.DateTimeFormat('en-CA', {
            timeZone: 'UTC',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
        }).format(now)
    }
}

export const resolvePeriod = (
    todayYmd: string,
    args: { period?: PeriodPreset | string; from?: string; to?: string },
    defaultPreset: PeriodPreset = 'this_month',
): PeriodBounds => {
    if ((args.from && YMD.test(args.from)) || (args.to && YMD.test(args.to))) {
        const today = parseYmd(todayYmd)
        let from = args.from && YMD.test(args.from) ? parseYmd(args.from.slice(0, 10)) : startOfMonth(today)
        let to = args.to && YMD.test(args.to) ? parseYmd(args.to.slice(0, 10)) : today
        if (from > to) [from, to] = [to, from]
        const days = Math.round((to.getTime() - from.getTime()) / 86_400_000) + 1
        const previousTo = addDays(from, -1)
        const previousFrom = addDays(previousTo, -(days - 1))

        return {
            from: formatYmd(from),
            to: formatYmd(to),
            label: 'Custom period',
            preset: null,
            previousFrom: formatYmd(previousFrom),
            previousTo: formatYmd(previousTo),
        }
    }

    const today = parseYmd(todayYmd)
    const preset = (PERIOD_PRESETS as readonly string[]).includes(args.period ?? '')
        ? (args.period as PeriodPreset)
        : defaultPreset

    const of = (from: Date, to: Date, label: string, previousFrom: Date, previousTo: Date): PeriodBounds => ({
        from: formatYmd(from),
        to: formatYmd(to),
        label,
        preset,
        previousFrom: formatYmd(previousFrom),
        previousTo: formatYmd(previousTo),
    })

    switch (preset) {
        case 'this_week': {
            const start = startOfWeek(today)
            const prev = addDays(start, -7)

            return of(start, today, 'This week', prev, addDays(prev, 6))
        }
        case 'last_week': {
            const start = addDays(startOfWeek(today), -7)
            const prev = addDays(start, -7)

            return of(start, addDays(start, 6), 'Last week', prev, addDays(prev, 6))
        }
        case 'this_month': {
            const start = startOfMonth(today)
            const prev = startOfMonth(addDays(start, -1))

            return of(start, today, `This month (${monthLabel(start)})`, prev, endOfMonth(prev))
        }
        case 'last_month': {
            const start = startOfMonth(addDays(startOfMonth(today), -1))
            const prev = startOfMonth(addDays(start, -1))

            return of(start, endOfMonth(start), `Last month (${monthLabel(start)})`, prev, endOfMonth(prev))
        }
        case 'last_7_days':
            return of(addDays(today, -6), today, 'Last 7 days', addDays(today, -13), addDays(today, -7))
        case 'last_30_days':
            return of(addDays(today, -29), today, 'Last 30 days', addDays(today, -59), addDays(today, -30))
        case 'this_quarter': {
            const start = startOfQuarter(today)
            const prev = startOfQuarter(addDays(start, -1))

            return of(start, today, `This quarter (${quarterLabel(start)})`, prev, endOfQuarter(prev))
        }
        case 'last_quarter': {
            const start = startOfQuarter(addDays(startOfQuarter(today), -1))
            const prev = startOfQuarter(addDays(start, -1))

            return of(start, endOfQuarter(start), `Last quarter (${quarterLabel(start)})`, prev, endOfQuarter(prev))
        }
        case 'this_year': {
            const start = startOfYear(today)
            const prev = startOfYear(addDays(start, -1))

            return of(start, today, `This year (${start.getUTCFullYear()})`, prev, endOfYear(prev))
        }
        case 'last_year': {
            const start = startOfYear(addDays(startOfYear(today), -1))
            const prev = startOfYear(addDays(start, -1))

            return of(start, endOfYear(start), `Last year (${start.getUTCFullYear()})`, prev, endOfYear(prev))
        }
    }
}

export const descendantIds = (tags: TagRecord[], rootId: number): Set<number> => {
    const ids = new Set([rootId])
    let grew = true

    while (grew) {
        grew = false
        for (const tag of tags) {
            if (tag.parent_id != null && ids.has(tag.parent_id) && !ids.has(tag.id)) {
                ids.add(tag.id)
                grew = true
            }
        }
    }

    return ids
}

export const expandTagIds = (tags: TagRecord[], ids: number[]): Set<number> => {
    const out = new Set<number>()
    for (const id of ids) for (const descendant of descendantIds(tags, id)) out.add(descendant)

    return out
}

export const activeTagTree = (tags: TagRecord[]): TagRecord[] => {
    const live = tags.filter((tag) => !tag.archived_at)
    const walk = (parentId: number | null): TagRecord[] => {
        const children = live.filter((tag) => tag.parent_id === parentId).sort((a, b) => a.title.localeCompare(b.title))
        const rows: TagRecord[] = []
        for (const child of children) {
            rows.push(child, ...walk(child.id))
        }

        return rows
    }

    return walk(null)
}

export const resolveTypeId = (
    types: { id: number; name: string }[],
    type: string | number | undefined,
): number | undefined => {
    if (type == null || type === '') return undefined
    if (typeof type === 'number' || /^\d+$/.test(String(type))) {
        const id = Number(type)
        if (types.some((item) => item.id === id)) return id
        throw new Error(`Unknown transaction type id ${id}. Use list_transaction_types.`)
    }
    const needle = String(type).trim().toLowerCase()
    const matches = types.filter((item) => item.name.toLowerCase() === needle)
    if (matches.length === 1) return matches[0]?.id
    if (matches.length > 1) {
        throw new Error(`Several transaction types are named "${type}". Pass the id from list_transaction_types.`)
    }
    throw new Error(`Unknown transaction type "${type}". Use list_transaction_types.`)
}

export const filterTransactions = (
    transactions: TransactionRecord[],
    opts: { from?: string; to?: string; typeId?: number; tagIds?: number[]; tags?: TagRecord[] } = {},
): TransactionRecord[] => {
    const selected = opts.tagIds?.length ? expandTagIds(opts.tags ?? [], opts.tagIds) : null

    return transactions.filter((transaction) => {
        const day = transactionDay(transaction.at)
        if (opts.from && day < opts.from) return false
        if (opts.to && day > opts.to) return false
        if (opts.typeId != null && transaction.transaction_type_id !== opts.typeId) return false
        if (selected) {
            const tagList = transaction.tags ?? []
            if (!tagList.some((tag) => selected.has(tag.id))) return false
        }

        return true
    })
}

export const flowTotals = (transactions: TransactionRecord[]): FlowTotals => {
    let income = 0
    let expense = 0
    let count = 0
    for (const transaction of transactions) {
        // Transfers only move money between accounts; a fee with a category is spending of that category
        // (frontend withoutTransfers + feeRows), counted as one more expense row.
        if (isTransfer(transaction)) {
            const fee = feeShare(transaction)
            if (fee > 0) {
                expense -= fee
                count += 1
            }
            continue
        }
        count += 1
        if (transaction.amount > 0) income += transaction.amount
        else expense += transaction.amount
    }

    return {
        income: money(income),
        expense: money(expense),
        net: money(income + expense),
        transactions: count,
    }
}

// Same rules as the Analytics "Balances Per Tag" card: account tags only, a parent includes its
// children, each transaction is counted once per row. Transfers out of the subtree subtract, into it
// add (both ends inside cancel); initial_balance counts for all time only (includeInitial). Transfers move
// sent + fee out and received_amount in; a split row adds only the account's share (frontend balanceDelta).
export const computeTagBalances = (
    tags: TagRecord[],
    transactions: TransactionRecord[],
    opts: { tagIds?: number[]; includeInitial?: boolean } = {},
): TagBalanceRow[] => {
    const grouped = new Map<number, TransactionRecord[]>()
    for (const transaction of transactions) {
        for (const tag of transaction.tags ?? []) {
            const list = grouped.get(tag.id) ?? []
            list.push(transaction)
            grouped.set(tag.id, list)
        }
    }

    const wanted = opts.tagIds?.length ? new Set(opts.tagIds) : null
    const rows: TagBalanceRow[] = []

    for (const tag of activeTagTree(tags)) {
        if (!isAccount(tag)) continue
        if (wanted && !wanted.has(tag.id)) continue

        const seen = new Set<number>()
        let income = 0
        let expense = 0
        let transfersIn = 0
        let transfersOut = 0
        const subtree = descendantIds(tags, tag.id)

        for (const id of subtree) {
            for (const transaction of grouped.get(id) ?? []) {
                if (seen.has(transaction.id)) continue
                seen.add(transaction.id)
                // Same as frontend balanceDelta: a split row adds only its parts of these tags, a transfer
                // out subtracts what left (sent + fee), a transfer in adds what arrived; a categorised fee
                // whose category sits in the subtree is an expense of it.
                if (isTransfer(transaction)) {
                    const from = transferSide(transaction, 'from')
                    const to = transferSide(transaction, 'to')
                    if (from != null && subtree.has(from)) transfersOut += transferDebited(transaction)
                    if (to != null && subtree.has(to)) transfersIn += transferReceived(transaction)
                    expense += tagShare(transaction, subtree)
                } else {
                    const share = tagShare(transaction, subtree)
                    if (share > 0) income += share
                    else expense += share
                }
            }
        }

        let initial: number | null = null
        if (opts.includeInitial) {
            initial = 0
            for (const id of subtree) initial += Number(tags.find((item) => item.id === id)?.initial_balance) || 0
        }

        rows.push({
            id: tag.id,
            parent_id: tag.parent_id,
            title: tag.title,
            emoji: tag.emoji ?? null,
            initial_balance: initial === null ? null : money(initial),
            income: money(income),
            expense: money(expense),
            transfers_in: money(transfersIn),
            transfers_out: money(transfersOut),
            net: money((initial ?? 0) + income + expense + transfersIn - transfersOut),
            transactions: seen.size,
        })
    }

    return rows
}

// Per-category breakdown, same rules as the Analytics "Top spending tags" card and the Tags tab:
// categories only (account tags and their descendants are wallets, not categories), a parent includes its
// children (a row counts once per tag even with several children), a split row counts each tag's part only,
// and a categorised transfer fee counts as spending of its category.
export type TagBreakdownRow = {
    id: number
    parent_id: number | null
    title: string
    emoji: string | null
    /** Signed parts of this tag (with its sub-tags): income positive, expenses negative. */
    income: number
    expense: number
    net: number
    /** Rows that contributed to this tag (a categorised transfer fee counts as one). */
    transactions: number
}

const accountSubtreeIds = (tags: TagRecord[]): Set<number> => {
    const out = new Set<number>()
    for (const tag of tags) {
        if (!isAccount(tag)) continue
        for (const id of descendantIds(tags, tag.id)) out.add(id)
    }
    return out
}

export const computeTagBreakdown = (
    tags: TagRecord[],
    transactions: TransactionRecord[],
    opts: { tagIds?: number[]; level?: 'top' | 'all'; flow?: 'expense' | 'income' | 'all' } = {},
): { rows: TagBreakdownRow[]; untagged: { expense: number; income: number; transactions: number } } => {
    const accounts = accountSubtreeIds(tags)
    const level = opts.level ?? 'top'
    const flow = opts.flow ?? 'expense'
    const wanted = opts.tagIds?.length ? new Set(opts.tagIds) : null

    const candidates = activeTagTree(tags).filter((tag) => !accounts.has(tag.id))
    const rows: TagBreakdownRow[] = []
    const untagged = { expense: 0, income: 0, transactions: 0 }

    // Fee rows behave like standard expenses tagged with the fee's category.
    const effective = transactions.flatMap((transaction) => {
        if (!isTransfer(transaction)) return [transaction]
        const fee = feeShare(transaction)
        const tag = feeTagId(transaction)
        if (!(fee > 0) || tag == null) return []
        return [
            {
                ...transaction,
                kind: 'standard' as const,
                amount: -fee,
                tags: [{ id: tag, link_role: null, link_amount: fee }],
            },
        ]
    })

    for (const transaction of effective) {
        const categoryTags = (transaction.tags ?? []).filter(
            (tag) => !accounts.has(tag.id) && (tag.link_role == null || tag.link_role === 'fee'),
        )
        if (categoryTags.length === 0) {
            if (transaction.amount < 0) untagged.expense += transaction.amount
            else untagged.income += transaction.amount
            untagged.transactions += 1
        }
    }

    for (const tag of candidates) {
        if (level === 'top' && tag.parent_id != null && !accounts.has(tag.parent_id)) continue
        if (wanted && !wanted.has(tag.id)) continue

        const ids = new Set([...descendantIds(tags, tag.id)].filter((id) => !accounts.has(id)))
        let income = 0
        let expense = 0
        let count = 0

        for (const transaction of effective) {
            const share = tagShare(transaction, ids)
            if (share === 0) continue
            if (share > 0) {
                if (flow === 'expense') continue
                income += share
            } else {
                if (flow === 'income') continue
                expense += share
            }
            count += 1
        }

        rows.push({
            id: tag.id,
            parent_id: tag.parent_id,
            title: tag.title,
            emoji: tag.emoji ?? null,
            income: money(income),
            expense: money(expense),
            net: money(income + expense),
            transactions: count,
        })
    }

    const key = flow === 'income' ? (row: TagBreakdownRow) => -row.income : (row: TagBreakdownRow) => row.expense
    rows.sort((a, b) => key(a) - key(b))

    return {
        rows: rows.filter((row) => row.transactions > 0 || wanted != null),
        untagged: {
            expense: money(untagged.expense),
            income: money(untagged.income),
            transactions: untagged.transactions,
        },
    }
}
