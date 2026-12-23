import { createHash, timingSafeEqual } from 'node:crypto'
import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js'
import { hostHeaderValidation } from '@modelcontextprotocol/sdk/server/middleware/hostHeaderValidation.js'
import { StreamableHTTPServerTransport } from '@modelcontextprotocol/sdk/server/streamableHttp.js'
import express, { type Request, type Response } from 'express'
import { z } from 'zod'
import {
    computeTagBalances,
    computeTagBreakdown,
    filterTransactions,
    flowTotals,
    type PeriodPreset,
    resolvePeriod,
    resolveTypeId,
    type TagRecord,
    type TransactionRecord,
    todayInTimeZone,
    transactionDay,
} from './analytics.ts'
import { oauthClientId, oauthClientSecret, oauthPublicBase, registerOAuthRoutes, unauthorizedMcp } from './oauth.ts'
import {
    applyListFilters,
    buildCreateBody,
    buildUpdateBody,
    compactPayload,
    type MetricReadingInput,
    readingsToLog,
    slimBootstrap,
    slimTransaction,
    slimTransactionList,
    type TrackerRecord,
    type TransactionWriteInput,
    validateTransactionInput,
} from './transactions.ts'
import { createRateLimiter, formatApiError, nameFromContentDisposition, unwrapList } from './util.ts'

/** 8 MB file → ~10.7 MB base64; leave headroom for JSON-RPC envelope. */
const JSON_BODY_LIMIT = '12mb'
const MAX_ATTACHMENT_BYTES = 8 * 1024 * 1024
const MAX_ATTACHMENT_BASE64_CHARS = Math.ceil((MAX_ATTACHMENT_BYTES * 4) / 3) + 4096
const BULK_MAX_ITEMS = 50
const TRANSACTION_SOURCES = ['web', 'telegram', 'recurring', 'mcp', 'monobank', 'import', 'webhook'] as const
const BUILTIN_CARD_KINDS = [
    'forecast',
    'insights',
    'top_spending_tags',
    'recurring',
    'largest_expenses',
    'account_balances',
] as const
const LIST_DEFAULT_LIMIT = 50
const LIST_MAX_LIMIT = 500
// Mirrors backend TransactionAttachmentRules (the API re-checks every file; HEIC/HEIF become JPEG there).
const ATTACHMENT_MIMES = [
    'image/jpeg',
    'image/png',
    'image/webp',
    'image/heic',
    'image/heif',
    'application/pdf',
] as const
const ATTACHMENT_LABEL = 'JPEG, PNG, WebP, HEIC and PDF'
// Copy of App\Support\TransactionFields::TYPES (separate service; keep in step).
const TYPE_FIELD_KINDS = [
    'number',
    'rating',
    'duration',
    'boolean',
    'select',
    'multiselect',
    'text',
    'date',
    'computed',
] as const
type AttachmentMime = (typeof ATTACHMENT_MIMES)[number]

const MCP_VERSION = '2.0.0'
const MCP_WEBSITE_URL = 'https://fundsflow.fun'
const MCP_ICONS = [
    {
        src: `${MCP_WEBSITE_URL}/apple-touch-icon.png`,
        mimeType: 'image/png' as const,
        sizes: ['180x180'],
    },
    {
        src: `${MCP_WEBSITE_URL}/favicon-32.png`,
        mimeType: 'image/png' as const,
        sizes: ['32x32'],
    },
]

const PORT = Number(process.env.PORT || 8787)
const HOST = process.env.HOST || '127.0.0.1'
const API_URL = (process.env.FUNDSFLOW_API_URL || 'https://api.fundsflow.fun/api').replace(/\/$/, '')
const ENV_TOKEN = process.env.FUNDSFLOW_TOKEN || ''
const MCP_KEY = process.env.MCP_KEY || ''
const API_TIMEOUT_MS = 30_000
// Dokploy puts Traefik in front (one hop); req.ip must be the client for rate limiting.
const TRUST_PROXY = process.env.TRUST_PROXY ?? '1'

// Column limits: transactions decimal(15,2), budget_periods/recurring decimal(10,2).
// The backend has no explicit max, so larger values would only fail at the DB.
const TX_AMOUNT_MAX = 9_999_999_999_999.99
const RULE_AMOUNT_MAX = 99_999_999.99
/** Savings goal deadline, YYYY-MM-DD (BudgetStoreRequest: date_format:Y-m-d). */
const DATE_YMD = z.string().regex(/^\d{4}-\d{2}-\d{2}$/, 'Use YYYY-MM-DD')

// Copy of App\Support\PeriodRange::PRESETS.
const PERIOD_PRESETS = [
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

// Copy of the keys in frontend/src/services/formatters.js (formatDateOptions / formatMoneyOptions)
// and backend/app/Support/UserFormatter.php; the backend validates the same lists.
const DATE_FORMAT_KEYS = [
    'DD.MM.YYYY',
    'DD/MM/YYYY',
    'DD-MM-YYYY',
    'DD.MM',
    'DD/MM',
    'DD-MM',
    'MM/DD/YYYY',
    'MM/DD',
    'YYYY/MM/DD',
    'long Month with Day & Year',
    'short Month with Day & Year',
    'long Month with Day',
    'short Month with Day',
] as const
// Number format by locale: de-DE 1.234,56 · uk-UA 1 234,56 · en-US 1,234.56 · de-CH 1'234.56 · en-IN 12,34,567.89
const MONEY_FORMAT_LOCALES = ['de-DE', 'uk-UA', 'en-US', 'de-CH', 'en-IN'] as const

// POST /mcp budget per token (client IP when there is none). Generous: a normal client sends a handful per minute.
const RATE_LIMIT_PER_MIN = Math.max(1, Number(process.env.MCP_RATE_LIMIT_PER_MIN) || 120)
const rateLimiter = createRateLimiter(RATE_LIMIT_PER_MIN, 60_000)

const ALLOWED_HOSTS = (process.env.ALLOWED_HOSTS || '127.0.0.1,localhost,mcp.fundsflow.fun')
    .split(',')
    .map((h) => h.trim())
    .filter(Boolean)

async function api<T = unknown>(token: string | null, path: string, init: RequestInit = {}): Promise<T> {
    if (!token) {
        throw new Error(
            'Authentication required. In Settings → Connections → MCP generate a token, then use Authorization: Bearer <token> (or ?token= for clients that cannot set headers).',
        )
    }

    const response = await fetch(`${API_URL}${path}`, {
        ...init,
        signal: init.signal ?? AbortSignal.timeout(API_TIMEOUT_MS),
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            Authorization: `Bearer ${token}`,
            'X-FundsFlow-Source': 'mcp',
            ...(init.headers || {}),
        },
    })

    const text = await response.text()
    let body: unknown = null
    if (text) {
        try {
            body = JSON.parse(text)
        } catch {
            body = text
        }
    }

    if (!response.ok) {
        throw new Error(formatApiError(response.status, body, text, response.statusText))
    }

    return body as T
}

function textResult(data: unknown) {
    return {
        content: [
            {
                type: 'text' as const,
                text: typeof data === 'string' ? data : JSON.stringify(data, null, 2),
            },
        ],
    }
}

type NamedType = { id: number; name: string }

type SlimUserSource = {
    id: number
    name?: string | null
    email?: string | null
    preferences?: { moneyFormat?: string; dateFormat?: string; decimals?: boolean; timezone?: string } | null
    identities?: { provider: string }[] | null
}

/** What a model needs from /auth/me: no identity meta (Telegram chat ids, avatars) and no app internals. */
function slimUser(user: SlimUserSource) {
    const prefs = user.preferences ?? {}
    const timezone = userTimezone(user)

    return {
        id: user.id,
        name: user.name ?? null,
        email: user.email ?? null,
        today: todayInTimeZone(timezone),
        preferences: {
            moneyFormat: prefs.moneyFormat ?? 'uk-UA',
            dateFormat: prefs.dateFormat ?? 'DD.MM.YYYY',
            decimals: prefs.decimals ?? true,
            timezone,
        },
        linked_providers: (user.identities ?? []).map((identity) => identity.provider),
    }
}

function userTimezone(user: unknown): string {
    const prefs =
        user && typeof user === 'object' && 'preferences' in user
            ? (user as { preferences?: { timezone?: unknown } }).preferences
            : undefined
    const zone = typeof prefs?.timezone === 'string' && prefs.timezone.trim() ? prefs.timezone.trim() : 'Europe/Kyiv'

    return zone
}

async function loadUserToday(token: string | null): Promise<string> {
    const body = await api<{ user?: unknown }>(token, '/auth/me')

    return todayInTimeZone(userTimezone(body.user))
}

async function loadTags(token: string | null): Promise<TagRecord[]> {
    return unwrapList(await api(token, '/tags')) as TagRecord[]
}

async function loadTransactions(token: string | null): Promise<TransactionRecord[]> {
    return unwrapList(await api(token, '/transactions')) as TransactionRecord[]
}

async function loadTypes(token: string | null): Promise<NamedType[]> {
    return unwrapList(await api(token, '/transaction-types')) as NamedType[]
}

async function resolveQueryPeriod(
    token: string | null,
    args: { period?: PeriodPreset; from?: string; to?: string },
    defaultPreset: PeriodPreset = 'this_month',
) {
    const today = await loadUserToday(token)

    return resolvePeriod(today, args, defaultPreset)
}

function resolveUserToken(req: Request): string | null {
    const header = req.header('authorization')
    if (header?.toLowerCase().startsWith('bearer ')) {
        const value = header.slice(7).trim()
        if (value) return value
    }

    const custom = req.header('x-fundsflow-token')
    if (typeof custom === 'string' && custom.trim()) return custom.trim()

    const queryToken = req.query.token
    if (typeof queryToken === 'string' && queryToken.trim()) return queryToken.trim()

    return null
}

const LOOPBACK_ADDRESSES = new Set(['127.0.0.1', '::1', '::ffff:127.0.0.1'])
const FORWARDING_HEADERS = ['x-forwarded-for', 'forwarded', 'x-real-ip']

// Direct local connection only: a reverse proxy on the same host also
// connects from loopback, but it adds forwarding headers.
function isDirectLoopback(req: Request): boolean {
    const remote = req.socket.remoteAddress ?? ''
    return LOOPBACK_ADDRESSES.has(remote) && FORWARDING_HEADERS.every((name) => !req.header(name))
}

function safeEqual(a: string, b: string): boolean {
    const left = Buffer.from(a)
    const right = Buffer.from(b)
    return left.length === right.length && timingSafeEqual(left, right)
}

// Gate for the FUNDSFLOW_TOKEN fallback. Without MCP_KEY it serves only
// direct local clients — never the public internet.
function hasMcpKey(req: Request): boolean {
    if (!MCP_KEY) return isDirectLoopback(req)
    const key = req.header('x-fundsflow-mcp-key') || req.query.key
    return typeof key === 'string' && safeEqual(key, MCP_KEY)
}

const signedAmount = (max: number) =>
    z
        .number()
        .min(-max)
        .max(max)
        .refine((value) => value !== 0, { message: 'amount must not be 0' })
const isoDate = () => z.iso.date()
const uniqueIds = (schema: z.ZodArray<z.ZodNumber>) =>
    schema.refine((ids) => new Set(ids).size === ids.length, { message: 'ids must be unique' })

