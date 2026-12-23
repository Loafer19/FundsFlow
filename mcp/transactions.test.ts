import { describe, expect, test } from 'bun:test'
import type { TagRecord } from './analytics.ts'
import {
    applyListFilters,
    buildCreateBody,
    buildUpdateBody,
    readingsToLog,
    slimBootstrap,
    slimTransaction,
    slimTransactionList,
    validateTransactionInput,
} from './transactions.ts'

const tags: TagRecord[] = [
    { id: 1, parent_id: null, title: 'Food', role: 'category' },
    { id: 2, parent_id: null, title: 'Home', role: 'category' },
    { id: 10, parent_id: null, title: 'Mono', role: 'account' },
    { id: 11, parent_id: null, title: 'Cash', role: 'account' },
    { id: 20, parent_id: null, title: 'Fees', role: 'category' },
]

describe('buildCreateBody', () => {
    test('standard row forwards splits and location', () => {
        expect(
            buildCreateBody({
                amount: -100,
                at: '2026-12-01',
                tags: [1, 2],
                splits: [
                    { tag_id: 1, amount: 60 },
                    { tag_id: 2, amount: 40 },
                ],
                location: { lat: 49.5, lng: 25.6, title: 'Shop' },
            }),
        ).toEqual({
            amount: -100,
            at: '2026-12-01',
            tags: [1, 2],
            splits: [
                { tag_id: 1, amount: 60 },
                { tag_id: 2, amount: 40 },
            ],
            location: { lat: 49.5, lng: 25.6, title: 'Shop' },
        })
    })

    test('transfer forwards fee, received_amount and fee_tag_id, drops tags/type', () => {
        expect(
            buildCreateBody({
                kind: 'transfer',
                amount: -200,
                at: '2026-12-01',
                from_tag_id: 10,
                to_tag_id: 11,
                fee: 5,
                received_amount: 195,
                fee_tag_id: 20,
                tags: [1],
                transaction_type_id: 3,
            }),
        ).toEqual({
            kind: 'transfer',
            amount: 200,
            at: '2026-12-01',
            from_tag_id: 10,
            to_tag_id: 11,
            fee: 5,
            received_amount: 195,
            fee_tag_id: 20,
        })
    })
})

describe('buildUpdateBody', () => {
    test('keeps explicit nulls (clear split / location / fee category) and drops undefined', () => {
        expect(buildUpdateBody({ splits: null, location: null, fee_tag_id: null, note: undefined })).toEqual({
            splits: null,
            location: null,
            fee_tag_id: null,
        })
    })

    test('transfer amount becomes positive; empty update refused', () => {
        expect(buildUpdateBody({ kind: 'transfer', amount: -50, fee: 2 })).toEqual({
            kind: 'transfer',
            amount: 50,
            fee: 2,
        })
        expect(() => buildUpdateBody({})).toThrow('Nothing to update')
    })
})

