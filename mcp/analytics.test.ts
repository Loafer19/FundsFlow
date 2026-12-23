import { describe, expect, test } from 'bun:test'
import {
    computeTagBalances,
    computeTagBreakdown,
    feeShare,
    filterTransactions,
    flowTotals,
    isSplit,
    resolvePeriod,
    type TagRecord,
    type TransactionRecord,
    tagShare,
    transactionDay,
    transferDebited,
    transferReceived,
} from './analytics.ts'

test('transactionDay keeps the wall-clock date prefix', () => {
    expect(transactionDay('2026-11-15T21:00:00.000000Z')).toBe('2026-11-15')
    expect(transactionDay('2026-11-15')).toBe('2026-11-15')
})

test('resolvePeriod presets from a Wednesday in November', () => {
    const today = '2026-11-25'
    expect(resolvePeriod(today, { period: 'this_week' })).toMatchObject({ from: '2026-11-23', to: '2026-11-25' })
    expect(resolvePeriod(today, { period: 'this_month' })).toMatchObject({
        from: '2026-11-01',
        to: '2026-11-25',
        previousFrom: '2026-10-01',
        previousTo: '2026-10-31',
    })
    expect(resolvePeriod(today, { from: '2026-11-10', to: '2026-11-12' })).toMatchObject({
        previousFrom: '2026-11-07',
        previousTo: '2026-11-09',
        preset: null,
    })
})

// Tags: 1 Food > 2 Cafe; 10 Mono, 11 Cash (accounts under 12 "Accounts"); 20 Fees; 30 Fuel
const tags: TagRecord[] = [
    { id: 1, parent_id: null, title: 'Food', role: 'category' },
    { id: 2, parent_id: 1, title: 'Cafe', role: 'category' },
    { id: 12, parent_id: null, title: 'Accounts', role: 'account' },
    { id: 10, parent_id: 12, title: 'Mono', role: 'account', initial_balance: 1000 },
    { id: 11, parent_id: 12, title: 'Cash', role: 'account', initial_balance: 100 },
    { id: 20, parent_id: null, title: 'Fees', role: 'category' },
    { id: 30, parent_id: null, title: 'Fuel', role: 'category' },
    { id: 40, parent_id: null, title: 'Old', role: 'category', archived_at: '2026-01-01' },
]

const split: TransactionRecord = {
    id: 100,
    at: '2026-11-02',
    amount: -100,
    splits: [
        { tag_id: 1, amount: 60 },
        { tag_id: 30, amount: 30 },
    ],
    tags: [
        { id: 1, link_role: null, link_amount: 60 },
        { id: 30, link_role: null, link_amount: 30 },
        { id: 10, role: 'account', link_role: null, link_amount: null },
    ],
}

const feeTransfer: TransactionRecord = {
    id: 101,
    at: '2026-11-03',
    amount: 200,
    kind: 'transfer',
    transfer_from_tag_id: 10,
    transfer_to_tag_id: 11,
    transfer_fee: 5,
    transfer_received_amount: 200,
    transfer_fee_tag_id: 20,
    tags: [
        { id: 10, link_role: 'from', link_amount: 205 },
        { id: 11, link_role: 'to', link_amount: 200 },
        { id: 20, link_role: 'fee', link_amount: 5 },
    ],
}

const fxTransfer: TransactionRecord = {
    id: 102,
    at: '2026-11-04',
    amount: 100,
    kind: 'transfer',
    transfer_from_tag_id: 11,
    transfer_to_tag_id: 10,
    transfer_fee: 0,
    transfer_received_amount: 4200,
    transfer_fee_tag_id: null,
    tags: [
        { id: 11, link_role: 'from', link_amount: 100 },
        { id: 10, link_role: 'to', link_amount: 4200 },
    ],
}

const plainTransfer: TransactionRecord = {
    id: 103,
    at: '2026-11-05',
    amount: 50,
    kind: 'transfer',
    transfer_from_tag_id: 10,
    transfer_to_tag_id: 11,
    tags: [
        { id: 10, link_role: 'from', link_amount: null },
        { id: 11, link_role: 'to', link_amount: null },
    ],
}

const uncategorisedFee: TransactionRecord = {
    id: 104,
    at: '2026-11-06',
    amount: 80,
    kind: 'transfer',
    transfer_from_tag_id: 10,
    transfer_to_tag_id: 11,
    transfer_fee: 3,
    tags: [
        { id: 10, link_role: 'from', link_amount: 83 },
        { id: 11, link_role: 'to', link_amount: 80 },
    ],
}

