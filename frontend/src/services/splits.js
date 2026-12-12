// Per-tag amounts on a transaction's tag links (tag.link_amount). One convention, mirrored by the backend
// (App\Support\TagSplits): link amounts are always POSITIVE; the direction comes from the row.
// - Category split (standard row): each category tag carries its part, together at most |amount|; the rest is
//   unassigned. Without a split every link amount is null and the whole amount counts for each tag.
// - Transfer: with a fee or an exchange, the 'from' link holds what left the account (sent + fee) and the 'to'
//   link what arrived; the row amount is what was sent. A fee with a category adds that tag (link_role 'fee',
//   link_amount = fee): the fee then counts as an expense of the category.

const isTransferRow = (row) => row?.kind === 'transfer'
const amountOf = (tag) => (tag?.link_amount == null ? null : Number(tag.link_amount))
const linkOf = (row, role) => (row?.tags ?? []).find((tag) => tag.link_role === role) ?? null
const round2 = (value) => Math.round(value * 100) / 100

/** [{ tag, amount }] of a split standard row; [] when it is not split. */
export const splitParts = (row) =>
    isTransferRow(row)
        ? []
        : (row?.tags ?? [])
              .filter((tag) => tag.link_role == null && tag.link_amount != null)
              .map((tag) => ({ tag, amount: Number(tag.link_amount) }))

export const isSplit = (row) => splitParts(row).length > 0

/** The part of a split row on this tag (positive), or null. */
export const splitAmountOf = (row, tag) => (tag?.link_role == null && !isTransferRow(row) ? amountOf(tag) : null)

/** What left the 'from' account of a transfer (sent + fee). */
export const transferDebited = (row) => amountOf(linkOf(row, 'from')) ?? Math.abs(Number(row?.amount) || 0)

/** What arrived on the 'to' account of a transfer. */
export const transferReceived = (row) => amountOf(linkOf(row, 'to')) ?? Math.abs(Number(row?.amount) || 0)

/** Fee of a transfer (paid on top of the amount sent), 0 without one. */
export const transferFee = (row) =>
    isTransferRow(row) ? Math.max(0, round2(transferDebited(row) - Math.abs(Number(row.amount) || 0))) : 0

/** The fee's category tag on a transfer, if any. */
export const feeTag = (row) => (isTransferRow(row) ? linkOf(row, 'fee') : null)

/** A categorised transfer fee (positive): spending of that category. 0 when the fee has no category. */
export const feeShare = (row) => amountOf(feeTag(row)) ?? 0

/**
 * Signed contribution of a row to a tag set (a tag with its sub-tags, as a Set of ids): the whole amount when a
 * matching tag has no part of its own (an unsplit row, an account), otherwise the matching parts (at most the
 * whole amount). A transfer contributes only its categorised fee (as an expense). 0 when nothing matches.
 */
export const tagShare = (row, ids) => {
    if (isTransferRow(row)) {
        const tag = feeTag(row)
        return tag && ids.has(tag.id) ? -(amountOf(tag) ?? 0) : 0
    }

    const amount = Number(row?.amount) || 0
    let sum = 0
    let matched = false

    for (const tag of row?.tags ?? []) {
        // A fee row (feeRows) carries its category with link_role 'fee'; transfer sides never count here.
        if (!ids.has(tag.id) || (tag.link_role != null && tag.link_role !== 'fee')) continue
        matched = true
        const part = amountOf(tag)
        if (part == null) return amount
        sum += part
    }

    if (!matched) return 0

    return round2(Math.min(Math.abs(amount), sum) * Math.sign(amount))
}

/** Form helper: |amount| minus the parts entered for these tags (negative when over). */
export const splitRemaining = (parts, tags, total) =>
    round2((Number(total) || 0) - tags.reduce((sum, tag) => sum + (Number(parts?.[tag.id]) || 0), 0))

/** Form check of a split draft: '' when it can be saved. */
export const splitProblem = (parts, tags, total) => {
    if (tags.some((tag) => !(Number(parts?.[tag.id]) > 0))) return 'Enter an amount for every split tag'
    if (splitRemaining(parts, tags, total) < -0.004) return 'The split is more than the amount'
    return ''
}

/**
 * Categorised transfer fees as expense rows (not saved): amount −fee, the fee's category as the only tag, the
 * transfer's date and note. Totals and charts that skip transfers add these, so a fee counts as spending of its
 * category while the transfer itself stays out.
 */
export const feeRows = (rows) => {
    const out = []

    for (const row of rows ?? []) {
        const fee = feeShare(row)
        if (!(fee > 0)) continue
        out.push({
            ...row,
            kind: 'standard',
            amount: -fee,
            tags: [feeTag(row)],
            transaction_type_id: null,
            data: {},
            attachments: [],
            fee_of: row.id,
        })
    }

    return out
}