describe('validateTransactionInput', () => {
    test('valid split passes', () => {
        expect(() =>
            validateTransactionInput(
                {
                    amount: -100,
                    tags: [1, 2, 10],
                    splits: [
                        { tag_id: 1, amount: 60 },
                        { tag_id: 2, amount: 40 },
                    ],
                },
                'create',
                tags,
            ),
        ).not.toThrow()
    })

    test('split needs two categories, every category part, and no more than the amount', () => {
        expect(() =>
            validateTransactionInput({ amount: -100, tags: [1], splits: [{ tag_id: 1, amount: 10 }] }, 'create', tags),
        ).toThrow('at least two')
        expect(() =>
            validateTransactionInput(
                {
                    amount: -100,
                    tags: [1, 2],
                    splits: [
                        { tag_id: 1, amount: 10 },
                        { tag_id: 2, amount: 5 },
                        { tag_id: 1, amount: 1 },
                    ],
                },
                'create',
                tags,
            ),
        ).toThrow('only once')
        expect(() =>
            validateTransactionInput(
                {
                    amount: -100,
                    tags: [1, 2],
                    splits: [
                        { tag_id: 1, amount: 90 },
                        { tag_id: 2, amount: 20 },
                    ],
                },
                'create',
                tags,
            ),
        ).toThrow('more than the transaction amount')
        expect(() =>
            validateTransactionInput(
                {
                    amount: -100,
                    tags: [1, 10],
                    splits: [
                        { tag_id: 1, amount: 10 },
                        { tag_id: 10, amount: 5 },
                    ],
                },
                'create',
                tags,
            ),
        ).toThrow()
        expect(() =>
            validateTransactionInput(
                { amount: -100, tags: [1, 2], splits: [{ tag_id: 1, amount: 10 }] },
                'create',
                tags,
            ),
        ).toThrow('every category tag')
    })

    test('split tag must be on the row', () => {
        expect(() =>
            validateTransactionInput(
                {
                    amount: -100,
                    tags: [1, 2],
                    splits: [
                        { tag_id: 1, amount: 10 },
                        { tag_id: 20, amount: 5 },
                    ],
                },
                'create',
                tags,
            ),
        ).toThrow("must be one of the transaction's tags")
    })

    test('transfers cannot be split and need two account sides', () => {
        expect(() =>
            validateTransactionInput(
                { kind: 'transfer', amount: 10, from_tag_id: 10, to_tag_id: 11, splits: [{ tag_id: 1, amount: 1 }] },
                'create',
                tags,
            ),
        ).toThrow('cannot be split')
        expect(() =>
            validateTransactionInput({ kind: 'transfer', amount: 10, from_tag_id: 10 }, 'create', tags),
        ).toThrow('from_tag_id and to_tag_id')
        expect(() =>
            validateTransactionInput({ kind: 'transfer', amount: 10, from_tag_id: 10, to_tag_id: 10 }, 'create', tags),
        ).toThrow('different')
        expect(() =>
            validateTransactionInput({ kind: 'transfer', amount: 10, from_tag_id: 1, to_tag_id: 11 }, 'create', tags),
        ).toThrow('not an account')
        expect(() =>
            validateTransactionInput(
                { kind: 'transfer', amount: 10, from_tag_id: 10, to_tag_id: 11, tags: [1] },
                'create',
                tags,
            ),
        ).toThrow('no other tags')
    })

    test('fee category needs a fee and must be a category; extras only on transfers', () => {
        expect(() =>
            validateTransactionInput(
                { kind: 'transfer', amount: 10, from_tag_id: 10, to_tag_id: 11, fee: 0, fee_tag_id: 20 },
                'create',
                tags,
            ),
        ).toThrow('fee > 0')
        expect(() =>
            validateTransactionInput(
                { kind: 'transfer', amount: 10, from_tag_id: 10, to_tag_id: 11, fee: 2, fee_tag_id: 10 },
                'create',
                tags,
            ),
        ).toThrow('not an account')
        expect(() => validateTransactionInput({ amount: -10, fee: 2 }, 'create', tags)).toThrow('only for transfers')
        expect(() => validateTransactionInput({ amount: -10, kind: 'standard', fee: 2 }, 'update', tags)).toThrow(
            'only for transfers',
        )
        // On update without kind, extras may target a stored transfer: left to the backend.
        expect(() => validateTransactionInput({ fee: 2 }, 'update', tags)).not.toThrow()
        expect(() =>
            validateTransactionInput(
                { kind: 'transfer', amount: 10, from_tag_id: 10, to_tag_id: 11, fee: 2, fee_tag_id: 20 },
                'create',
                tags,
            ),
        ).not.toThrow()
    })

    test('labels bulk rows', () => {
        expect(() => validateTransactionInput({ amount: -10, fee: 2 }, 'create', tags, 'transactions.3')).toThrow(
            'transactions.3:',
        )
    })
})