const SERVER_INSTRUCTIONS = [
    "FundsFlow is the user's personal finance tracker.",
    "- Call get_me first: it returns today (in the user's timezone) and their date/number format preferences. Show dates and amounts to the user in that format.",
    "- Dates you send are always YYYY-MM-DD, whatever the user's display format is.",
    '- Amounts are plain numbers without a currency, signed: negative = expense, positive = income, never 0. Budget limits and goals use positive amounts.',
    '- For totals, trends or "how much did I spend" use get_period_summary, get_tag_breakdown, get_tag_balances or analyze_transaction_type. list_transactions is newest first and paged with limit/offset; do not page through it to add things up.',
    '- Tags are ids from list_tags (a parent tag includes its children). Tags have a role: "category" (what money is for) or "account" (a card, cash or jar with a balance). Archived tags stay on old records but must not be added to new ones.',
    '- A move between two of the user\'s accounts is a transfer: kind "transfer", positive amount, from_tag_id, to_tag_id. A transfer may add a fee (fee, optional fee category fee_tag_id) and, for an exchange, the amount that arrived (received_amount).',
    '- One expense/income split across several categories: pass splits [{tag_id, amount}] with positive parts, one for every category tag, together at most |amount|.',
    '- Goals (budgets with type "goal") have kinds: savings, runway, streak, debt, savings_rate (goal_type + goal_config). Metric trackers log meter readings or snapshots; metric_readings on create/update_transaction logs them with the transaction date.',
    '- update_* tools are partial: only the fields you pass change. For tags (tags on transactions and recurring rules, tag_ids on budgets) omitting keeps the current ones, an explicit [] clears them.',
    '- Bulk tools take up to 50 items and are all-or-nothing. Prefer them for many rows.',
    '- delete_tag and delete_transaction_type archive (restore_* undoes it); delete_transaction, delete_budget, delete_recurring, delete_metric_tracker and attachment deletes are permanent: confirm with the user first.',
].join('\n')

const cardRef = z
    .union([z.number().int(), z.enum(BUILTIN_CARD_KINDS)])
    .describe(
        'Card id, or a built-in widget kind: forecast, insights, top_spending_tags, recurring, largest_expenses, account_balances',
    )

