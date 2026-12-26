// Transfers between account tags: one transaction (kind 'transfer', amount > 0) whose two tags carry
// link_role 'from' / 'to'. A transfer is neither income nor an expense, so totals, charts, limits and
// goals skip it; it only moves money between account balances. A fee with a category is the exception: it
// counts as an expense of that category (see splits.js for link amounts: fee, exchange, category splits).

import { feeRows, tagShare, transferDebited, transferReceived } from './splits.js'

// Transfer amounts: neutral outline in the theme's text color, readable on light and dark themes
// (badge-neutral turns dark-on-dark in dim / dark / night) and distinct from green income / red expense.
export const TRANSFER_AMOUNT_CLASS = 'border-base-content/45 text-base-content'

export const isTransfer = (row) => row?.kind === 'transfer'

/** Income and expenses only, plus categorised transfer fees as expense rows (feeRows). */
export const withoutTransfers = (rows) => {
    const list = rows ?? []
    const standard = list.filter((row) => !isTransfer(row))
    const fees = feeRows(list)

    return fees.length ? [...standard, ...fees] : standard
}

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
 * add their signed amount (a split row only its parts of these tags), a transfer out subtracts what
 * left (sent + fee), a transfer in adds what arrived. A transfer between two accounts under the same
 * parent leaves only its fee / exchange difference for that parent. Each row counts once.
 */
export const balanceDelta = (rows, ids) => {
    let sum = 0

    for (const row of rows ?? []) {
        if (isTransfer(row)) {
            const { from, to } = transferSides(row)
            if (from && ids.has(from.id)) sum -= transferDebited(row)
            if (to && ids.has(to.id)) sum += transferReceived(row)
            sum += tagShare(row, ids)
            continue
        }

        sum += tagShare(row, ids)
    }

    return sum
}
