import { computed, ref } from 'vue'
import { version as APP_VERSION } from '../../package.json'
import { updatePreferences } from './account.js'
import { useAuthStore } from './auth.js'

/**
 * In-app "What's new": short highlights per version (newest first), plain user language.
 * The docs page (WHATS_NEW_URL) has the full list. A version only shows once the app is on it,
 * so the next release's entry can be written ahead of the version bump.
 */
export const RELEASES = [
    {
        version: '3.1.0',
        items: [
            'The AI assistant works with transfers, splits, goals and metric trackers, keeps your chat history, remembers things you ask it to, takes voice messages, and lets you edit a proposal before you confirm it.',
            'MCP clients can use the 3.0 features too: splits, transfers with fees and currency exchange, metrics, goals, dashboard cards and filters.',
            'In Telegram, /find searches your transactions, same-name tags show their parent tag, /budgets can edit a limit, /notifications has an inactivity reminder, and /month can export a CSV.',
            'Accounts show as small neutral cards, and Tags & Accounts and tag pickers list Accounts and Categories separately.',
            'Transfer amounts are easier to read on dark themes, with the fee or exchange amount right next to them.',
            'In Transactions, amounts are right-aligned, repeated dates are faded, and a stronger line separates days.',
            'Paste a screenshot or file from the clipboard into the transaction form, and add a metric reading there when a tag is linked to a tracker.',
            '18 themes grouped into Light, Dark and Fun.',
        ],
    },
    {
        version: '3.0.0',
        items: [
            'A new sidebar on computers: Dashboard, Transactions and Calendar at the top, then Insights, Plan and Library, with Import and Settings at the bottom. Collapse it to an icon rail with «; your name opens Docs, Feedback and Log out.',
            'Clearer names: Analytics is Dashboard, List is Transactions, the Tags tab is Breakdown, Manage Tags is Tags & Accounts, and Budgets is Goals & Limits. Forms open as a panel on the right.',
            'Mark a tag as an account (a card, cash, a jar) with an initial balance, and move money between accounts with Transfer, including a fee or a different received amount when the currency changes.',
            'Split one transaction across several categories, such as a receipt that is part groceries and part home.',
            'Goals & Limits has five goal types (Savings, Runway, Streak, Debt payoff, Savings rate) plus Spending Limit, all in one + New picker.',
            'My cards holds all built-in Dashboard cards together with your own, and Metric trackers follow readings like electricity or a car odometer, with cost per unit.',
            'Tags can have a default type, so picking Car selects Fuel for you.',
            'Log Apple Pay and Google Wallet payments automatically: Settings → Connections → Wallet webhook.',
            'On a phone, Add Transaction opens an express form: amount focused, your top categories one tap away, and your last account prefilled.',
            'Calendar, Money Flow, Recurring, Settings, sign-in and the Telegram bot got a round of polish.',
        ],
    },
    {
        version: '2.6.0',
        items: [
            'Manage Types is easier on a phone: a flat field list, templates to start from, a preview, and a warning if you close with unsaved edits.',
            'Goal cards have a menu and a Contribute button that opens Add Transaction with the goal’s tags already picked. On a phone, Recurring, Tags and Types live in More so the header stays on one row.',
            'Manage Tags is a collapsible tree with search and a count on each tag. Add and Edit share one form, with an unsaved-changes warning. An empty account can start from a ready-made set.',
            'Tag distribution keeps the same colors across periods, lets you drill down, and no longer overflows on a phone.',
            'The Trend chart mutes the previous period, plots a year by month, marks today, and opens the List when you click a point.',
            'Add and Edit Transaction are one form, with a sticky footer, compact tag chips, an unsaved-changes warning, a delete confirmation, and Ctrl+S / ⌘S to save. Save stays off until there is an amount.',
            'Clearing a custom type field in Edit, including a date, now actually removes the stored value.',
            'Filters, the period, Compare and List sort are remembered. Clear all resets the List filters. Amounts are not clipped, empty states ask you to log in when you are signed out, and confirms, loading and errors are clearer.',
            'A public /privacy page is linked from the footer.',
            'The assistant and MCP can read Balances Per Tag and a period summary, filter the transaction list by period, type and tags, and restore an archived type.',
        ],
    },
    {
        version: '2.5.0',
        items: [
            'Recurring rules can have a type and its fields, the same as a regular transaction. Period and Next charge follow the schedule and stay read-only.',
            'A Recurring card on Analytics shows your monthly and yearly totals for active expense rules, the next charge, and a bar per type. View all opens Recurring; click a type to filter the list.',
            'The Recurring list shows type segments. /recurring in Telegram names the type and service. The assistant can set a type when it creates or updates a rule.',
            'Receipt photos, PDFs and free-text messages automatically pick your matching transaction type and fill its fields (like liters, price per liter and station for Fuel, or the store for Groceries) on the confirmation card.',
            'The assistant and MCP can answer type-field questions: how much you spent on A-95 this year, liters in October, or the average price per liter.',
            'Limits can track a transaction type or the sum of a numeric field (like Tips) as well as tags.',
            'Type analytics shows Best rated and Best value rankings grouped by place for types with a Rating field (including the default Restaurant type).',
            'In Telegram, when widgets are refused, /month, /recent, /budgets, /recurring, the digest, alerts and the pinned month summary come as rich cards with tables, or as plain text if those are refused too.',
            'Recurring reminders in Telegram have ✓ Done (logs the payment), ⏰ +1 day and ⏭ Skip, with ↩️ Undo afterwards.',
            'Send a location in Telegram as a reply to a transaction card to pin the place. The edit form shows it with a Google Maps link.',
            'The bot shows what it is doing (thinking, reading a receipt, transcribing) while it works, and double-checks before saying something was saved.',
            'In the Mini App, Settings → Appearance can add FundsFlow to your home screen.',
            'Tags are archived instead of deleted. Archived tags leave the picker and new transactions, stay on old records, and can be restored from the bottom of Manage Tags.',
        ],
    },
    {
        version: '2.4.0',
        items: [
            'Transaction types with your own fields: start with Fuel, Groceries, Subscription and Restaurant, or make your own. Manage them from Types in the header.',
            'The List shows a type as a colored stripe and a Type column of field segments. Hover a segment to see what it is.',
            'Click a type to open its analytics: totals, trends, and a breakdown of spend by a field.',
            'Bank imports can suggest a type for known shops, or you can set one per row or for the whole file.',
            'In the assistant, send receipt photos and statement files in the same message.',
            'In Telegram, write Fuel: 40 l at 58.9 and the assistant fills the type and its fields.',
            'Ask the assistant to create, change or archive types, then confirm one card.',
            'If Telegram blocks live widgets, the bot switches to text cards and a button editor, and retries later.',
            'Receipt suggestions use only tags you already have.',
        ],
    },
    {
        version: '2.3.0',
        items: [
            'A cleaner layout: tabs grouped into Overview, Plan and Charts, with a bottom dock on phones.',
            'Settings in a side panel with fewer sections, and a new Import page with your past imports.',
            'The Trend chart shows where your balance is heading this period.',
            'The Telegram bot got live widgets: this month, budgets, tags, recent and recurring payments.',
            'Just write or say a transaction in Telegram, any language: the assistant saves it.',
            'Fix a new entry right on its card: ✏️ Edit opens an editor, ↩️ Undo works for 5 minutes.',
            'Budget alerts, reached goals and the weekly digest come with progress bars.',
            'Get a reminder the evening before a recurring payment, and pin a live month summary in the chat.',
            'After an update the app reloads by itself instead of showing a loading error.',
        ],
    },
    {
        version: '2.2.0',
        items: [
            'Connect monobank with a personal token: cards sync automatically, including the last 31 days.',
            'New purchases can ping you in Telegram so you can change the tag or delete them.',
            'Purchases you delete stay deleted: syncing again won’t bring them back.',
            'Import a bank statement from the List tab and check everything on a preview page before it is saved.',
            'Map the file’s own categories to your tags, tag a shop in bulk, skip transfers or old rows, then import — and undo the whole batch.',
            'The assistant and Telegram bot send a link to that page instead of importing right away.',
        ],
    },
    {
        version: '2.1.0',
        items: [
            'Report a problem or send feedback right from the app: Feedback in the footer.',
            'Follow your requests and our replies in Settings → Support, or in Telegram.',
            'In the bot, send /support with your message, or just tell the assistant.',
            'Limits and savings goals on a parent tag now count its child tags too.',
        ],
    },
    {
        version: '2.0.1',
        items: [
            'See totals and averages for the period right under the List.',
            'A short loading indicator after sign-in instead of empty screens.',
            'A tidier footer with the bot, feedback and this list.',
        ],
    },
    {
        version: '2.0.0',
        items: [
            'Ask the AI assistant about your money on the web (✨ or press /) and in Telegram.',
            'Import bank statements, spreadsheets and screenshots by sending them to the assistant.',
            'Savings goals on the Budgets tab, and clearer spending limits.',
        ],
    },
]

