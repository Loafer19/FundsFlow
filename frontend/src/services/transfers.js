// Transfers between account tags: one transaction (kind 'transfer', amount > 0) whose two tags carry
// link_role 'from' / 'to'. A transfer is neither income nor an expense, so totals, charts, limits and
// goals skip it; it only moves money between account balances.

export const isTransfer = (row) => row?.kind === 'transfer'

/** Income and expenses only. */
export const withoutTransfers = (rows) => (rows ?? []).filter((row) => !isTransfer(row))

const sideTag = (row, side) => {
    const id = side === 'from' ? row?.transfer_from_tag_id : row?.transfer_to_tag_id
    const tags = row?.tags ?? []

    return tags.find((tag) => tag.id === id) ?? tags.find((tag) => tag.link_role === side) ?? null
}

/** { from, to } tag objects of a transfer (or a recurring transfer). */
export const transferSides = (row) => ({ from: sideTag(row, 'from'), to: sideTag(row, 'to') })

const tagLabel = (tag) => (tag ? [tag.emoji, tag.title].filter(Boolean).join(' ') : '?')

/** "💳 Mono Black → 💵 Cash" */
export const transferLabel = (row) => {
    const { from, to } = transferSides(row)

    return tagLabel(from) + ' → ' + tagLabel(to)
}

/**
 * Change of an account (the tag plus its descendants, ids) from these rows: standard transactions
 * add their signed amount, a transfer out subtracts, a transfer in adds. A transfer between two
 * accounts under the same parent cancels out for that parent. Each row counts once.
 */
export const balanceDelta = (rows, ids) => {
    let sum = 0

    for (const row of rows ?? []) {
        const amount = Number(row.amount) || 0

        if (isTransfer(row)) {
            const { from, to } = transferSides(row)
            if (from && ids.has(from.id)) sum -= amount
            if (to && ids.has(to.id)) sum += amount
            continue
        }

        if ((row.tags ?? []).some((tag) => ids.has(tag.id))) sum += amount
    }

    return sum
}