const salary: TransactionRecord = {
    id: 105,
    at: '2026-11-07',
    amount: 500,
    tags: [{ id: 10, role: 'account', link_role: null }],
}
const cafe: TransactionRecord = {
    id: 106,
    at: '2026-11-08',
    amount: -40,
    note: 'Latte',
    tags: [{ id: 2, title: 'Cafe' }],
}

function byId<T extends { id: number }>(rows: T[], id: number): T {
    const row = rows.find((item) => item.id === id)
    if (!row) throw new Error('Missing row ' + id)
    return row
}

describe('transfer link amounts', () => {
    test('debited = sent + fee, received from the to link', () => {
        expect(transferDebited(feeTransfer)).toBe(205)
        expect(transferReceived(feeTransfer)).toBe(200)
        expect(transferDebited(fxTransfer)).toBe(100)
        expect(transferReceived(fxTransfer)).toBe(4200)
        expect(transferDebited(plainTransfer)).toBe(50)
        expect(transferReceived(plainTransfer)).toBe(50)
    })

    test('falls back to transfer_* fields when link amounts are missing', () => {
        const row: TransactionRecord = { ...feeTransfer, tags: [] }
        expect(transferDebited(row)).toBe(205)
        expect(feeShare(row)).toBe(5)
        expect(transferReceived({ ...fxTransfer, tags: [] })).toBe(4200)
    })

    test('feeShare only counts categorised fees', () => {
        expect(feeShare(feeTransfer)).toBe(5)
        expect(feeShare(uncategorisedFee)).toBe(0)
        expect(feeShare(split)).toBe(0)
    })
})

describe('flowTotals', () => {
    test('adds categorised transfer fees as expenses, skips other transfers', () => {
        expect(flowTotals([split, feeTransfer, fxTransfer, plainTransfer, uncategorisedFee, salary, cafe])).toEqual({
            income: 500,
            expense: -145,
            net: 355,
            transactions: 4,
        })
    })

    test('filterTransactions and flowTotals honour the range and type', () => {
        const transactions: TransactionRecord[] = [
            { id: 1, at: '2026-10-31', amount: -3, transaction_type_id: 1, tags: [{ id: 1 }] },
            { id: 2, at: '2026-11-01', amount: -7, transaction_type_id: 1, tags: [{ id: 1 }] },
            { id: 3, at: '2026-11-02', amount: 20, transaction_type_id: 2, tags: [{ id: 1 }] },
            { id: 4, at: '2026-11-02', amount: -4, transaction_type_id: 1, tags: [{ id: 9 }] },
        ]
        const inMonth = filterTransactions(transactions, { from: '2026-11-01', to: '2026-11-30' })
        expect(inMonth.map((t) => t.id)).toEqual([2, 3, 4])
        expect(flowTotals(inMonth)).toEqual({ income: 20, expense: -11, net: 9, transactions: 3 })
        const typed = filterTransactions(transactions, { from: '2026-11-01', to: '2026-11-30', typeId: 1 })
        expect(typed.map((t) => t.id)).toEqual([2, 4])
    })
})

describe('tagShare and splits', () => {
    test('split row: a category gets its part, an account the whole amount', () => {
        expect(isSplit(split)).toBe(true)
        expect(tagShare(split, new Set([1, 2]))).toBe(-60)
        expect(tagShare(split, new Set([30]))).toBe(-30)
        expect(tagShare(split, new Set([10]))).toBe(-100)
        expect(tagShare(split, new Set([20]))).toBe(0)
    })

    test('unsplit row counts the whole amount for each tag', () => {
        expect(tagShare(cafe, new Set([1, 2]))).toBe(-40)
        expect(isSplit(cafe)).toBe(false)
    })

    test('transfer contributes only its categorised fee', () => {
        expect(tagShare(feeTransfer, new Set([20]))).toBe(-5)
        expect(tagShare(feeTransfer, new Set([10]))).toBe(0)
    })
})