export const WHATS_NEW_URL = 'https://fundsflow.fun/docs/whats-new/'

const STORAGE_KEY = 'whats-new:seen'

/** -1 / 0 / 1 for "x.y.z" strings. */
export const compareVersions = (a, b) => {
    const pa = String(a).split('.').map(Number)
    const pb = String(b).split('.').map(Number)
    for (let i = 0; i < 3; i++) {
        const diff = (pa[i] || 0) - (pb[i] || 0)
        if (diff) return diff > 0 ? 1 : -1
    }
    return 0
}

const released = RELEASES.filter((release) => compareVersions(release.version, APP_VERSION) <= 0)

const localSeen = ref(localStorage.getItem(STORAGE_KEY))

/** Last version whose highlights were seen: the account's (synced across devices) or this browser's. */
const seenVersion = computed(() => {
    const fromAccount = useAuthStore().user?.preferences?.whatsNewSeen
    const candidates = [fromAccount, localSeen.value].filter(Boolean)
    return candidates.sort(compareVersions).pop() ?? null
})

export const hasUnseenWhatsNew = computed(
    () => released.length > 0 && (!seenVersion.value || compareVersions(seenVersion.value, released[0].version) < 0),
)

/** Releases newer than the last seen one (at most two); just the current one when none was seen or all are. */
export const whatsNewReleases = computed(() => {
    const seen = seenVersion.value
    const unseen = seen ? released.filter((release) => compareVersions(release.version, seen) > 0) : []
    return unseen.length ? unseen.slice(0, 2) : released.slice(0, 1)
})

export const markWhatsNewSeen = () => {
    if (!hasUnseenWhatsNew.value) return

    localStorage.setItem(STORAGE_KEY, APP_VERSION)
    localSeen.value = APP_VERSION

    const auth = useAuthStore()
    if (!auth.isAuthenticated || !auth.user) return

    auth.user.preferences = { ...(auth.user.preferences || {}), whatsNewSeen: APP_VERSION }
    // Best effort: the local copy already hides the dot on this device.
    updatePreferences({ whatsNewSeen: APP_VERSION }).catch(() => {})
}
