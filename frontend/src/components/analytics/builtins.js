import { ChartPie, Flame, Lightbulb, Repeat, Telescope, WalletCards } from '@lucide/vue'

// Built-in Analytics widgets that live in My cards next to the user's own cards, in their default
// order (the server keeps the same list: App\Support\DashboardCardConfig::BUILTINS).
export const BUILTINS = [
    {
        kind: 'forecast',
        label: 'Forecast',
        icon: Telescope,
        size: 'M',
        hint: 'Where income, expenses and net land by the end of a running period',
    },
    {
        kind: 'insights',
        label: 'Insights',
        icon: Lightbulb,
        size: 'M',
        hint: 'Short notes on what changed: tags, weekdays, no-spend days',
    },
    {
        kind: 'top_spending_tags',
        label: 'Top spending tags',
        icon: ChartPie,
        size: 'M',
        hint: 'Top-level tags by spending, click one to filter',
    },
    {
        kind: 'recurring',
        label: 'Recurring',
        icon: Repeat,
        size: 'M',
        hint: 'Monthly and yearly cost of active recurring expenses',
    },
    {
        kind: 'largest_expenses',
        label: 'Largest expenses',
        icon: Flame,
        size: 'L',
        hint: 'The five biggest expenses of the period',
    },
    {
        kind: 'account_balances',
        label: 'Balances Per Tag',
        icon: WalletCards,
        size: 'L',
        hint: 'Balance of every account tag, all time or this period',
    },
]

export const BUILTIN_KINDS = BUILTINS.map((b) => b.kind)
export const builtinMeta = (kind) => BUILTINS.find((b) => b.kind === kind)

// What GET /dashboard-cards returns for a user who never changed the built-ins, shown before it loads.
export const defaultBuiltinCards = () =>
    BUILTINS.map((b, position) => ({
        id: null,
        key: b.kind,
        kind: b.kind,
        builtin: true,
        size: b.size,
        position,
        config: {},
        label: b.label,
    }))