function createServer(token: string | null, onTool?: (name: string) => void) {
    const server = new McpServer(
        {
            name: 'fundsflow',
            version: MCP_VERSION,
            title: 'FundsFlow',
            description:
                'Personal finance via FundsFlow: transactions (splits, transfers with fees/exchange), account tags, transaction types with custom fields, budgets and goals, metric trackers, Analytics cards, recurring, attachments, and account export.',
            websiteUrl: MCP_WEBSITE_URL,
            icons: MCP_ICONS,
        },
        { instructions: SERVER_INSTRUCTIONS },
    )

    if (onTool) {
        // Lets the discovery endpoint list tools from registration instead of a copied list.
        const register = server.registerTool.bind(server) as (...args: unknown[]) => unknown
        server.registerTool = ((name: string, ...rest: unknown[]) => {
            onTool(name)
            return register(name, ...rest)
        }) as typeof server.registerTool
    }

    server.registerTool(
        'get_me',
        {
            title: 'Get account',
            description:
                'The signed-in user: id, name, email, today (YYYY-MM-DD in their timezone), preferences (moneyFormat, dateFormat, decimals, timezone) and the linked sign-in providers.',
            inputSchema: {},
        },
        async () => {
            const { user } = await api<{ user?: SlimUserSource }>(token, '/auth/me')
            if (!user) throw new Error('FundsFlow API returned an unexpected payload (expected a user).')

            return textResult(slimUser(user))
        },
    )

    server.registerTool(
        'get_bootstrap',
        {
            title: 'Bootstrap data',
            description:
                'Load tags, transaction types, transactions (compact form), budgets and goals, and recurring rules in one request.',
            inputSchema: {},
        },
        async () => textResult(slimBootstrap(await api(token, '/bootstrap'))),
    )

    server.registerTool(
        'list_tags',
        {
            title: 'List tags',
            description:
                'List tags for the account, including archived ones (archived_at set). Archived tags stay on old transactions but should not be added to new ones. role is category or account; accounts (cards, cash, jars) have initial_balance and are the ends of transfers.',
            inputSchema: {},
        },
        async () => textResult(unwrapList(await api(token, '/tags'))),
    )

    server.registerTool(
        'create_tag',
        {
            title: 'Create tag',
            description:
                'Create a tag. emoji is required (can be a single emoji character). role: category (default; what money is for) or account (a card, cash or a jar: has a balance and can send/receive transfers). initial_balance (accounts only, may be negative) is the money on it before its first transaction. default_transaction_type_id: the type a new transaction gets when this tag is picked first.',
            inputSchema: {
                title: z.string().max(255),
                emoji: z.string().max(255),
                role: z.enum(['category', 'account']).default('category'),
                initial_balance: z.number().nullable().optional().describe('Accounts only; signed'),
                parent_id: z.number().int().nullable().optional(),
                default_transaction_type_id: z
                    .number()
                    .int()
                    .nullable()
                    .optional()
                    .describe(
                        'Transaction type (list_transaction_types) preselected when a new transaction gets this tag first',
                    ),
            },
        },
        async (args) =>
            textResult(
                await api(token, '/tags', {
                    method: 'POST',
                    body: JSON.stringify({
                        title: args.title,
                        emoji: args.emoji,
                        role: args.role,
                        initial_balance: args.role === 'account' ? (args.initial_balance ?? null) : null,
                        parent_id: args.parent_id ?? null,
                        ...(args.default_transaction_type_id !== undefined
                            ? { default_transaction_type_id: args.default_transaction_type_id }
                            : {}),
                    }),
                }),
            ),
    )

    server.registerTool(
        'update_tag',
        {
            title: 'Update tag',
            description:
                'Update a tag by id. Only the fields you pass change; parent_id: omit to keep, null makes it a top-level tag. role category|account; initial_balance (accounts only, null clears; switching to category clears it). default_transaction_type_id: omit to keep, null clears.',
            inputSchema: {
                id: z.number().int(),
                title: z.string().max(255).optional(),
                emoji: z.string().max(255).optional(),
                role: z.enum(['category', 'account']).optional(),
                initial_balance: z.number().nullable().optional(),
                parent_id: z.number().int().nullable().optional(),
                default_transaction_type_id: z
                    .number()
                    .int()
                    .nullable()
                    .optional()
                    .describe('Default transaction type id; omit to keep, null clears'),
            },
        },
        async ({ id, ...body }) =>
            textResult(
                await api(token, `/tags/${id}`, {
                    method: 'PATCH',
                    body: JSON.stringify(withChanges(body)),
                }),
            ),
    )

    server.registerTool(
        'delete_tag',
        {
            title: 'Archive tag',
            description:
                'Archive a tag by id (soft-delete). Child tags are archived with it. Transactions keep the tag. Use restore_tag to bring it back (children stay archived).',
            inputSchema: { id: z.number().int() },
        },
        async ({ id }) => textResult(await api(token, `/tags/${id}`, { method: 'DELETE' })),
    )

    server.registerTool(
        'restore_tag',
        {
            title: 'Restore tag',
            description: 'Restore one archived tag by id. Restoring a parent does not restore its children.',
            inputSchema: { id: z.number().int() },
        },
        async ({ id }) => textResult(await api(token, `/tags/${id}/restore`, { method: 'POST' })),
    )

    server.registerTool(
        'list_transactions',
        {
            title: 'List transactions',
            description: `List transactions, newest first (by date), in compact form (slim tag refs {id, title, role, link_role?, link_amount?}; splits; transfer sides, fee and received amount; type field_values; location; attachments summary). Optional filters: period (or from/to YYYY-MM-DD), type (name or id), tag_ids (a parent includes its children), kind (standard|transfer), q (text in the note or a tag title), source (web|telegram|recurring|mcp|monobank|import|webhook), has_attachments, has_location, has_splits. Returns {total, returned, offset, transactions}: total is the number matching the filters; limit (default ${LIST_DEFAULT_LIMIT}, max ${LIST_MAX_LIMIT}) and offset page through them. For sums and trends use get_period_summary / get_tag_breakdown / get_tag_balances instead.`,
            inputSchema: {
                period: z.enum(PERIOD_PRESETS).optional().describe('Ignored when from/to are set.'),
                from: isoDate().optional(),
                to: isoDate().optional(),
                type: z
                    .union([z.string(), z.number()])
                    .optional()
                    .describe('Type name or id from list_transaction_types.'),
                tag_ids: z.array(z.number().int()).optional().describe('A parent tag includes its child tags.'),
                limit: z
                    .number()
                    .int()
                    .min(1)
                    .max(LIST_MAX_LIMIT)
                    .default(LIST_DEFAULT_LIMIT)
                    .describe(`How many to return (default ${LIST_DEFAULT_LIMIT}).`),
                offset: z
                    .number()
                    .int()
                    .min(0)
                    .default(0)
                    .describe('Skip this many of the newest matches (for the next page).'),
                kind: z
                    .enum(['standard', 'transfer'])
                    .optional()
                    .describe('standard = income/expense, transfer = moves between accounts'),
                q: z.string().max(255).optional().describe('Case-insensitive text in the note or a tag title'),
                source: z.enum(TRANSACTION_SOURCES).optional().describe('Where the transaction came from'),
                has_attachments: z.boolean().optional(),
                has_location: z.boolean().optional(),
                has_splits: z
                    .boolean()
                    .optional()
                    .describe('Only rows with a category split (true) or without one (false)'),
            },
        },
        async ({
            period,
            from,
            to,
            type,
            tag_ids,
            limit,
            offset,
            kind,
            q,
            source,
            has_attachments,
            has_location,
            has_splits,
        }) => {
            const [transactions, types, tags] = await Promise.all([
                loadTransactions(token),
                type != null ? loadTypes(token) : Promise.resolve([] as NamedType[]),
                tag_ids?.length ? loadTags(token) : Promise.resolve([] as TagRecord[]),
            ])
            const range = period || from || to ? await resolveQueryPeriod(token, { period, from, to }) : null
            const rows = filterTransactions(transactions, {
                from: range?.from,
                to: range?.to,
                typeId: type != null ? resolveTypeId(types, type) : undefined,
                tagIds: tag_ids,
                tags,
            })
            const filtered = applyListFilters(rows, { kind, q, source, has_attachments, has_location, has_splits })

            return textResult({
                total: filtered.length,
                returned: Math.max(0, Math.min(limit, filtered.length - offset)),
                offset,
                transactions: filtered.slice(offset, offset + limit).map(slimTransaction),
            })
        },
    )

    server.registerTool(
        'get_transaction',
        {
            title: 'Get transaction',
            description:
                'One transaction by id, in compact form: amount, date, kind, tags (slim refs with link_role / link_amount), category splits, transfer sides, fee and received amount, type and field_values, location, note, source and attachments.',
            inputSchema: { id: z.number().int() },
        },
        async ({ id }) => {
            const tx = (await loadTransactions(token)).find((row) => row.id === id)
            if (!tx) throw new Error(`Transaction ${id} not found`)
            return textResult(slimTransaction(tx))
        },
    )

    // Transaction types (custom fields such as Fuel: liters, price per liter, a computed total).
    const typeFieldSchema = z.object({
        key: z
            .string()
            .max(32)
            .optional()
            .describe(
                'Stable key of an existing field; omit for a new field (made from the label). Renaming the label keeps the key and values',
            ),
        label: z.string().min(1).max(64),
        type: z.enum(TYPE_FIELD_KINDS),
        required: z.boolean().optional(),
        hidden: z.boolean().optional().describe('Hidden = removed: its values stay on old transactions'),
        unit: z.string().max(16).optional().describe('number / computed: e.g. l, km, ₴'),
        min: z.number().optional(),
        max: z.number().optional().describe('number: max value; rating: scale 3, 5 or 10'),
        options: z.array(z.string().max(48)).max(60).optional().describe('select / multiselect options'),
        formula: z
            .string()
            .max(200)
            .optional()
            .describe('computed: field keys, numbers, + - * / and parentheses, e.g. liters * price_per_liter'),
        fill_amount: z
            .boolean()
            .optional()
            .describe('computed: the result fills the transaction amount (one per type)'),
    })
    const typeInputSchema = {
        name: z.string().min(1).max(64),
        emoji: z.string().max(32).optional(),
        color: z
            .string()
            .regex(/^#[0-9a-fA-F]{6}$/)
            .optional(),
        fields: z
            .array(typeFieldSchema)
            .max(30)
            .describe('Up to 30 fields, hidden ones included; order = display order'),
        default_tag_ids: z
            .array(z.number().int())
            .max(10)
            .optional()
            .describe('Tags added to every new transaction of this type'),
    }

    server.registerTool(
        'list_transaction_types',
        {
            title: 'List transaction types',
            description:
                'List transaction types with their field schemas (keys, kinds, units, options, formulas), including archived ones (archived_at set).',
            inputSchema: {},
        },
        async () => textResult(unwrapList(await api(token, '/transaction-types'))),
    )

    server.registerTool(
        'analyze_transaction_type',
        {
            title: 'Analyze transaction type',
            description:
                'Totals and field stats for one transaction type: how much was spent on A-95 this year, liters of fuel in October, average price per liter, and similar questions. type is the name or id from list_transaction_types (archived types work). Optional filters match field values (key=value, e.g. fuel=A-95). period is a preset (default this_month) or pass from/to (YYYY-MM-DD). group_by is none (default), month, or a field key (e.g. station). Returns count, signed total and average amount (expenses negative), plus sum/avg/min/max for numeric fields.',
            inputSchema: {
                type: z.string().min(1).describe('Type name or id from list_transaction_types'),
                filters: z
                    .record(z.string(), z.union([z.string(), z.number(), z.boolean()]))
                    .optional()
                    .describe('Field key = value, e.g. { fuel: "A-95", station: "WOG" }'),
                period: z.enum(PERIOD_PRESETS).optional().describe('Default this_month. Ignored when from/to are set.'),
                from: isoDate().optional().describe('Start date YYYY-MM-DD inclusive'),
                to: isoDate().optional().describe('End date YYYY-MM-DD inclusive'),
                group_by: z.string().optional().describe('none (default), month, or a field key (e.g. station, fuel)'),
            },
        },
        async ({ type, filters, period, from, to, group_by }) => {
            const query = new URLSearchParams()
            query.set('type', type)
            if (period) query.set('period', period)
            if (from) query.set('from', from)
            if (to) query.set('to', to)
            if (group_by) query.set('group_by', group_by)
            if (filters) {
                for (const [key, value] of Object.entries(filters)) {
                    if (value !== undefined && value !== null && String(value) !== '') {
                        query.append(`filters[${key}]`, String(value))
                    }
                }
            }
            return textResult(await api(token, `/transaction-types/analyze?${query}`))
        },
    )

    server.registerTool(
        'create_transaction_type',
        {
            title: 'Create transaction type',
            description:
                'Create a transaction type with custom fields. Kinds: number, rating, duration (minutes), boolean, select (one of), multiselect (several of), text, date, computed (formula over number/rating/duration/boolean keys; fill_amount writes the result to the amount).',
            inputSchema: typeInputSchema,
        },
        async (args) =>
            textResult(
                await api(token, '/transaction-types', { method: 'POST', body: JSON.stringify(compactPayload(args)) }),
            ),
    )

    server.registerTool(
        'update_transaction_type',
        {
            title: 'Update transaction type',
            description:
                'Update a transaction type by id. Send the whole fields list with the keys of existing fields; a field left out is kept hidden (its values stay).',
            inputSchema: {
                id: z.number().int(),
                ...typeInputSchema,
                name: typeInputSchema.name.optional(),
                fields: typeInputSchema.fields.optional(),
            },
        },
        async ({ id, ...body }) =>
            textResult(
                await api(token, `/transaction-types/${id}`, {
                    method: 'PATCH',
                    body: JSON.stringify(compactPayload(body)),
                }),
            ),
    )

    server.registerTool(
        'delete_transaction_type',
        {
            title: 'Archive transaction type',
            description:
                'Archive a transaction type by id: it leaves pickers and the assistant; its transactions keep the type and values.',
            inputSchema: { id: z.number().int() },
        },
        async ({ id }) => textResult(await api(token, `/transaction-types/${id}`, { method: 'DELETE' })),
    )

    server.registerTool(
        'restore_transaction_type',
        {
            title: 'Restore transaction type',
            description: 'Restore one archived transaction type by id.',
            inputSchema: { id: z.number().int() },
        },
        async ({ id }) => textResult(await api(token, `/transaction-types/${id}/restore`, { method: 'POST' })),
    )

    server.registerTool(
        'get_tag_balances',
        {
            title: 'Balances per tag',
            description:
                'The Analytics "Balances Per Tag" card: each account tag (role "account"), a parent including its children (each transaction counted once). Returns income, expense (signed, expenses negative), transfers_in, transfers_out, initial_balance (all time only), net = the balance (initial_balance + income + expense + transfers_in - transfers_out) and transaction count. Default is all time, like the card; pass period or from/to (YYYY-MM-DD) for a range. Optional type (name or id) and tag_ids (which rows to include). include_zero (default true) keeps tags with a zero net.',
            inputSchema: {
                period: z.enum(PERIOD_PRESETS).optional().describe('Ignored when from/to are set.'),
                from: isoDate().optional(),
                to: isoDate().optional(),
                type: z
                    .union([z.string(), z.number()])
                    .optional()
                    .describe('Type name or id from list_transaction_types.'),
                tag_ids: z
                    .array(z.number().int())
                    .optional()
                    .describe('Only return these tag rows (parents still include children in the numbers).'),
                include_zero: z
                    .boolean()
                    .optional()
                    .describe('Default true, like the Analytics card. Set false to hide zero-net tags.'),
            },
        },
        async ({ period, from, to, type, tag_ids, include_zero }) => {
            const [tags, transactions, types] = await Promise.all([
                loadTags(token),
                loadTransactions(token),
                type != null ? loadTypes(token) : Promise.resolve([] as NamedType[]),
            ])
            const range = period || from || to ? await resolveQueryPeriod(token, { period, from, to }) : null
            const scoped = filterTransactions(transactions, {
                from: range?.from,
                to: range?.to,
                typeId: type != null ? resolveTypeId(types, type) : undefined,
            })
            let rows = computeTagBalances(tags, scoped, { tagIds: tag_ids, includeInitial: !range })
            if (include_zero === false) rows = rows.filter((row) => row.net !== 0 || row.transactions > 0)

            return textResult({
                scope: range ? 'period' : 'all',
                from: range?.from ?? null,
                to: range?.to ?? null,
                label: range?.label ?? 'All time',
                type: type ?? null,
                tags: rows,
            })
        },
    )

    server.registerTool(
        'get_period_summary',
        {
            title: 'Period summary',
            description:
                'Income, expense (signed, expenses negative), net and transaction count for a period (default this_month, or from/to YYYY-MM-DD), optionally vs the previous period. Optional type (name or id) and tag_ids (a parent includes its children). Transfers between accounts are not counted. This is the Analytics period totals, not a chart.',
            inputSchema: {
                period: z.enum(PERIOD_PRESETS).optional().describe('Default this_month. Ignored when from/to are set.'),
                from: isoDate().optional(),
                to: isoDate().optional(),
                type: z
                    .union([z.string(), z.number()])
                    .optional()
                    .describe('Type name or id from list_transaction_types.'),
                tag_ids: z.array(z.number().int()).optional().describe('A parent tag includes its child tags.'),
                compare: z.boolean().optional().describe('Default true: also return the previous period.'),
            },
        },
        async ({ period, from, to, type, tag_ids, compare }) => {
            const [transactions, types, tags, range] = await Promise.all([
                loadTransactions(token),
                type != null ? loadTypes(token) : Promise.resolve([] as NamedType[]),
                tag_ids?.length ? loadTags(token) : Promise.resolve([] as TagRecord[]),
                resolveQueryPeriod(token, { period, from, to }),
            ])
            const typeId = type != null ? resolveTypeId(types, type) : undefined
            const current = filterTransactions(transactions, {
                from: range.from,
                to: range.to,
                typeId,
                tagIds: tag_ids,
                tags,
            })
            const payload: Record<string, unknown> = {
                from: range.from,
                to: range.to,
                label: range.label,
                current: flowTotals(current),
            }
            if (compare !== false) {
                const previous = filterTransactions(transactions, {
                    from: range.previousFrom,
                    to: range.previousTo,
                    typeId,
                    tagIds: tag_ids,
                    tags,
                })
                payload.previous = {
                    from: range.previousFrom,
                    to: range.previousTo,
                    ...flowTotals(previous),
                }
            }

            return textResult(payload)
        },
    )

    server.registerTool(
        'get_tag_breakdown',
        {
            title: 'Breakdown per category tag',
            description:
                'Spending and income per category tag for a period (default this_month, or from/to YYYY-MM-DD), same rules as Analytics "Top spending tags": categories only (account tags are wallets), a parent includes its children and counts a row once, a category split counts each tag\'s part only, and a transfer fee with a category counts as spending of that category. level top (default) = top-level categories, all = every category including sub-tags. flow expense (default), income or all. tag_ids limits the rows. Also returns untagged totals and, with compare (default true), the previous period per tag. Sorted by the largest expense (or income).',
            inputSchema: {
                period: z.enum(PERIOD_PRESETS).optional().describe('Default this_month. Ignored when from/to are set.'),
                from: isoDate().optional(),
                to: isoDate().optional(),
                type: z
                    .union([z.string(), z.number()])
                    .optional()
                    .describe('Type name or id from list_transaction_types.'),
                tag_ids: z
                    .array(z.number().int())
                    .optional()
                    .describe('Only these category rows (a parent still includes its children in the numbers).'),
                level: z.enum(['top', 'all']).optional().describe('Default top'),
                flow: z.enum(['expense', 'income', 'all']).optional().describe('Default expense'),
                compare: z.boolean().optional().describe('Default true: also return the previous period per tag.'),
            },
        },
        async ({ period, from, to, type, tag_ids, level, flow, compare }) => {
            const [transactions, tags, types, range] = await Promise.all([
                loadTransactions(token),
                loadTags(token),
                type != null ? loadTypes(token) : Promise.resolve([] as NamedType[]),
                resolveQueryPeriod(token, { period, from, to }),
            ])
            const typeId = type != null ? resolveTypeId(types, type) : undefined
            const opts = { tagIds: tag_ids, level, flow }
            const current = computeTagBreakdown(
                tags,
                filterTransactions(transactions, { from: range.from, to: range.to, typeId }),
                opts,
            )
            const payload: Record<string, unknown> = {
                from: range.from,
                to: range.to,
                label: range.label,
                level: level ?? 'top',
                flow: flow ?? 'expense',
                tags: current.rows,
                untagged: current.untagged,
            }
            if (compare !== false) {
                const previous = computeTagBreakdown(
                    tags,
                    filterTransactions(transactions, { from: range.previousFrom, to: range.previousTo, typeId }),
                    opts,
                )
                const prevById = new Map(previous.rows.map((row) => [row.id, row]))
                payload.tags = current.rows.map((row) => ({
                    ...row,
                    previous: (() => {
                        const prev = prevById.get(row.id)
                        return prev
                            ? { expense: prev.expense, income: prev.income, net: prev.net }
                            : { expense: 0, income: 0, net: 0 }
                    })(),
                }))
                payload.previous = {
                    from: range.previousFrom,
                    to: range.previousTo,
                    untagged: previous.untagged,
                }
            }
            return textResult(payload)
        },
    )

    server.registerTool(
        'list_dashboard_cards',
        {
            title: 'List dashboard cards',
            description:
                'Analytics "My cards" in order: custom cards (kind stat, chart, pie), built-in widgets (kind forecast, insights, top_spending_tags, recurring, largest_expenses, account_balances; builtin true) and metric tracker cards (kind metric_tracker). Each has id, key (id, or the kind for built-ins), kind, size (S, M, L), position, config, label and current numbers for a period (default this_month, or from/to YYYY-MM-DD).',
            inputSchema: {
                period: z.enum(PERIOD_PRESETS).optional(),
                from: isoDate().optional(),
                to: isoDate().optional(),
            },
        },
        async ({ period, from, to }) => {
            const query = new URLSearchParams()
            if (period) query.set('period', period)
            if (from) query.set('from', from)
            if (to) query.set('to', to)
            return textResult(await api(token, `/dashboard-cards?${query}`))
        },
    )

    server.registerTool(
        'add_dashboard_card',
        {
            title: 'Add dashboard card',
            description:
                'Add a card to Analytics → My cards. kind stat = one number (agg of amount or a number field; metric "fields" = every number field of the type) vs the previous period; chart = metric over time, line or bar, optional split by "tag" or a field key (max 6 series), e.g. avg price_per_liter split by station; pie = share by "tag" or a field key (split required). Adds custom stat, chart or pie cards only (metric tracker cards come from create_metric_tracker). The period follows the Analytics date picker.',
            inputSchema: {
                kind: z.enum(['stat', 'chart', 'pie']),
                title: z.string().max(60).optional(),
                type: z
                    .string()
                    .optional()
                    .describe('Transaction type name or id (needed for field metrics, field filters and field split)'),
                tags: z
                    .array(z.union([z.string(), z.number().int()]))
                    .max(10)
                    .optional()
                    .describe('Tag titles or ids (child tags included)'),
                filters: z
                    .record(z.string(), z.union([z.string(), z.number(), z.boolean()]))
                    .optional()
                    .describe('Field key = value, e.g. { station: "WOG" }'),
                metric: z.string().optional().describe('amount (default), a number field key, or fields (stat only)'),
                agg: z.enum(['sum', 'avg', 'count', 'min', 'max']).optional(),
                flow: z
                    .enum(['expense', 'income', 'all'])
                    .optional()
                    .describe('expense is the default for amount, all for fields'),
                split: z.string().optional().describe('chart/pie: tag or a field key (e.g. station)'),
                chart: z.enum(['line', 'bar']).optional(),
                size: z.enum(['S', 'M', 'L']).optional(),
            },
        },
        async (args) =>
            textResult(
                await api(token, '/dashboard-cards', { method: 'POST', body: JSON.stringify(compactPayload(args)) }),
            ),
    )

    server.registerTool(
        'remove_dashboard_card',
        {
            title: 'Remove dashboard card',
            description:
                'Remove one of My cards: a card id, or a built-in widget kind (forecast, insights, top_spending_tags, recurring, largest_expenses, account_balances) to hide that widget. Removing a metric tracker card deletes the tracker and its readings.',
            inputSchema: { id: cardRef },
        },
        async ({ id }) => textResult(await api(token, `/dashboard-cards/${id}`, { method: 'DELETE' })),
    )

    const transactionTypeInput = {
        transaction_type_id: z
            .number()
            .int()
            .nullable()
            .optional()
            .describe('Transaction type id (list_transaction_types)'),
        data: z
            .record(z.string(), z.unknown())
            .optional()
            .describe(
                'Field values by key: numbers in the field unit, rating int, duration minutes, boolean, select option, multiselect list, date YYYY-MM-DD. Computed fields are filled by the app',
            ),
        add_options: z.boolean().optional().describe('Unknown select values become new options instead of an error'),
    }

    // Transfers move money between two account tags (role "account"): one row, amount > 0, no tags or type.
    // A transfer may carry a fee on top of the amount sent (optionally with a fee category) and, for a
    // currency exchange, a different amount that arrived (received_amount).
    const transferInput = {
        kind: z
            .enum(['standard', 'transfer'])
            .optional()
            .describe(
                'transfer = move money between two account tags (from_tag_id → to_tag_id, positive amount, no tags/type). Default standard',
            ),
        from_tag_id: z.number().int().optional().describe('transfer only: the account tag the money leaves'),
        to_tag_id: z.number().int().optional().describe('transfer only: the account tag the money arrives on'),
    }
    const transferExtrasInput = {
        fee: z
            .number()
            .min(0)
            .nullable()
            .optional()
            .describe('transfer only: fee paid on top of the amount sent (≥ 0). null or 0 = no fee'),
        received_amount: z
            .number()
            .nullable()
            .optional()
            .describe(
                'transfer only: what arrived on the to account when it differs from the amount sent (currency exchange). null = same as sent',
            ),
        fee_tag_id: z
            .number()
            .int()
            .nullable()
            .optional()
            .describe(
                'transfer only: category tag for the fee; the fee then counts as spending of that category. Needs fee > 0. null clears',
            ),
    }
    const splitInput = {
        splits: z
            .array(
                z.object({
                    tag_id: z.number().int(),
                    amount: z.number().positive().describe("This category tag's part, positive"),
                }),
            )
            .max(50)
            .nullable()
            .optional()
            .describe(
                "Category split: each category tag's part of the amount (positive), at least two, one for every category tag on the row, together at most |amount|. Not for transfers or account tags.",
            ),
    }
    const locationInput = {
        location: z
            .object({
                lat: z.number().min(-90).max(90),
                lng: z.number().min(-180).max(180),
                title: z.string().max(120).nullable().optional(),
                address: z.string().max(255).nullable().optional(),
            })
            .nullable()
            .optional()
            .describe('Where it happened: {lat, lng, title?, address?}. null clears it on update'),
    }
    const metricReadingsInput = {
        metric_readings: z
            .array(
                z.object({
                    tracker_id: z.number().int().describe('Metric tracker id (list_metric_trackers)'),
                    value: z.number(),
                    note: z.string().max(255).nullable().optional(),
                }),
            )
            .max(30)
            .optional()
            .describe(
                'Meter readings / snapshots to log with this transaction, dated with its date (like the web form). Already logged identical readings are skipped',
            ),
    }

    const transactionInputSchema = {
        amount: signedAmount(TX_AMOUNT_MAX)
            .optional()
            .describe(
                'Signed; may be omitted when the type has a computed field that fills the amount (then an expense)',
            ),
        at: isoDate().describe('Date, YYYY-MM-DD'),
        note: z.string().max(255).optional(),
        tags: z.array(z.number().int()).optional().describe('Tag ids (list_tags). Omit for none'),
        ...transactionTypeInput,
        ...transferInput,
        ...transferExtrasInput,
        ...splitInput,
        ...locationInput,
    }
    // Update variant: every field optional (the API treats PATCH as partial); null clears the type.
    const transactionUpdateFields = {
        amount: signedAmount(TX_AMOUNT_MAX)
            .optional()
            .describe('Signed. Omit to keep it (or let a fill-amount field recompute it when data changes)'),
        at: isoDate().optional().describe('Date, YYYY-MM-DD. Omit to keep it'),
        note: z.string().max(255).optional().describe('Omit to keep it'),
        tags: z.array(z.number().int()).optional().describe('Tag ids. Omit to keep the current tags; [] clears them'),
        transaction_type_id: transactionTypeInput.transaction_type_id.describe(
            'Transaction type id (list_transaction_types); null clears it',
        ),
        data: transactionTypeInput.data,
        add_options: transactionTypeInput.add_options,
        ...transferInput,
        ...transferExtrasInput,
        splits: splitInput.splits.describe(
            'Category split parts. Omit to keep the current split (dropped by the app if the new tags or amount no longer fit it); null or [] clears it',
        ),
        ...locationInput,
    }

    /** Tags are only loaded when a payload names tags, so the early checks can tell accounts from categories. */
    const tagsIfNeeded = async (rows: TransactionWriteInput[]): Promise<TagRecord[] | undefined> => {
        const needs = rows.some(
            (row) =>
                (row.splits?.length ?? 0) > 0 ||
                row.from_tag_id != null ||
                row.to_tag_id != null ||
                row.fee_tag_id != null,
        )
        return needs ? loadTags(token) : undefined
    }

    /** Log metric readings after a transaction is saved, dated with the transaction; failures are reported, not thrown. */
    const logMetricReadings = async (readings: MetricReadingInput[], tx: unknown) => {
        const saved = slimTransaction(tx)
        const date = String(saved.at ?? '').slice(0, 10)
        const trackers = unwrapList(await api(token, '/metric-trackers')) as TrackerRecord[]
        const { post, skipped } = readingsToLog(readings, trackers, date)
        const logged: Record<string, unknown>[] = []
        const failed: { tracker_id: number; error: string }[] = []

        for (const reading of post) {
            try {
                const result = await api<{ reading_id?: number }>(
                    token,
                    '/metric-trackers/' + reading.tracker_id + '/readings',
                    {
                        method: 'POST',
                        body: JSON.stringify(
                            compactPayload({ value: reading.value, recorded_at: date, note: reading.note }),
                        ),
                    },
                )
                logged.push({
                    tracker_id: reading.tracker_id,
                    reading_id: result.reading_id ?? null,
                    value: reading.value,
                    recorded_at: date,
                })
            } catch (error) {
                failed.push({
                    tracker_id: reading.tracker_id,
                    error: error instanceof Error ? error.message : String(error),
                })
            }
        }

        return {
            transaction: saved,
            metric_readings: { logged, skipped, ...(failed.length ? { failed } : {}) },
        }
    }

    server.registerTool(
        'create_transaction',
        {
            title: 'Create transaction',
            description:
                'Create a transaction. Amount is signed: negative expense, positive income. Date YYYY-MM-DD. Source will be recorded as mcp. For many rows prefer create_transactions. ' +
                'Split one expense/income across categories: tags with at least two category tags plus splits [{tag_id, amount}] (positive parts, one per category tag, together at most |amount|). ' +
                'A move between two of the user\'s own accounts (card → cash, card → savings jar) is a transfer: kind "transfer", a positive amount, from_tag_id and to_tag_id (account tags from list_tags, role "account"), no tags or type; transfers are not income or expenses. A transfer may add fee (≥ 0, paid on top of the amount sent), fee_tag_id (category for the fee, which then counts as spending) and received_amount (what arrived, when it differs because of a currency exchange). ' +
                'Optional location {lat, lng, title?, address?} and metric_readings [{tracker_id, value, note?}] logged with the transaction date.',
            inputSchema: { ...transactionInputSchema, ...metricReadingsInput },
        },
        async ({ metric_readings, ...row }) => {
            validateTransactionInput(row, 'create', await tagsIfNeeded([row]))
            if (metric_readings?.length && row.kind === 'transfer')
                throw new Error('Metric readings cannot be logged with a transfer.')
            const created = await api(token, '/transactions', {
                method: 'POST',
                body: JSON.stringify(buildCreateBody(row)),
            })
            if (metric_readings?.length) return textResult(await logMetricReadings(metric_readings, created))
            return textResult(slimTransaction(created))
        },
    )

    server.registerTool(
        'create_transactions',
        {
            title: 'Create transactions (bulk)',
            description:
                'Create up to 50 transactions in one request (all-or-nothing). Amount is signed: negative expense, positive income. Date YYYY-MM-DD. Each item may set transaction_type_id and data (then amount may come from the type), splits [{tag_id, amount}] for a category split, and location. ' +
                'Transfers: kind "transfer", positive amount, from_tag_id, to_tag_id, optionally fee, fee_tag_id and received_amount. Source will be recorded as mcp.',
            inputSchema: {
                transactions: z
                    .array(
                        z.object({
                            amount: signedAmount(TX_AMOUNT_MAX)
                                .optional()
                                .describe('Signed; may be omitted when the type fills it'),
                            at: isoDate(),
                            note: z.string().max(255).optional(),
                            tags: z.array(z.number().int()).optional(),
                            ...transactionTypeInput,
                            ...transferInput,
                            ...transferExtrasInput,
                            ...splitInput,
                            ...locationInput,
                        }),
                    )
                    .min(1)
                    .max(BULK_MAX_ITEMS),
            },
        },
        async ({ transactions }) => {
            const tags = await tagsIfNeeded(transactions)
            for (const [i, row] of transactions.entries())
                validateTransactionInput(row, 'create', tags, 'transactions.' + i)
            return textResult(
                slimTransactionList(
                    await api(token, '/transactions/bulk', {
                        method: 'POST',
                        body: JSON.stringify({ transactions: transactions.map(buildCreateBody) }),
                    }),
                ),
            )
        },
    )

    server.registerTool(
        'update_transaction',
        {
            title: 'Update transaction',
            description:
                'Update a transaction by id. Only the fields you pass change; tags: omit to keep, [] to clear. For many rows prefer update_transactions. ' +
                'splits [{tag_id, amount}] sets a category split (send the tags too when they change; omit splits to keep the current one, null or [] clears it). ' +
                'Transfers (kind "transfer"): change at, note, a positive amount, from_tag_id, to_tag_id, fee, fee_tag_id (null clears) or received_amount (null = same as sent); tags and type do not apply. kind "transfer" with from_tag_id/to_tag_id turns a row into a transfer; kind "standard" with a signed amount turns a transfer back into income/expense. ' +
                'location: null clears it. metric_readings [{tracker_id, value, note?}] logs readings dated with the (new) transaction date.',
            inputSchema: {
                id: z.number().int(),
                ...transactionUpdateFields,
                ...metricReadingsInput,
            },
        },
        async ({ id, metric_readings, ...fields }) => {
            validateTransactionInput(fields, 'update', await tagsIfNeeded([fields]))
            const body = Object.values(fields).some((value) => value !== undefined) ? buildUpdateBody(fields) : null
            if (!body && !metric_readings?.length)
                throw new Error('Nothing to update: pass at least one field to change.')
            const saved = body
                ? await api(token, '/transactions/' + id, {
                      // PATCH is partial on the backend: omitted keys (tags included) keep their stored values.
                      method: 'PATCH',
                      body: JSON.stringify(body),
                  })
                : (await loadTransactions(token)).find((row) => row.id === id)
            if (!saved) throw new Error('Transaction ' + id + ' not found')
            if (metric_readings?.length) {
                if ((saved as TransactionRecord).kind === 'transfer')
                    throw new Error('Metric readings cannot be logged with a transfer.')
                return textResult(await logMetricReadings(metric_readings, saved))
            }
            return textResult(slimTransaction(saved))
        },
    )

    server.registerTool(
        'update_transactions',
        {
            title: 'Update transactions (bulk)',
            description:
                'Update up to 50 transactions in one request (all-or-nothing). Each item needs id; only the other fields you pass (at, amount, note, tags, transaction_type_id, data, add_options, splits, location, and for transfers kind, from_tag_id, to_tag_id, fee, received_amount, fee_tag_id) change. tags: omit to keep the current tags, [] to clear them. splits: omit to keep, null or [] to clear.',
            inputSchema: {
                transactions: z
                    .array(
                        z.object({
                            id: z.number().int(),
                            ...transactionUpdateFields,
                        }),
                    )
                    .min(1)
                    .max(BULK_MAX_ITEMS),
            },
        },
        async ({ transactions }) => {
            const tags = await tagsIfNeeded(transactions)
            const items = transactions.map(({ id, ...fields }, i) => {
                validateTransactionInput(fields, 'update', tags, 'transactions.' + i)
                // Omitted tags stay omitted (kept); an explicit [] clears them.
                return { id, ...buildUpdateBody(fields) }
            })
            return textResult(
                slimTransactionList(
                    await api(token, '/transactions/bulk', {
                        method: 'PUT',
                        body: JSON.stringify({ transactions: items }),
                    }),
                ),
            )
        },
    )
    server.registerTool(
        'delete_transaction',
        {
            title: 'Delete transaction',
            description: 'Delete a transaction by id. For many rows prefer delete_transactions.',
            inputSchema: { id: z.number().int() },
        },
        async ({ id }) => textResult(await api(token, `/transactions/${id}`, { method: 'DELETE' })),
    )

    server.registerTool(
        'delete_transactions',
        {
            title: 'Delete transactions (bulk)',
            description:
                'Delete up to 50 transactions by id in one request (all-or-nothing). Unknown or foreign ids fail the whole batch.',
            inputSchema: {
                ids: uniqueIds(z.array(z.number().int()).min(1).max(BULK_MAX_ITEMS)),
            },
        },
        async ({ ids }) =>
            textResult(
                await api(token, '/transactions/bulk', {
                    method: 'DELETE',
                    body: JSON.stringify({ ids }),
                }),
            ),
    )

    server.registerTool(
        'attach_transaction_file',
        {
            title: 'Attach file to transaction',
            description:
                'Attach a JPEG/PNG/WebP/HEIC/PDF to a transaction (max 8 MB, max 5 files per transaction; HEIC is stored as JPEG). Pass exactly one of content_base64 (raw base64, no data: URL prefix) or source_url (https URL; MCP downloads then uploads). Optional name/mime: derived from URL / Content-Type / magic bytes when omitted.',
            inputSchema: {
                transaction_id: z.number().int(),
                name: z.string().max(255).optional(),
                mime: z.enum(ATTACHMENT_MIMES).optional(),
                content_base64: z.string().min(1).optional(),
                source_url: z.string().url().optional(),
            },
        },
        async ({ transaction_id, name, mime, content_base64, source_url }) => {
            const hasBase64 = Boolean(content_base64?.trim())
            const hasUrl = Boolean(source_url?.trim())
            if (hasBase64 === hasUrl) {
                throw new Error('Provide exactly one of content_base64 or source_url.')
            }

            let content: string
            let finalName = name?.trim() || ''
            let finalMime: AttachmentMime | undefined = mime

            if (hasUrl) {
                const downloaded = await fetchAttachmentFromUrl((source_url ?? '').trim())
                content = downloaded.buffer.toString('base64')
                if (!finalName) finalName = downloaded.name
                if (!finalMime) finalMime = downloaded.mime
            } else {
                content = normalizeBase64(content_base64 ?? '')
                if (!finalName) {
                    throw new Error('name is required when using content_base64.')
                }
                if (!finalMime) {
                    throw new Error('mime is required when using content_base64.')
                }
            }

            if (content.length > MAX_ATTACHMENT_BASE64_CHARS) {
                throw new Error('File too large! Max 8 MB decoded.')
            }

            return textResult(
                await api(token, `/transactions/${transaction_id}/attachments/base64`, {
                    method: 'POST',
                    body: JSON.stringify({
                        name: finalName,
                        mime: finalMime,
                        content,
                    }),
                    signal: AbortSignal.timeout(120_000),
                }),
            )
        },
    )

    server.registerTool(
        'list_transaction_attachments',
        {
            title: 'List transaction attachments',
            description: 'List attachment metadata for a transaction.',
            inputSchema: { transaction_id: z.number().int() },
        },
        async ({ transaction_id }) => {
            // No single-transaction endpoint exists (GET /transactions/{id} is not routed), so pick the row from the list.
            const list = unwrapList(await api(token, '/transactions')) as Array<{
                id: number
                attachments?: unknown[]
            }>
            const tx = list.find((row) => row.id === transaction_id)
            if (!tx) throw new Error(`Transaction ${transaction_id} not found`)
            return textResult(tx.attachments ?? [])
        },
    )

    server.registerTool(
        'get_transaction_attachment',
        {
            title: 'Get transaction attachment',
            description:
                'Download an attachment. Images come back as image content plus metadata; other files as JSON with content_base64.',
            inputSchema: {
                transaction_id: z.number().int(),
                attachment_id: z.number().int(),
            },
        },
        async ({ transaction_id, attachment_id }) => {
            if (!token) {
                throw new Error('Authentication required.')
            }

            const response = await fetch(`${API_URL}/transactions/${transaction_id}/attachments/${attachment_id}`, {
                headers: {
                    Authorization: `Bearer ${token}`,
                    'X-FundsFlow-Source': 'mcp',
                },
                signal: AbortSignal.timeout(API_TIMEOUT_MS),
            })

            if (!response.ok) {
                const message = await response.text()
                throw new Error(`FundsFlow API ${response.status}: ${message || response.statusText}`)
            }

            const buffer = Buffer.from(await response.arrayBuffer())
            const mime = response.headers.get('content-type') || 'application/octet-stream'
            const name =
                nameFromContentDisposition(response.headers.get('content-disposition')) || `attachment-${attachment_id}`
            const meta = { id: attachment_id, transaction_id, name, mime, size: buffer.length }

            // Images go out as MCP image content so clients can show them / models can see them.
            const imageMime = mime.split(';', 1)[0]?.trim().toLowerCase() || ''
            if (imageMime.startsWith('image/')) {
                return {
                    content: [
                        { type: 'text' as const, text: JSON.stringify(meta, null, 2) },
                        { type: 'image' as const, data: buffer.toString('base64'), mimeType: imageMime },
                    ],
                }
            }

            return textResult({ ...meta, content_base64: buffer.toString('base64') })
        },
    )

    server.registerTool(
        'delete_transaction_attachment',
        {
            title: 'Delete transaction attachment',
            description: 'Delete one attachment from a transaction.',
            inputSchema: {
                transaction_id: z.number().int(),
                attachment_id: z.number().int(),
            },
        },
        async ({ transaction_id, attachment_id }) =>
            textResult(
                await api(token, `/transactions/${transaction_id}/attachments/${attachment_id}`, {
                    method: 'DELETE',
                }),
            ),
    )

    const budgetScopeInput = z
        .object({
            kind: z.enum(['type', 'field_sum']),
            type_id: z.number().int(),
            field: z.string().max(64).optional(),
        })
        .nullable()
        .optional()

    server.registerTool(
        'list_budgets',
        {
            title: 'List budgets',
            description:
                'List all budgets: spending limits (type "limit") and savings goals (type "goal"). Active limits include current_period: start, end, amount, spent, left, percent (rounded down), days_left, status (on_track|at_risk|over), plus scope (null for tag limits, or {kind: "type"|"field_sum", type_id, field?}); spent counts matching expenses from the start of the current period even if the limit was edited during it (or sums the named numeric field for field_sum); null when paused. Goals (type "goal") have goal_type savings | runway | streak | debt | savings_rate and, except savings, goal_config. Every goal has a progress object with goal_type, saved, target, remaining, percent, completed and status (completed|paused|on_track|behind|in_progress|broken|no_data). Savings: contributions on the goal tags and their child tags, days_left, required_amount per week|month, projected_date. Runway: current_months of average spending covered by account balances, target_months, monthly_burn, current_amount, target_amount. Streak: current_streak / best_streak days within the daily cap, target_days, recent_days. Debt: paid_amount, remaining_amount, initial_paid, projected_date. Savings rate: current_rate vs target_rate for this month, headroom_or_gap, months_hit, history.',
            inputSchema: {},
        },
        async () => textResult(unwrapList(await api(token, '/budgets'))),
    )

    server.registerTool(
        'create_budget',
        {
            title: 'Create budget',
            description:
                'Create a spending limit (type "limit", default; length week|month|year required; without start_date it runs on calendar weeks/months/years from the start of the current one; pass start_date YYYY-MM-DD (today or earlier) only when the user names a start day) or a goal (type "goal"; length is ignored). Goal kinds (goal_type): savings (default; amount = target amount), runway (emergency fund: goal_config.target_months 0.5-120 required, lookback_months 1-24 default 3; tag_ids optional, account tags only, none = all accounts), streak (goal_config.target_days 1-366 required, daily_limit ≥ 0 default 0 = no spending; tag_ids required: the watched categories), debt (amount = the debt to pay off, goal_config.initial_paid optional; tag_ids optional: tracked payments), savings_rate (goal_config.target_rate 1-95 % of monthly income kept, required; no tags). amount is required for limits, savings and debt goals; tag_ids are required for limits without scope, savings and streak goals. For limits, pass either tag_ids (at least one; a parent tag includes its child tags) OR scope ({kind: "type", type_id} to limit expenses of a transaction type, or {kind: "field_sum", type_id, field} to limit the sum of a numeric field like Tips). Savings goal progress = start_amount + net of transactions with these tags since start_date.',
            inputSchema: {
                type: z.enum(['limit', 'goal']).optional(),
                amount: z
                    .number()
                    .min(0.01)
                    .max(RULE_AMOUNT_MAX)
                    .optional()
                    .describe('Required except for runway, streak and savings_rate goals'),
                goal_type: z
                    .enum(['savings', 'runway', 'streak', 'debt', 'savings_rate'])
                    .optional()
                    .describe('Goals only; default savings. Fixed after creation'),
                goal_config: z
                    .object({
                        target_months: z.number().min(0.5).max(120).optional().describe('runway'),
                        lookback_months: z.number().int().min(1).max(24).optional().describe('runway'),
                        target_days: z.number().int().min(1).max(366).optional().describe('streak'),
                        daily_limit: z
                            .number()
                            .min(0)
                            .max(RULE_AMOUNT_MAX)
                            .optional()
                            .describe('streak: daily spending cap, 0 = no spending'),
                        initial_paid: z
                            .number()
                            .min(0)
                            .max(RULE_AMOUNT_MAX)
                            .nullable()
                            .optional()
                            .describe('debt: already paid before tracking'),
                        target_rate: z
                            .number()
                            .min(1)
                            .max(95)
                            .optional()
                            .describe('savings_rate: percent of monthly income'),
                    })
                    .nullable()
                    .optional()
                    .describe('Settings of the goal kind'),
                length: z.enum(['week', 'month', 'year']).optional(),
                tag_ids: z.array(z.number().int()).optional(),
                scope: budgetScopeInput,
                title: z.string().max(255).optional(),
                align_to_calendar: z.boolean().optional(),
                start_date: DATE_YMD.nullable().optional(),
                target_date: DATE_YMD.nullable().optional(),
                start_amount: z.number().min(0).max(RULE_AMOUNT_MAX).nullable().optional(),
            },
        },
        async (args) => {
            const kind = args.type === 'goal' ? (args.goal_type ?? 'savings') : null
            if (args.type !== 'goal' && (args.goal_type || args.goal_config)) {
                throw new Error('goal_type / goal_config need type "goal".')
            }
            if (args.amount == null && !(kind && ['runway', 'streak', 'savings_rate'].includes(kind))) {
                throw new Error(
                    'amount is required (only runway, streak and savings_rate goals take their target from goal_config).',
                )
            }
            const cfg = args.goal_config ?? {}
            if (kind === 'runway' && cfg.target_months == null)
                throw new Error('A runway goal needs goal_config.target_months.')
            if (kind === 'streak' && cfg.target_days == null)
                throw new Error('A streak goal needs goal_config.target_days.')
            if (kind === 'streak' && !args.tag_ids?.length)
                throw new Error('A streak goal needs tag_ids (the watched categories).')
            if (kind === 'savings_rate' && cfg.target_rate == null)
                throw new Error('A savings_rate goal needs goal_config.target_rate.')
            if (kind === 'savings' && !args.tag_ids?.length) throw new Error('A savings goal needs tag_ids.')
            return textResult(
                await api(token, '/budgets', {
                    method: 'POST',
                    body: JSON.stringify(args),
                }),
            )
        },
    )

    server.registerTool(
        'update_budget',
        {
            title: 'Update budget',
            description:
                'Update a budget by id. Only the fields you pass change (the rest keep their current values). The type cannot change. Limits: a changed amount/length/tag_ids/scope applies to the whole current period (spent still counts from its start; history kept); pass scope ({kind: "type"|"field_sum", type_id, field?}) to limit by type or numeric field, or scope: null with tag_ids to limit by tags; start_date (today or earlier, not before the previous settings ended) moves the start of the current period in place; saving a paused limit resumes it from start_date (default today). Goals: edited in place, progress is kept; the goal kind (goal_type) cannot change; amount is the target of savings and debt goals; goal_config changes the settings of runway (target_months, lookback_months), streak (target_days, daily_limit), debt (initial_paid) and savings_rate (target_rate), merged with the stored settings; start_date moves the day progress counts from.',
            inputSchema: {
                id: z.number().int(),
                amount: z.number().min(0.01).max(RULE_AMOUNT_MAX).optional(),
                goal_type: z
                    .enum(['savings', 'runway', 'streak', 'debt', 'savings_rate'])
                    .optional()
                    .describe('Cannot change; omit it'),
                goal_config: z
                    .object({
                        target_months: z.number().min(0.5).max(120).optional().describe('runway'),
                        lookback_months: z.number().int().min(1).max(24).optional().describe('runway'),
                        target_days: z.number().int().min(1).max(366).optional().describe('streak'),
                        daily_limit: z
                            .number()
                            .min(0)
                            .max(RULE_AMOUNT_MAX)
                            .optional()
                            .describe('streak: daily spending cap, 0 = no spending'),
                        initial_paid: z
                            .number()
                            .min(0)
                            .max(RULE_AMOUNT_MAX)
                            .nullable()
                            .optional()
                            .describe('debt: already paid before tracking'),
                        target_rate: z
                            .number()
                            .min(1)
                            .max(95)
                            .optional()
                            .describe('savings_rate: percent of monthly income'),
                    })
                    .nullable()
                    .optional()
                    .describe('Settings of the goal kind'),
                length: z.enum(['week', 'month', 'year']).optional(),
                tag_ids: z.array(z.number().int()).optional(),
                scope: budgetScopeInput,
                title: z.string().max(255).optional(),
                align_to_calendar: z.boolean().optional(),
                start_date: DATE_YMD.nullable().optional(),
                target_date: DATE_YMD.nullable().optional(),
                start_amount: z.number().min(0).max(RULE_AMOUNT_MAX).nullable().optional(),
            },
        },
        async ({ id, ...body }) =>
            textResult(
                await api(token, `/budgets/${id}`, {
                    // PATCH is partial on the backend: missing amount/length/tags come from the current period.
                    method: 'PATCH',
                    body: JSON.stringify(withChanges(body)),
                }),
            ),
    )

    server.registerTool(
        'delete_budget',
        {
            title: 'Delete budget',
            description: 'Delete a budget by id.',
            inputSchema: { id: z.number().int() },
        },
        async ({ id }) => textResult(await api(token, `/budgets/${id}`, { method: 'DELETE' })),
    )

    server.registerTool(
        'pause_budget',
        {
            title: 'Pause budget',
            description: 'Pause a budget by id.',
            inputSchema: { id: z.number().int() },
        },
        async ({ id }) => textResult(await api(token, `/budgets/${id}/pause`, { method: 'POST' })),
    )

    server.registerTool(
        'resume_budget',
        {
            title: 'Resume budget',
            description: 'Resume a paused budget by id.',
            inputSchema: { id: z.number().int() },
        },
        async ({ id }) => textResult(await api(token, `/budgets/${id}/resume`, { method: 'POST' })),
    )

    server.registerTool(
        'list_recurring',
        {
            title: 'List recurring',
            description: 'List recurring transaction rules.',
            inputSchema: {},
        },
        async () => textResult(unwrapList(await api(token, '/recurring-transactions'))),
    )

    // Recurring transfers: no fee / received amount on rules (the backend stores only the two sides).
    const transferBody = (row: {
        kind?: 'standard' | 'transfer'
        amount?: number
        from_tag_id?: number
        to_tag_id?: number
    }): Record<string, unknown> | null => {
        if (row.kind !== 'transfer') return null
        if (row.amount == null) throw new Error('A transfer needs an amount (positive).')
        if (row.from_tag_id == null || row.to_tag_id == null)
            throw new Error('A transfer needs from_tag_id and to_tag_id (account tags).')
        return {
            kind: 'transfer',
            amount: Math.abs(row.amount),
            from_tag_id: row.from_tag_id,
            to_tag_id: row.to_tag_id,
        }
    }

    server.registerTool(
        'create_recurring',
        {
            title: 'Create recurring',
            description:
                'Create a recurring rule. frequency: daily|weekly|monthly|yearly. Optional transaction_type_id and data (Period and Next charge are filled from the schedule when the type has those fields). A recurring transfer between two account tags: kind "transfer", positive amount, from_tag_id, to_tag_id (no tags/type).',
            inputSchema: {
                amount: signedAmount(RULE_AMOUNT_MAX),
                frequency: z.enum(['daily', 'weekly', 'monthly', 'yearly']),
                starts_at: isoDate(),
                note: z.string().max(255).optional(),
                ends_at: isoDate().nullable().optional(),
                active: z.boolean().optional(),
                tags: z.array(z.number().int()).optional(),
                ...transactionTypeInput,
                ...transferInput,
            },
        },
        async (args) => {
            const transfer = transferBody(args)
            const { kind: _kind, from_tag_id: _from, to_tag_id: _to, ...standard } = args
            return textResult(
                await api(token, '/recurring-transactions', {
                    method: 'POST',
                    body: JSON.stringify(
                        transfer
                            ? compactPayload({
                                  ...transfer,
                                  frequency: args.frequency,
                                  starts_at: args.starts_at,
                                  note: args.note,
                                  ends_at: args.ends_at,
                                  active: args.active,
                              })
                            : compactPayload({ ...standard, tags: args.tags ?? [] }),
                    ),
                }),
            )
        },
    )

    server.registerTool(
        'update_recurring',
        {
            title: 'Update recurring',
            description:
                'Update a recurring rule by id. Only the fields you pass change; tags: omit to keep, [] to clear; ends_at / transaction_type_id: null clears. Period and Next charge are filled from the schedule when the type has those fields.',
            inputSchema: {
                id: z.number().int(),
                amount: signedAmount(RULE_AMOUNT_MAX).optional(),
                frequency: z.enum(['daily', 'weekly', 'monthly', 'yearly']).optional(),
                starts_at: isoDate().optional(),
                note: z.string().max(255).optional(),
                ends_at: isoDate().nullable().optional(),
                active: z.boolean().optional(),
                tags: z.array(z.number().int()).optional(),
                ...transactionTypeInput,
                transaction_type_id: transactionTypeInput.transaction_type_id.describe(
                    'Transaction type id (list_transaction_types); null clears it',
                ),
                ...transferInput,
            },
        },
        async ({ id, ...args }) =>
            textResult(
                await api(token, `/recurring-transactions/${id}`, {
                    // PATCH + omitted keys (tags especially) leave stored values untouched.
                    method: 'PATCH',
                    body: JSON.stringify(withChanges(args)),
                }),
            ),
    )

    server.registerTool(
        'delete_recurring',
        {
            title: 'Delete recurring',
            description: 'Delete a recurring rule by id.',
            inputSchema: { id: z.number().int() },
        },
        async ({ id }) => textResult(await api(token, `/recurring-transactions/${id}`, { method: 'DELETE' })),
    )

    server.registerTool(
        'update_preferences',
        {
            title: 'Update preferences',
            description:
                "Update display preferences. Only the fields you pass change. moneyFormat is a number-format locale (de-DE 1.234,56 · uk-UA 1 234,56 · en-US 1,234.56 · de-CH 1'234.56 · en-IN 12,34,567.89), dateFormat is one of the app's date styles, decimals shows cents, timezone is an IANA name (Europe/Kyiv). Dates in tool input stay YYYY-MM-DD whatever dateFormat is.",
            inputSchema: {
                moneyFormat: z.enum(MONEY_FORMAT_LOCALES).optional(),
                dateFormat: z.enum(DATE_FORMAT_KEYS).optional(),
                decimals: z.boolean().optional(),
                timezone: z.string().max(64).optional().describe('IANA timezone, e.g. Europe/Kyiv'),
            },
        },
        async (args) =>
            textResult(
                await api(token, '/account/preferences', {
                    method: 'PATCH',
                    body: JSON.stringify(withChanges(args)),
                }),
            ),
    )

    server.registerTool(
        'export_account',
        {
            title: 'Export account',
            description:
                'Download the full account JSON export (profile, tags, transaction types, transactions, budgets and goals, recurring rules, metric trackers with readings).',
            inputSchema: {},
        },
        async () => textResult(await api(token, '/account/export')),
    )

    const cardConfigInput = {
        title: z.string().max(60).optional(),
        type: z
            .string()
            .optional()
            .describe('Transaction type name or id (needed for field metrics, field filters and field split)'),
        tags: z
            .array(z.union([z.string(), z.number().int()]))
            .max(10)
            .optional()
            .describe('Tag titles or ids (child tags included)'),
        filters: z
            .record(z.string(), z.union([z.string(), z.number(), z.boolean()]))
            .optional()
            .describe('Field key = value, e.g. { station: "WOG" }'),
        metric: z.string().optional().describe('amount (default), a number field key, or fields (stat only)'),
        agg: z.enum(['sum', 'avg', 'count', 'min', 'max']).optional(),
        flow: z
            .enum(['expense', 'income', 'all'])
            .optional()
            .describe('expense is the default for amount, all for fields'),
        split: z.string().optional().describe('chart/pie: tag or a field key (e.g. station)'),
        chart: z.enum(['line', 'bar']).optional(),
    }
    const periodInput = {
        period: z.enum(PERIOD_PRESETS).optional(),
        from: isoDate().optional(),
        to: isoDate().optional(),
    }
    const periodQuery = (args: { period?: string; from?: string; to?: string }) => {
        const query = new URLSearchParams()
        if (args.period) query.set('period', args.period)
        if (args.from) query.set('from', args.from)
        if (args.to) query.set('to', args.to)
        const text = query.toString()
        return text ? '?' + text : ''
    }

    type CardRecord = {
        id: number
        key?: string
        kind: string
        builtin?: boolean
        size?: string
        config?: Record<string, unknown> | null
    }

    server.registerTool(
        'update_dashboard_card',
        {
            title: 'Update dashboard card',
            description:
                'Change one of Analytics → My cards. card: id, or a built-in widget kind (forecast, insights, top_spending_tags, recurring, largest_expenses, account_balances). Only the fields you pass change: a custom stat/chart/pie card keeps its other settings (they are merged with the stored config); kind can switch a custom card between stat, chart and pie. Built-in widgets and metric tracker cards only change size (edit a tracker with update_metric_tracker).',
            inputSchema: {
                card: cardRef,
                kind: z.enum(['stat', 'chart', 'pie']).optional(),
                ...cardConfigInput,
                size: z.enum(['S', 'M', 'L']).optional(),
                ...periodInput,
            },
        },
        async ({ card, period, from, to, ...changes }) => {
            const payload: Record<string, unknown> = compactPayload(changes)
            if (Object.keys(payload).length === 0)
                throw new Error('Nothing to update: pass at least one field to change.')

            const configKeys = Object.keys(cardConfigInput)
            if (configKeys.some((key) => key in payload)) {
                const cards = (await api(token, '/dashboard-cards' + periodQuery({ period, from, to }))) as CardRecord[]
                const current = (Array.isArray(cards) ? cards : []).find(
                    (item) => String(item.id) === String(card) || item.key === card,
                )
                if (!current) throw new Error('Card ' + card + ' not found (see list_dashboard_cards).')
                if (!current.builtin && current.kind !== 'metric_tracker') {
                    // The API rebuilds the config from what is sent, so send the stored config with the changes.
                    const stored = { ...(current.config ?? {}) } as Record<string, unknown>
                    if (Array.isArray(stored.tag_ids) && !('tags' in payload)) {
                        payload.tags = stored.tag_ids
                    }
                    for (const key of [...configKeys, 'type_id']) {
                        if (!(key in payload) && stored[key] !== undefined && stored[key] !== null)
                            payload[key] = stored[key]
                    }
                    // A changed type replaces the stored type_id.
                    if ('type' in changes) delete payload.type_id
                }
            }

            return textResult(
                await api(token, '/dashboard-cards/' + card + periodQuery({ period, from, to }), {
                    method: 'PATCH',
                    body: JSON.stringify(payload),
                }),
            )
        },
    )

    server.registerTool(
        'reorder_dashboard_cards',
        {
            title: 'Reorder dashboard cards',
            description:
                'Set the order of Analytics → My cards. cards: ids and/or built-in widget kinds, in the wanted order; cards left out keep their relative order after the listed ones.',
            inputSchema: {
                cards: z.array(cardRef).min(1).max(60),
                ...periodInput,
            },
        },
        async ({ cards, period, from, to }) => {
            await api(token, '/dashboard-cards/order', { method: 'PUT', body: JSON.stringify({ ids: cards }) })
            return textResult(await api(token, '/dashboard-cards' + periodQuery({ period, from, to })))
        },
    )

    server.registerTool(
        'preview_dashboard_card',
        {
            title: 'Preview dashboard card',
            description:
                'Compute the numbers of a stat, chart or pie card without saving it (same settings as add_dashboard_card), for a period (default this_month, or from/to).',
            inputSchema: {
                kind: z.enum(['stat', 'chart', 'pie']),
                ...cardConfigInput,
                size: z.enum(['S', 'M', 'L']).optional(),
                ...periodInput,
            },
        },
        async ({ period, from, to, ...config }) =>
            textResult(
                await api(token, '/dashboard-cards/preview' + periodQuery({ period, from, to }), {
                    method: 'POST',
                    body: JSON.stringify(compactPayload(config)),
                }),
            ),
    )

    // Metric trackers: meter readings (kWh, km) or snapshots (savings, investments), each shown as a My cards card.
    const metricTrackerFields = {
        title: z.string().min(1).max(100),
        unit: z.string().min(1).max(24).describe('e.g. kWh, km, kg, USD'),
        mode: z
            .enum(['meter', 'snapshot'])
            .optional()
            .describe('meter (default): counts what was used between readings; snapshot: a value at a date'),
        tag_id: z
            .number()
            .int()
            .nullable()
            .optional()
            .describe('Category tag whose expenses give a meter its cost per unit; null unlinks'),
    }

    server.registerTool(
        'list_metric_trackers',
        {
            title: 'List metric trackers',
            description:
                'Metric trackers with id, title, unit, mode (meter|snapshot), linked category tag_id, card_id, latest numbers (value, date, previous, change, change_pct, cost per unit for meters) and readings newest first (id, value, recorded_at, note, delta from the reading before).',
            inputSchema: {},
        },
        async () => textResult(await api(token, '/metric-trackers')),
    )

    server.registerTool(
        'create_metric_tracker',
        {
            title: 'Create metric tracker',
            description:
                'Create a metric tracker (up to 30): a meter (kWh, km: usage between readings) or a snapshot (a value at a date). It gets its own card in Analytics → My cards. Optional tag_id links a category tag (cost per unit for a meter).',
            inputSchema: { ...metricTrackerFields, size: z.enum(['S', 'M', 'L']).optional() },
        },
        async (args) =>
            textResult(
                await api(token, '/metric-trackers', { method: 'POST', body: JSON.stringify(compactPayload(args)) }),
            ),
    )

    server.registerTool(
        'update_metric_tracker',
        {
            title: 'Update metric tracker',
            description:
                'Update a metric tracker by id. Only the fields you pass change; tag_id: null unlinks the category tag.',
            inputSchema: {
                id: z.number().int(),
                title: metricTrackerFields.title.optional(),
                unit: metricTrackerFields.unit.optional(),
                mode: metricTrackerFields.mode,
                tag_id: metricTrackerFields.tag_id,
            },
        },
        async ({ id, ...body }) =>
            textResult(
                await api(token, '/metric-trackers/' + id, {
                    method: 'PATCH',
                    body: JSON.stringify(withChanges(body)),
                }),
            ),
    )

    server.registerTool(
        'delete_metric_tracker',
        {
            title: 'Delete metric tracker',
            description:
                'Delete a metric tracker by id, with all its readings and its Analytics card. Permanent: confirm with the user first.',
            inputSchema: { id: z.number().int() },
        },
        async ({ id }) => textResult(await api(token, '/metric-trackers/' + id, { method: 'DELETE' })),
    )

    server.registerTool(
        'add_metric_reading',
        {
            title: 'Add metric reading',
            description:
                'Log a reading of a metric tracker: value and date (YYYY-MM-DD), optional note. To log readings together with a transaction, metric_readings on create_transaction / update_transaction also works.',
            inputSchema: {
                tracker_id: z.number().int(),
                value: z.number().min(-99_999_999_999.9999).max(99_999_999_999.9999),
                recorded_at: DATE_YMD,
                note: z.string().max(255).nullable().optional(),
            },
        },
        async ({ tracker_id, ...body }) =>
            textResult(
                await api(token, '/metric-trackers/' + tracker_id + '/readings', {
                    method: 'POST',
                    body: JSON.stringify(compactPayload(body)),
                }),
            ),
    )

    server.registerTool(
        'delete_metric_reading',
        {
            title: 'Delete metric reading',
            description: 'Delete one reading of a metric tracker (reading ids are in list_metric_trackers). Permanent.',
            inputSchema: { tracker_id: z.number().int(), reading_id: z.number().int() },
        },
        async ({ tracker_id, reading_id }) =>
            textResult(
                await api(token, '/metric-trackers/' + tracker_id + '/readings/' + reading_id, { method: 'DELETE' }),
            ),
    )

    server.registerTool(
        'get_wallet_webhook_status',
        {
            title: 'Wallet webhook status',
            description:
                'Read-only status of the personal wallet webhook (Apple Pay via iOS Shortcuts, Google Wallet via MacroDroid / Tasker): configured, enabled, default_account_tag_id, auto_match_tags, last_received_at, received_count. Never returns or creates the webhook token.',
            inputSchema: {},
        },
        async () => {
            const status = (await api(token, '/wallet-webhook')) as Record<string, unknown>
            const { token_prefix: _prefix, webhook_url_base: _base, ...safe } = status ?? {}
            return textResult(safe)
        },
    )

    return server
}

// Manual Express setup (not createMcpExpressApp): default express.json() is 100kb,
// which rejects base64 attachment tool calls with 413 and looks like a hang in the client.
const app = express()
app.set('trust proxy', /^\d+$/.test(TRUST_PROXY) ? Number(TRUST_PROXY) : TRUST_PROXY === 'false' ? false : TRUST_PROXY)

app.use(express.json({ limit: JSON_BODY_LIMIT }))
app.use(express.urlencoded({ extended: false, limit: JSON_BODY_LIMIT }))
app.use(hostHeaderValidation(ALLOWED_HOSTS))
registerOAuthRoutes(app)

/** compactPayload for partial updates: refuses an empty change instead of sending a no-op request. */
function withChanges<T extends Record<string, unknown>>(fields: T): Record<string, unknown> {
    const out = compactPayload(fields)
    if (Object.keys(out).length === 0) throw new Error('Nothing to update: pass at least one field to change.')
    return out
}

function normalizeBase64(input: string): string {
    const trimmed = input.trim()
    const dataUrl = /^data:[^;]+;base64,([\s\S]+)$/.exec(trimmed)
    return (dataUrl?.[1] ?? trimmed).replace(/\s+/g, '')
}

function isBlockedAttachmentHost(hostname: string): boolean {
    const host = hostname.toLowerCase().replace(/\.$/, '')
    if (
        host === 'localhost' ||
        host.endsWith('.localhost') ||
        host === 'metadata.google.internal' ||
        host.endsWith('.internal') ||
        host.endsWith('.local')
    ) {
        return true
    }

    const ipv4 = /^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/.exec(host)
    if (ipv4) {
        const parts = ipv4.slice(1).map(Number)
        if (parts.some((n) => n > 255)) return true
        const [a = 0, b = 0] = parts
        if (a === 10 || a === 127 || a === 0) return true
        if (a === 169 && b === 254) return true
        if (a === 172 && b >= 16 && b <= 31) return true
        if (a === 192 && b === 168) return true
        if (a === 100 && b >= 64 && b <= 127) return true // carrier-grade NAT
        return false
    }

    // Bracketed or bare IPv6 literals — block loopback / ULA / link-local conservatively.
    if (host.includes(':')) {
        const h = host.replace(/^\[|\]$/g, '')
        if (h === '::1' || h.startsWith('fc') || h.startsWith('fd') || h.startsWith('fe80')) return true
        return true // reject all raw IPv6 for attach downloads
    }

    return false
}

function assertSafeAttachmentUrl(raw: string, base?: URL): URL {
    let url: URL
    try {
        url = base ? new URL(raw, base) : new URL(raw)
    } catch {
        throw new Error('Invalid source_url.')
    }
    if (url.protocol !== 'https:') {
        throw new Error('source_url must use https.')
    }
    if (url.username || url.password) {
        throw new Error('source_url must not include credentials.')
    }
    if (isBlockedAttachmentHost(url.hostname)) {
        throw new Error('source_url host is not allowed.')
    }
    return url
}

function sniffAttachmentMime(buf: Buffer): AttachmentMime | null {
    if (buf.length >= 3 && buf[0] === 0xff && buf[1] === 0xd8 && buf[2] === 0xff) return 'image/jpeg'
    if (
        buf.length >= 8 &&
        buf[0] === 0x89 &&
        buf[1] === 0x50 &&
        buf[2] === 0x4e &&
        buf[3] === 0x47 &&
        buf[4] === 0x0d &&
        buf[5] === 0x0a &&
        buf[6] === 0x1a &&
        buf[7] === 0x0a
    ) {
        return 'image/png'
    }
    if (buf.length >= 12 && buf.toString('ascii', 0, 4) === 'RIFF' && buf.toString('ascii', 8, 12) === 'WEBP') {
        return 'image/webp'
    }
    if (buf.length >= 5 && buf.toString('ascii', 0, 5) === '%PDF-') return 'application/pdf'
    if (
        buf.length >= 12 &&
        buf.toString('ascii', 4, 8) === 'ftyp' &&
        ['heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'mif1', 'msf1'].includes(buf.toString('ascii', 8, 12))
    ) {
        return 'image/heic'
    }
    return null
}

function mimeFromContentType(header: string | null): AttachmentMime | null {
    if (!header) return null
    const raw = header.split(';', 1)[0]?.trim().toLowerCase()
    return (ATTACHMENT_MIMES as readonly string[]).includes(raw || '') ? (raw as AttachmentMime) : null
}

function nameFromUrlPath(url: URL): string {
    const base = url.pathname.split('/').filter(Boolean).pop() || 'attachment'
    try {
        return decodeURIComponent(base).slice(0, 255) || 'attachment'
    } catch {
        return base.slice(0, 255) || 'attachment'
    }
}

async function fetchAttachmentFromUrl(sourceUrl: string): Promise<{
    buffer: Buffer
    name: string
    mime: AttachmentMime
}> {
    let url = assertSafeAttachmentUrl(sourceUrl)

    for (let hop = 0; hop < 4; hop++) {
        const response = await fetch(url, {
            method: 'GET',
            redirect: 'manual',
            signal: AbortSignal.timeout(60_000),
            headers: {
                Accept: `${ATTACHMENT_MIMES.join(',')},*/*`,
            },
        })

        if ([301, 302, 303, 307, 308].includes(response.status)) {
            const location = response.headers.get('location')
            if (!location) throw new Error('source_url redirect missing Location.')
            url = assertSafeAttachmentUrl(location, url)
            continue
        }

        if (!response.ok) {
            throw new Error(`Failed to download source_url (HTTP ${response.status}).`)
        }

        const contentLength = response.headers.get('content-length')
        if (contentLength && Number(contentLength) > MAX_ATTACHMENT_BYTES) {
            throw new Error('File too large! Max 8 MB decoded.')
        }

        const ab = await response.arrayBuffer()
        if (ab.byteLength === 0) throw new Error('source_url returned an empty file.')
        if (ab.byteLength > MAX_ATTACHMENT_BYTES) {
            throw new Error('File too large! Max 8 MB decoded.')
        }

        const buffer = Buffer.from(ab)
        const nameHint = nameFromContentDisposition(response.headers.get('content-disposition'))
        const typeHint = mimeFromContentType(response.headers.get('content-type'))

        const sniffed = sniffAttachmentMime(buffer)
        const mime = sniffed || typeHint
        if (!mime) {
            throw new Error(`Could not detect file type. Only ${ATTACHMENT_LABEL} are allowed.`)
        }

        const name = (nameHint || nameFromUrlPath(url)).slice(0, 255)
        return { buffer, name, mime }
    }

    throw new Error('source_url redirected too many times.')
}

const TOOL_NAMES: string[] = []
createServer(null, (name) => TOOL_NAMES.push(name)).close()

app.get('/', (_req, res) => {
    res.json({
        name: 'fundsflow-mcp',
        version: MCP_VERSION,
        title: 'FundsFlow',
        description:
            'Personal finance via FundsFlow: transactions (splits, transfers with fees/exchange), account tags, transaction types with custom fields, budgets and goals, metric trackers, Analytics cards, recurring, attachments, and account export.',
        websiteUrl: MCP_WEBSITE_URL,
        icons: MCP_ICONS,
        mcp: '/mcp',
        tools: TOOL_NAMES,
        oauth: {
            client_id: oauthClientId,
            authorization_endpoint: `${oauthPublicBase}/oauth/authorize`,
            token_endpoint: `${oauthPublicBase}/oauth/token`,
            scopes: ['mcp'],
            token_endpoint_auth_method: oauthClientSecret ? 'client_secret_post' : 'none',
        },
    })
})

const TOKEN_CHECK_TTL_MS = 60_000
const tokenChecks = new Map<string, { valid: boolean; expiresAt: number }>()

async function isTokenValid(token: string): Promise<boolean> {
    const key = createHash('sha256').update(token).digest('hex')
    const now = Date.now()
    const cached = tokenChecks.get(key)
    if (cached && cached.expiresAt > now) return cached.valid

    let valid: boolean
    try {
        const response = await fetch(`${API_URL}/auth/me`, {
            headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
            signal: AbortSignal.timeout(10_000),
        })
        // Only a definite 401 means "re-auth"; backend hiccups should not log users out.
        valid = response.status !== 401
        if (!valid || response.ok) tokenChecks.set(key, { valid, expiresAt: now + TOKEN_CHECK_TTL_MS })
    } catch {
        return true
    }

    if (tokenChecks.size > 5000) {
        for (const [k, row] of tokenChecks) if (row.expiresAt <= now) tokenChecks.delete(k)
    }
    return valid
}

function isPublicMcpMethod(body: unknown): boolean {
    if (!body || typeof body !== 'object' || !('method' in body)) return false
    const method = String((body as { method: unknown }).method)
    return (
        method === 'initialize' ||
        method === 'notifications/initialized' ||
        method === 'tools/list' ||
        method === 'ping'
    )
}

app.post('/mcp', async (req: Request, res: Response) => {
    const userToken = resolveUserToken(req)

    // Before any backend call: a runaway client should cost us a map lookup, not an API request.
    const limited = rateLimiter.check(
        userToken
            ? `token:${createHash('sha256').update(userToken).digest('hex')}`
            : `ip:${req.ip || req.socket.remoteAddress || 'unknown'}`,
    )
    if (!limited.ok) {
        res.status(429)
            .set('Retry-After', String(limited.retryAfterSeconds))
            .json({
                jsonrpc: '2.0',
                error: {
                    code: -32029,
                    message: `Rate limit exceeded: at most ${RATE_LIMIT_PER_MIN} requests per minute. Retry in ${limited.retryAfterSeconds} s.`,
                    data: { retry_after_seconds: limited.retryAfterSeconds },
                },
                id: req.body?.id ?? null,
            })
        return
    }

    let token: string | null = userToken
    if (!token && ENV_TOKEN && hasMcpKey(req)) {
        token = ENV_TOKEN
    }

    // Keep discovery public so adding the MCP URL does not force OAuth.
    // Tool calls still need Authorization: Bearer or ?token= (Settings → Copy connection URL).
    if (!token && !isPublicMcpMethod(req.body)) {
        unauthorizedMcp(res, req.body?.id ?? null)
        return
    }

    // A revoked/expired token must surface as HTTP 401 so clients re-run OAuth,
    // instead of every tool call failing with an opaque tool error.
    if (userToken && !isPublicMcpMethod(req.body) && !(await isTokenValid(userToken))) {
        unauthorizedMcp(res, req.body?.id ?? null)
        return
    }

    const server = createServer(token)
    try {
        const transport = new StreamableHTTPServerTransport({
            sessionIdGenerator: undefined,
        })
        // Register before handling: a client that disconnects mid-request would
        // otherwise never trigger cleanup.
        res.on('close', () => {
            transport.close()
            server.close()
        })
        await server.connect(transport)
        await transport.handleRequest(req, res, req.body)
    } catch (error) {
        console.error('MCP request failed:', error)
        if (!res.headersSent) {
            res.status(500).json({
                jsonrpc: '2.0',
                error: { code: -32603, message: 'Internal server error' },
                id: null,
            })
        }
    }
})

app.get('/mcp', (_req, res) => {
    res.status(405).json({
        jsonrpc: '2.0',
        error: { code: -32000, message: 'Method not allowed. Use POST.' },
        id: null,
    })
})

app.delete('/mcp', (_req, res) => {
    res.status(405).json({
        jsonrpc: '2.0',
        error: { code: -32000, message: 'Method not allowed.' },
        id: null,
    })
})

app.listen(PORT, HOST, () => {
    console.log(`FundsFlow MCP listening on http://${HOST}:${PORT}/mcp`)
    console.log(`OAuth authorize: ${oauthPublicBase}/oauth/authorize`)
    console.log(`API: ${API_URL}`)
    console.log(`Tools: ${TOOL_NAMES.length}`)
    if (ENV_TOKEN && !MCP_KEY) {
        console.warn('FUNDSFLOW_TOKEN fallback is limited to direct loopback clients; set MCP_KEY to use it remotely.')
    }
})