describe('slim responses', () => {
    const raw = {
        id: 5,
        at: '2026-12-01T00:00:00.000000Z',
        amount: -100,
        kind: 'standard',
        splits: [{ tag_id: 1, amount: 60 }],
        note: 'Shop',
        source: 'mcp',
        transaction_type_id: null,
        data: {},
        location: null,
        tags: [
            {
                id: 1,
                parent_id: null,
                title: 'Food',
                emoji: 'x',
                role: 'category',
                calc_balance: false,
                link_role: null,
                link_amount: 60,
                archived_at: null,
            },
            { id: 10, title: 'Mono', role: 'account', calc_balance: true, link_role: null, link_amount: null },
        ],
        attachments: [{ id: 9, name: 'r.jpg', mime: 'image/jpeg', size: 10, url: '/x' }],
    }

    test('compact transaction with slim tags', () => {
        expect(slimTransaction(raw)).toEqual({
            id: 5,
            at: '2026-12-01',
            amount: -100,
            kind: 'standard',
            splits: [{ tag_id: 1, amount: 60 }],
            note: 'Shop',
            source: 'mcp',
            tags: [
                { id: 1, title: 'Food', role: 'category', link_amount: 60 },
                { id: 10, title: 'Mono', role: 'account' },
            ],
            attachments: [{ id: 9, name: 'r.jpg', mime: 'image/jpeg', size: 10 }],
        })
    })

    test('unwraps {data} resource, keeps transfer fields and type values', () => {
        const transfer = {
            data: {
                id: 6,
                at: '2026-12-02',
                amount: 200,
                kind: 'transfer',
                transfer_from_tag_id: 10,
                transfer_to_tag_id: 11,
                transfer_fee: 5,
                transfer_received_amount: 190,
                transfer_fee_tag_id: 20,
                source: 'web',
                tags: [{ id: 10, title: 'Mono', role: 'account', link_role: 'from', link_amount: 205 }],
            },
        }
        expect(slimTransaction(transfer)).toMatchObject({
            kind: 'transfer',
            transfer_from_tag_id: 10,
            transfer_fee: 5,
            transfer_received_amount: 190,
            transfer_fee_tag_id: 20,
            tags: [{ id: 10, link_role: 'from', link_amount: 205 }],
        })
        const typed = { ...raw, transaction_type_id: 3, data: { liters: 4 } }
        expect(slimTransaction(typed)).toMatchObject({ transaction_type_id: 3, field_values: { liters: 4 } })
    })

    test('lists and bootstrap', () => {
        expect(slimTransactionList({ data: [raw] })).toHaveLength(1)
        const boot = slimBootstrap({ tags: [], transactions: [raw] }) as { transactions: Record<string, unknown>[] }
        expect(boot.transactions[0]).not.toHaveProperty('data')
        expect(JSON.stringify(boot).length).toBeLessThan(JSON.stringify({ tags: [], transactions: [raw] }).length)
    })
})

describe('applyListFilters', () => {
    const rows = [
        { id: 1, at: '2026-12-01', amount: -1, note: 'Coffee', source: 'mcp', tags: [{ id: 1, title: 'Cafe' }] },
        { id: 2, at: '2026-12-01', amount: 5, kind: 'transfer' as const, source: 'web', tags: [] },
        {
            id: 3,
            at: '2026-12-01',
            amount: -9,
            source: 'telegram',
            location: { lat: 1, lng: 2 },
            attachments: [{}],
            splits: [{ tag_id: 1, amount: 9 }],
            tags: [{ id: 1, link_amount: 9 }],
        },
    ]

    test('kind, source, flags and text', () => {
        expect(applyListFilters(rows, { kind: 'transfer' }).map((r) => r.id)).toEqual([2])
        expect(applyListFilters(rows, { kind: 'standard' }).map((r) => r.id)).toEqual([1, 3])
        expect(applyListFilters(rows, { source: 'telegram' }).map((r) => r.id)).toEqual([3])
        expect(applyListFilters(rows, { has_location: true }).map((r) => r.id)).toEqual([3])
        expect(applyListFilters(rows, { has_attachments: true }).map((r) => r.id)).toEqual([3])
        expect(applyListFilters(rows, { has_splits: true }).map((r) => r.id)).toEqual([3])
        expect(applyListFilters(rows, { q: 'COFFEE' }).map((r) => r.id)).toEqual([1])
        expect(applyListFilters(rows, { q: 'cafe' }).map((r) => r.id)).toEqual([1])
    })
})

describe('readingsToLog', () => {
    const trackers = [
        { id: 1, readings: [{ id: 7, value: '120.5', recorded_at: '2026-12-01' }] },
        { id: 2, readings: [] },
    ]

    test('skips identical readings on the same day, unknown and duplicate trackers', () => {
        const result = readingsToLog(
            [
                { tracker_id: 1, value: 120.5 },
                { tracker_id: 2, value: 9 },
                { tracker_id: 2, value: 10 },
                { tracker_id: 3, value: 1 },
            ],
            trackers,
            '2026-12-01',
        )
        expect(result.post).toEqual([{ tracker_id: 2, value: 9 }])
        expect(result.skipped.map((s) => s.tracker_id)).toEqual([1, 2, 3])
    })

    test('same value on another day is logged', () => {
        expect(readingsToLog([{ tracker_id: 1, value: 120.5 }], trackers, '2026-12-02').post).toHaveLength(1)
    })
})
