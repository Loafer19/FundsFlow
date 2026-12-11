import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js'
import { StreamableHTTPServerTransport } from '@modelcontextprotocol/sdk/server/streamableHttp.js'
import { hostHeaderValidation } from '@modelcontextprotocol/sdk/server/middleware/hostHeaderValidation.js'
import { createHash, timingSafeEqual } from 'node:crypto'
import express, { type Request, type Response } from 'express'
import { z } from 'zod'
import {
    computeTagBalances,
    filterTransactions,
    flowTotals,
    resolvePeriod,
    resolveTypeId,
    todayInTimeZone,
    type PeriodPreset,
    type TagRecord,
    type TransactionRecord,
} from './analytics.ts'
import { createRateLimiter, formatApiError, nameFromContentDisposition, unwrapList } from './util.ts'
import { oauthClientId, oauthClientSecret, oauthPublicBase, registerOAuthRoutes, unauthorizedMcp } from './oauth.ts'

/** 8 MB file → ~10.7 MB base64; leave headroom for JSON-RPC envelope. */
const JSON_BODY_LIMIT = '12mb'
const MAX_ATTACHMENT_BYTES = 8 * 1024 * 1024
const MAX_ATTACHMENT_BASE64_CHARS = Math.ceil((MAX_ATTACHMENT_BYTES * 4) / 3) + 4096
const BULK_MAX_ITEMS = 50
const LIST_DEFAULT_LIMIT = 50
const LIST_MAX_LIMIT = 500
// Mirrors backend TransactionAttachmentRules (the API re-checks every file; HEIC/HEIF become JPEG there).
const ATTACHMENT_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif', 'application/pdf'] as const
const ATTACHMENT_LABEL = 'JPEG, PNG, WebP, HEIC and PDF'
// Copy of App\Support\TransactionFields::TYPES (separate service; keep in step).
const TYPE_FIELD_KINDS = ['number', 'rating', 'duration', 'boolean', 'select', 'multiselect', 'text', 'date', 'computed'] as const
type AttachmentMime = (typeof ATTACHMENT_MIMES)[number]

const MCP_VERSION = '1.7.0'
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
    z.number().min(-max).max(max).refine((value) => value !== 0, { message: 'amount must not be 0' })
const isoDate = () => z.iso.date()
const uniqueIds = (schema: z.ZodArray<z.ZodNumber>) =>
    schema.refine((ids) => new Set(ids).size === ids.length, { message: 'ids must be unique' })

const SERVER_INSTRUCTIONS = [
    'FundsFlow is the user\'s personal finance tracker.',
    '- Call get_me first: it returns today (in the user\'s timezone) and their date/number format preferences. Show dates and amounts to the user in that format.',
    '- Dates you send are always YYYY-MM-DD, whatever the user\'s display format is.',
    '- Amounts are plain numbers without a currency, signed: negative = expense, positive = income, never 0. Budget limits and goals use positive amounts.',
    '- For totals, trends or "how much did I spend" use get_period_summary, get_tag_balances or analyze_transaction_type. list_transactions is newest first and paged with limit/offset; do not page through it to add things up.',
    '- Tags are ids from list_tags (a parent tag includes its children). Archived tags stay on old records but must not be added to new ones.',
    '- update_* tools are partial: only the fields you pass change. For tags (tags on transactions and recurring rules, tag_ids on budgets) omitting keeps the current ones, an explicit [] clears them.',
    '- Bulk tools take up to 50 items and are all-or-nothing. Prefer them for many rows.',
    '- delete_tag and delete_transaction_type archive (restore_* undoes it); delete_transaction, delete_budget, delete_recurring and attachment deletes are permanent: confirm with the user first.',
].join('\n')