describe('computeTagBalances', () => {
    test('legacy: includes children once and splits income/expense', () => {
        const legacy: TagRecord[] = [
            { id: 1, parent_id: null, title: 'Food', emoji: '🍔', calc_balance: true },
            { id: 2, parent_id: 1, title: 'Cafe', emoji: '☕', calc_balance: true },
            { id: 3, parent_id: null, title: 'Hidden', emoji: '🙈', calc_balance: false },
            { id: 4, parent_id: null, title: 'Archived', emoji: '📦', calc_balance: true, archived_at: '2026-01-01' },
        ]
        const transactions: TransactionRecord[] = [
            { id: 10, at: '2026-11-02', amount: -40, tags: [{ id: 1 }, { id: 2 }] },
            { id: 11, at: '2026-11-03', amount: -10, tags: [{ id: 2 }] },
            { id: 12, at: '2026-11-04', amount: 25, tags: [{ id: 1 }] },
            { id: 13, at: '2026-11-04', amount: -5, tags: [{ id: 3 }] },
            { id: 14, at: '2026-11-05', amount: -8, tags: [{ id: 4 }] },
        ]
        const rows = computeTagBalances(legacy, transactions)
        expect(rows.map((row) => row.title)).toEqual(['Food', 'Cafe'])
        expect(rows[0]).toMatchObject({ income: 25, expense: -50, net: -25, transactions: 3 })
        expect(rows[1]).toMatchObject({ income: 0, expense: -50, net: -50, transactions: 2 })
    })

    test('fees, exchange and splits on account balances', () => {
        const rows = computeTagBalances(
            tags,
            [split, feeTransfer, fxTransfer, plainTransfer, uncategorisedFee, salary, cafe],
            { includeInitial: true },
        )
        const mono = byId(rows, 10)
        const cash = byId(rows, 11)
        // Mono: +500 salary, -100 split (account gets whole amount), out 205 (fee) + 50 + 83 (uncategorised fee), in 4200 (exchange)
        expect(mono).toMatchObject({
            income: 500,
            expense: -100,
            transfers_out: 338,
            transfers_in: 4200,
            initial_balance: 1000,
        })
        expect(mono.net).toBe(1000 + 500 - 100 - 338 + 4200)
        // Cash: in 200 + 50 + 80, out 100
        expect(cash).toMatchObject({ transfers_in: 330, transfers_out: 100, initial_balance: 100 })
        expect(cash.net).toBe(100 + 330 - 100)
    })

    test('a parent holding both accounts keeps only fee / exchange differences', () => {
        const rows = computeTagBalances(tags, [feeTransfer, fxTransfer], { includeInitial: true })
        const parent = byId(rows, 12)
        // fee 5 leaves, exchange: 100 out, 4200 in
        expect(parent.net).toBe(1100 - 5 - 100 + 4200)
    })

    test('period scope drops the initial balance', () => {
        const rows = computeTagBalances(tags, [salary], { includeInitial: false })
        expect(rows.find((row) => row.id === 10)).toMatchObject({ initial_balance: null, net: 500 })
    })
})

describe('computeTagBreakdown', () => {
    const rows = [split, feeTransfer, fxTransfer, plainTransfer, uncategorisedFee, salary, cafe]

    test('top-level categories with split parts, child tags and categorised fees', () => {
        const result = computeTagBreakdown(tags, rows)
        expect(result.rows.map((row) => [row.title, row.expense])).toEqual([
            ['Food', -100],
            ['Fuel', -30],
            ['Fees', -5],
        ])
        // Food = split part 60 + cafe 40 (child)
        expect(result.rows[0]).toMatchObject({ transactions: 2 })
        // salary is tagged with an account only, so category-wise it is untagged
        expect(result.untagged).toEqual({ expense: 0, income: 500, transactions: 1 })
    })

    test('level all lists sub-tags; accounts never appear', () => {
        const result = computeTagBreakdown(tags, rows, { level: 'all' })
        const titles = result.rows.map((row) => row.title)
        expect(titles).toContain('Cafe')
        expect(titles).not.toContain('Mono')
        expect(titles).not.toContain('Accounts')
        expect(titles).not.toContain('Old')
        expect(result.rows.find((row) => row.title === 'Cafe')).toMatchObject({ expense: -40 })
    })

    test('income flow and untagged rows', () => {
        const income: TransactionRecord = { id: 200, at: '2026-11-09', amount: 70, tags: [{ id: 30 }] }
        const untagged: TransactionRecord = { id: 201, at: '2026-11-09', amount: -9, tags: [] }
        const result = computeTagBreakdown(tags, [income, untagged, salary], { flow: 'income' })
        expect(result.rows).toEqual([expect.objectContaining({ title: 'Fuel', income: 70 })])
        // salary is tagged with an account only → untagged category-wise
        expect(result.untagged).toMatchObject({ income: 500, expense: -9, transactions: 2 })
    })
})