function createServer(token: string | null, onTool?: (name: string) => void) {
    const server = new McpServer(
        {
            name: 'fundsflow',
            version: MCP_VERSION,
            title: 'FundsFlow',
            description: 'Personal finance via FundsFlow: transactions, transaction types with custom fields, tags, budgets, recurring, attachments, and account export.',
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
            description: 'The signed-in user: id, name, email, today (YYYY-MM-DD in their timezone), preferences (moneyFormat, dateFormat, decimals, timezone) and the linked sign-in providers.',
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
            description: 'Load tags, transaction types, transactions, budgets, and recurring rules in one request.',
            inputSchema: {},
        },
        async () => textResult(await api(token, '/bootstrap')),
    )

    server.registerTool(
        'list_tags',
        {
            title: 'List tags',
            description: 'List tags for the account, including archived ones (archived_at set). Archived tags stay on old transactions but should not be added to new ones. role is category or account; accounts (cards, cash, jars) have initial_balance and are the ends of transfers.',
            inputSchema: {},
        },
        async () => textResult(unwrapList(await api(token, '/tags'))),
    )

    server.registerTool(
        'create_tag',
        {
            title: 'Create tag',
            description: 'Create a tag. emoji is required (can be a single emoji character). role: category (default; what money is for) or account (a card, cash or a jar: has a balance and can send/receive transfers). initial_balance (accounts only, may be negative) is the money on it before its first transaction.',
            inputSchema: {
                title: z.string().max(255),
                emoji: z.string().max(255),
                role: z.enum(['category', 'account']).default('category'),
                initial_balance: z.number().nullable().optional().describe('Accounts only; signed'),
                parent_id: z.number().int().nullable().optional(),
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
                    }),
                }),
            ),
    )

    server.registerTool(
        'update_tag',
        {
            title: 'Update tag',
            description: 'Update a tag by id. Only the fields you pass change; parent_id: omit to keep, null makes it a top-level tag. role category|account; initial_balance (accounts only, null clears; switching to category clears it).',
            inputSchema: {
                id: z.number().int(),
                title: z.string().max(255).optional(),
                emoji: z.string().max(255).optional(),
                role: z.enum(['category', 'account']).optional(),
                initial_balance: z.number().nullable().optional(),
                parent_id: z.number().int().nullable().optional(),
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
            description: 'Archive a tag by id (soft-delete). Child tags are archived with it. Transactions keep the tag. Use restore_tag to bring it back (children stay archived).',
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
            description:
                `List transactions, newest first (by date). Optional period (or from/to YYYY-MM-DD), type (name or id) and tag_ids (a parent includes its children) filter the list. Returns {total, returned, offset, transactions}: total is the number matching the filters; limit (default ${LIST_DEFAULT_LIMIT}, max ${LIST_MAX_LIMIT}) and offset page through them. For sums and trends use get_period_summary / get_tag_balances instead.`,
            inputSchema: {
                period: z.enum(PERIOD_PRESETS).optional().describe('Ignored when from/to are set.'),
                from: isoDate().optional(),
                to: isoDate().optional(),
                type: z.union([z.string(), z.number()]).optional().describe('Type name or id from list_transaction_types.'),
                tag_ids: z.array(z.number().int()).optional().describe('A parent tag includes its child tags.'),
                limit: z.number().int().min(1).max(LIST_MAX_LIMIT).default(LIST_DEFAULT_LIMIT).describe(`How many to return (default ${LIST_DEFAULT_LIMIT}).`),
                offset: z.number().int().min(0).default(0).describe('Skip this many of the newest matches (for the next page).'),
            },
        },
        async ({ period, from, to, type, tag_ids, limit, offset }) => {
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

            return textResult({
                total: rows.length,
                returned: Math.max(0, Math.min(limit, rows.length - offset)),
                offset,
                transactions: rows.slice(offset, offset + limit),
            })
        },
    )

    // Transaction types (custom fields such as Fuel: liters, price per liter, a computed total).
    const typeFieldSchema = z.object({
        key: z.string().max(32).optional().describe('Stable key of an existing field; omit for a new field (made from the label). Renaming the label keeps the key and values'),
        label: z.string().min(1).max(64),
        type: z.enum(TYPE_FIELD_KINDS),
        required: z.boolean().optional(),
        hidden: z.boolean().optional().describe('Hidden = removed: its values stay on old transactions'),
        unit: z.string().max(16).optional().describe('number / computed: e.g. l, km, ₴'),
        min: z.number().optional(),
        max: z.number().optional().describe('number: max value; rating: scale 3, 5 or 10'),
        options: z.array(z.string().max(48)).max(60).optional().describe('select / multiselect options'),
        formula: z.string().max(200).optional().describe('computed: field keys, numbers, + - * / and parentheses, e.g. liters * price_per_liter'),
        fill_amount: z.boolean().optional().describe('computed: the result fills the transaction amount (one per type)'),
    })
    const typeInputSchema = {
        name: z.string().min(1).max(64),
        emoji: z.string().max(32).optional(),
        color: z.string().regex(/^#[0-9a-fA-F]{6}$/).optional(),
        fields: z.array(typeFieldSchema).max(30).describe('Up to 30 fields, hidden ones included; order = display order'),
        default_tag_ids: z.array(z.number().int()).max(10).optional().describe('Tags added to every new transaction of this type'),
    }

    server.registerTool(
        'list_transaction_types',
        {
            title: 'List transaction types',
            description: 'List transaction types with their field schemas (keys, kinds, units, options, formulas), including archived ones (archived_at set).',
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
            description: 'Create a transaction type with custom fields. Kinds: number, rating, duration (minutes), boolean, select (one of), multiselect (several of), text, date, computed (formula over number/rating/duration/boolean keys; fill_amount writes the result to the amount).',
            inputSchema: typeInputSchema,
        },
        async (args) => textResult(await api(token, '/transaction-types', { method: 'POST', body: JSON.stringify(compactPayload(args)) })),
    )

    server.registerTool(
        'update_transaction_type',
        {
            title: 'Update transaction type',
            description: 'Update a transaction type by id. Send the whole fields list with the keys of existing fields; a field left out is kept hidden (its values stay).',
            inputSchema: { id: z.number().int(), ...typeInputSchema, name: typeInputSchema.name.optional(), fields: typeInputSchema.fields.optional() },
        },
        async ({ id, ...body }) =>
            textResult(await api(token, `/transaction-types/${id}`, { method: 'PATCH', body: JSON.stringify(compactPayload(body)) })),
    )

    server.registerTool(
        'delete_transaction_type',
        {
            title: 'Archive transaction type',
            description: 'Archive a transaction type by id: it leaves pickers and the assistant; its transactions keep the type and values.',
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
                type: z.union([z.string(), z.number()]).optional().describe('Type name or id from list_transaction_types.'),
                tag_ids: z.array(z.number().int()).optional().describe('Only return these tag rows (parents still include children in the numbers).'),
                include_zero: z.boolean().optional().describe('Default true, like the Analytics card. Set false to hide zero-net tags.'),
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
                type: z.union([z.string(), z.number()]).optional().describe('Type name or id from list_transaction_types.'),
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
        'list_dashboard_cards',
        {
            title: 'List dashboard cards',
            description:
                'The user\'s own Analytics "My cards" in order, with id, kind (stat, chart, pie), size (S, M, L), config and current numbers for a period (default this_month, or from/to YYYY-MM-DD).',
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
                'Add a card to Analytics → My cards. kind stat = one number (agg of amount or a number field; metric "fields" = every number field of the type) vs the previous period; chart = metric over time, line or bar, optional split by "tag" or a field key (max 6 series), e.g. avg price_per_liter split by station; pie = share by "tag" or a field key (split required). The period follows the Analytics date picker.',
            inputSchema: {
                kind: z.enum(['stat', 'chart', 'pie']),
                title: z.string().max(60).optional(),
                type: z.string().optional().describe('Transaction type name or id (needed for field metrics, field filters and field split)'),
                tags: z.array(z.union([z.string(), z.number().int()])).max(10).optional().describe('Tag titles or ids (child tags included)'),
                filters: z
                    .record(z.string(), z.union([z.string(), z.number(), z.boolean()]))
                    .optional()
                    .describe('Field key = value, e.g. { station: "WOG" }'),
                metric: z.string().optional().describe('amount (default), a number field key, or fields (stat only)'),
                agg: z.enum(['sum', 'avg', 'count', 'min', 'max']).optional(),
                flow: z.enum(['expense', 'income', 'all']).optional().describe('expense is the default for amount, all for fields'),
                split: z.string().optional().describe('chart/pie: tag or a field key (e.g. station)'),
                chart: z.enum(['line', 'bar']).optional(),
                size: z.enum(['S', 'M', 'L']).optional(),
            },
        },
        async (args) => textResult(await api(token, '/dashboard-cards', { method: 'POST', body: JSON.stringify(compactPayload(args)) })),
    )

    server.registerTool(
        'remove_dashboard_card',
        {
            title: 'Remove dashboard card',
            description: 'Remove one of My cards by id (list_dashboard_cards).',
            inputSchema: { id: z.number().int() },
        },
        async ({ id }) => textResult(await api(token, `/dashboard-cards/${id}`, { method: 'DELETE' })),
    )

    const transactionTypeInput = {
        transaction_type_id: z.number().int().nullable().optional().describe('Transaction type id (list_transaction_types)'),
        data: z
            .record(z.string(), z.unknown())
            .optional()
            .describe('Field values by key: numbers in the field unit, rating int, duration minutes, boolean, select option, multiselect list, date YYYY-MM-DD. Computed fields are filled by the app'),
        add_options: z.boolean().optional().describe('Unknown select values become new options instead of an error'),
    }

    // Transfers move money between two account tags (role "account"): one row, amount > 0, no tags or type.
    const transferInput = {
        kind: z.enum(['standard', 'transfer']).optional().describe('transfer = move money between two account tags (from_tag_id → to_tag_id, positive amount, no tags/type). Default standard'),
        from_tag_id: z.number().int().optional().describe('transfer only: the account tag the money leaves'),
        to_tag_id: z.number().int().optional().describe('transfer only: the account tag the money arrives on'),
    }

    // A transfer sends only its own fields; a standard row never carries from/to.
    const transferBody = (row: {
        kind?: 'standard' | 'transfer'
        amount?: number
        from_tag_id?: number
        to_tag_id?: number
    }): Record<string, unknown> | null => {
        if (row.kind !== 'transfer') return null
        if (row.amount == null) throw new Error('A transfer needs an amount (positive).')
        if (row.from_tag_id == null || row.to_tag_id == null) throw new Error('A transfer needs from_tag_id and to_tag_id (account tags).')
        return { kind: 'transfer', amount: Math.abs(row.amount), from_tag_id: row.from_tag_id, to_tag_id: row.to_tag_id }
    }

    const transactionInputSchema = {
        amount: signedAmount(TX_AMOUNT_MAX).optional().describe('Signed; may be omitted when the type has a computed field that fills the amount (then an expense)'),
        at: isoDate().describe('Date, YYYY-MM-DD'),
        note: z.string().max(255).optional(),
        tags: z.array(z.number().int()).optional().describe('Tag ids (list_tags). Omit for none'),
        ...transactionTypeInput,
        ...transferInput,
    }
    // Update variant: every field optional (the API treats PATCH as partial); null clears the type.
    const transactionUpdateFields = {
        amount: signedAmount(TX_AMOUNT_MAX).optional().describe('Signed. Omit to keep it (or let a fill-amount field recompute it when data changes)'),
        at: isoDate().optional().describe('Date, YYYY-MM-DD. Omit to keep it'),
        note: z.string().max(255).optional().describe('Omit to keep it'),
        tags: z.array(z.number().int()).optional().describe('Tag ids. Omit to keep the current tags; [] clears them'),
        transaction_type_id: transactionTypeInput.transaction_type_id.describe('Transaction type id (list_transaction_types); null clears it'),
        data: transactionTypeInput.data,
        add_options: transactionTypeInput.add_options,
    }

    server.registerTool(
        'create_transaction',
        {
            title: 'Create transaction',
            description:
                'Create a transaction. Amount is signed: negative expense, positive income. Date YYYY-MM-DD. Source will be recorded as mcp. For many rows prefer create_transactions. A move between two of the user\'s own accounts (card → cash, card → savings jar) is a transfer: kind "transfer", a positive amount, from_tag_id and to_tag_id (account tags from list_tags, role "account"), no tags or type; transfers are not income or expenses.',
            inputSchema: transactionInputSchema,
        },
        async ({ amount, at, note, tags, transaction_type_id, data, add_options, kind, from_tag_id, to_tag_id }) => {
            const transfer = transferBody({ kind, amount, from_tag_id, to_tag_id })
            return textResult(
                await api(token, '/transactions', {
                    method: 'POST',
                    body: JSON.stringify(
                        transfer
                            ? compactPayload({ ...transfer, at, note })
                            : compactPayload({
                                  amount,
                                  at,
                                  note,
                                  tags: tags ?? [],
                                  transaction_type_id,
                                  data,
                                  add_options,
                              }),
                    ),
                }),
            )
        },
    )

    server.registerTool(
        'create_transactions',
        {
            title: 'Create transactions (bulk)',
            description:
                'Create up to 50 transactions in one request (all-or-nothing). Amount is signed: negative expense, positive income. Date YYYY-MM-DD. Each item may set transaction_type_id and data (then amount may come from the type). Source will be recorded as mcp.',
            inputSchema: {
                transactions: z
                    .array(
                        z.object({
                            amount: signedAmount(TX_AMOUNT_MAX).optional().describe('Signed; may be omitted when the type fills it'),
                            at: isoDate(),
                            note: z.string().max(255).optional(),
                            tags: z.array(z.number().int()).optional(),
                            ...transactionTypeInput,
                            ...transferInput,
                        }),
                    )
                    .min(1)
                    .max(BULK_MAX_ITEMS),
            },
        },
        async ({ transactions }) =>
            textResult(
                await api(token, '/transactions/bulk', {
                    method: 'POST',

                    body: JSON.stringify({
                        transactions: transactions.map((row) => {
                            const transfer = transferBody(row)
                            if (transfer) return compactPayload({ ...transfer, at: row.at, note: row.note })
                            return compactPayload({
                                amount: row.amount,
                                at: row.at,
                                note: row.note,
                                tags: row.tags ?? [],
                                transaction_type_id: row.transaction_type_id,
                                data: row.data,
                                add_options: row.add_options,
                            })
                        }),
                    }),
                }),
            ),
    )

    server.registerTool(
        'update_transaction',
        {
            title: 'Update transaction',
            description: 'Update a transaction by id. Only the fields you pass change; tags: omit to keep, [] to clear. For many rows prefer update_transactions. Transfers (kind "transfer"): change at, note, a positive amount, from_tag_id or to_tag_id; tags and type do not apply. kind "transfer" with from_tag_id/to_tag_id turns a row into a transfer; kind "standard" with a signed amount turns a transfer back into income/expense.',
            inputSchema: {
                id: z.number().int(),
                ...transactionUpdateFields,
                ...transferInput,
            },
        },
        async ({ id, ...fields }) =>
            textResult(
                await api(token, `/transactions/${id}`, {
                    // PATCH is partial on the backend: omitted keys (tags included) keep their stored values.
                    method: 'PATCH',
                    body: JSON.stringify(withChanges(fields)),
                }),
            ),
    )

    server.registerTool(
        'update_transactions',
        {
            title: 'Update transactions (bulk)',
            description:
                'Update up to 50 transactions in one request (all-or-nothing). Each item needs id; only the other fields you pass (at, amount, note, tags, transaction_type_id, data, add_options) change. tags: omit to keep the current tags, [] to clear them.',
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
        async ({ transactions }) =>
            textResult(
                await api(token, '/transactions/bulk', {
                    method: 'PUT',

                    body: JSON.stringify({
                        // Omitted tags stay omitted (kept); an explicit [] clears them.
                        transactions: transactions.map(({ id, ...fields }) => ({ id, ...withChanges(fields) })),
                    }),
                }),
            ),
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
                const downloaded = await fetchAttachmentFromUrl(source_url!.trim())
                content = downloaded.buffer.toString('base64')
                if (!finalName) finalName = downloaded.name
                if (!finalMime) finalMime = downloaded.mime
            } else {
                content = normalizeBase64(content_base64!)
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

            const response = await fetch(
                `${API_URL}/transactions/${transaction_id}/attachments/${attachment_id}`,
                {
                    headers: {
                        Authorization: `Bearer ${token}`,
                        'X-FundsFlow-Source': 'mcp',
                    },
                    signal: AbortSignal.timeout(API_TIMEOUT_MS),
                },
            )

            if (!response.ok) {
                const message = await response.text()
                throw new Error(`FundsFlow API ${response.status}: ${message || response.statusText}`)
            }

            const buffer = Buffer.from(await response.arrayBuffer())
            const mime = response.headers.get('content-type') || 'application/octet-stream'
            const name =
                nameFromContentDisposition(response.headers.get('content-disposition'))
                || `attachment-${attachment_id}`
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
                'List all budgets: spending limits (type "limit") and savings goals (type "goal"). Active limits include current_period: start, end, amount, spent, left, percent (rounded down), days_left, status (on_track|at_risk|over), plus scope (null for tag limits, or {kind: "type"|"field_sum", type_id, field?}); spent counts matching expenses from the start of the current period even if the limit was edited during it (or sums the named numeric field for field_sum); null when paused. Goals include a progress object (contributions on the tags assigned to the goal and their child tags): saved, target, remaining, percent, status (completed|paused|on_track|behind|in_progress), days_left, required_amount per week|month, projected_date.',
            inputSchema: {},
        },
        async () => textResult(unwrapList(await api(token, '/budgets'))),
    )

    server.registerTool(
        'create_budget',
        {
            title: 'Create budget',
            description:
                'Create a spending limit (type "limit", default; length week|month|year required; without start_date it runs on calendar weeks/months/years from the start of the current one; pass start_date YYYY-MM-DD (today or earlier) only when the user names a start day) or a savings goal (type "goal"; amount is the target, length is ignored). For limits, pass either tag_ids (at least one; a parent tag includes its child tags) OR scope ({kind: "type", type_id} to limit expenses of a transaction type, or {kind: "field_sum", type_id, field} to limit the sum of a numeric field like Tips). Goals always require tag_ids; goal progress = start_amount + net of transactions with these tags since start_date.',
            inputSchema: {
                type: z.enum(['limit', 'goal']).optional(),
                amount: z.number().min(0.01).max(RULE_AMOUNT_MAX),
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
        async (args) =>
            textResult(
                await api(token, '/budgets', {
                    method: 'POST',
                    body: JSON.stringify(args),
                }),
            ),
    )

    server.registerTool(
        'update_budget',
        {
            title: 'Update budget',
            description:
                'Update a budget by id. Only the fields you pass change (the rest keep their current values). The type cannot change. Limits: a changed amount/length/tag_ids/scope applies to the whole current period (spent still counts from its start; history kept); pass scope ({kind: "type"|"field_sum", type_id, field?}) to limit by type or numeric field, or scope: null with tag_ids to limit by tags; start_date (today or earlier, not before the previous settings ended) moves the start of the current period in place; saving a paused limit resumes it from start_date (default today). Goals: edited in place, progress is kept; amount is the target; start_date moves the day progress counts from.',
            inputSchema: {
                id: z.number().int(),
                amount: z.number().min(0.01).max(RULE_AMOUNT_MAX).optional(),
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

    server.registerTool(
        'create_recurring',
        {
            title: 'Create recurring',
            description: 'Create a recurring rule. frequency: daily|weekly|monthly|yearly. Optional transaction_type_id and data (Period and Next charge are filled from the schedule when the type has those fields). A recurring transfer between two account tags: kind "transfer", positive amount, from_tag_id, to_tag_id (no tags/type).',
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
            description: 'Update a recurring rule by id. Only the fields you pass change; tags: omit to keep, [] to clear; ends_at / transaction_type_id: null clears. Period and Next charge are filled from the schedule when the type has those fields.',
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
                transaction_type_id: transactionTypeInput.transaction_type_id.describe('Transaction type id (list_transaction_types); null clears it'),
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
                'Update display preferences. Only the fields you pass change. moneyFormat is a number-format locale (de-DE 1.234,56 · uk-UA 1 234,56 · en-US 1,234.56 · de-CH 1\'234.56 · en-IN 12,34,567.89), dateFormat is one of the app\'s date styles, decimals shows cents, timezone is an IANA name (Europe/Kyiv). Dates in tool input stay YYYY-MM-DD whatever dateFormat is.',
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
            description: 'Download the full account JSON export (profile, tags, transactions, budgets, recurring).',
            inputSchema: {},
        },
        async () => textResult(await api(token, '/account/export')),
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

/** Drop keys whose value is undefined so JSON.stringify omits them (no null). */
function compactPayload<T extends Record<string, unknown>>(payload: T): Record<string, unknown> {
    const out: Record<string, unknown> = {}
    for (const [key, value] of Object.entries(payload)) {
        if (value !== undefined) out[key] = value
    }
    return out
}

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
        host === 'localhost'
        || host.endsWith('.localhost')
        || host === 'metadata.google.internal'
        || host.endsWith('.internal')
        || host.endsWith('.local')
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
        buf.length >= 8
        && buf[0] === 0x89
        && buf[1] === 0x50
        && buf[2] === 0x4e
        && buf[3] === 0x47
        && buf[4] === 0x0d
        && buf[5] === 0x0a
        && buf[6] === 0x1a
        && buf[7] === 0x0a
    ) {
        return 'image/png'
    }
    if (
        buf.length >= 12
        && buf.toString('ascii', 0, 4) === 'RIFF'
        && buf.toString('ascii', 8, 12) === 'WEBP'
    ) {
        return 'image/webp'
    }
    if (buf.length >= 5 && buf.toString('ascii', 0, 5) === '%PDF-') return 'application/pdf'
    if (
        buf.length >= 12
        && buf.toString('ascii', 4, 8) === 'ftyp'
        && ['heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'mif1', 'msf1'].includes(buf.toString('ascii', 8, 12))
    ) {
        return 'image/heic'
    }
    return null
}

function mimeFromContentType(header: string | null): AttachmentMime | null {
    if (!header) return null
    const raw = header.split(';', 1)[0]?.trim().toLowerCase()
    return (ATTACHMENT_MIMES as readonly string[]).includes(raw || '')
        ? (raw as AttachmentMime)
        : null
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
            'Personal finance via FundsFlow: transactions, transaction types with custom fields, tags, budgets, recurring, attachments, and account export.',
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
        userToken ? `token:${createHash('sha256').update(userToken).digest('hex')}` : `ip:${req.ip || req.socket.remoteAddress || 'unknown'}`,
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
