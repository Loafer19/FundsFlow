import { parseLocalDate, toLocalDateStr } from './formatters.js'
import { feeShare, tagShare, transferDebited, transferReceived } from './splits.js'
import { useTagsStore } from './tags.js'
import { isTransfer, transferSides } from './transfers.js'

// Progress of the expanded goal kinds (runway, streak, debt, savings_rate): a client-side mirror of
// backend/app/Actions/Budgets/CalculateExpandedGoalProgressAction.php, so cards react to new
// transactions without a refetch. Classic savings goals stay in goals.js.
//
// Transfers are never income or expenses; a split row counts only its tag's part.
// - runway: burn = expenses of the last lookback_months per month (from the first transaction when the
//   history is shorter, at least one month); balance of the linked accounts (all accounts when none).
// - streak: a day passes when spending on the watched tags is at most daily_limit.
// - debt: paid = initial_paid + expenses on linked categories + transfers into linked accounts − out of them.
// - savings_rate: (income − expenses) / income of this month; the last 6 months as history.

export const GOAL_KINDS = [
    { value: 'savings', label: 'Savings', hint: 'Reach a target amount' },
    { value: 'runway', label: 'Runway', hint: 'Months of spending covered' },
    { value: 'streak', label: 'Streak', hint: 'Days in a row under a cap' },
    { value: 'debt', label: 'Debt payoff', hint: 'Count a debt down to 0' },
    { value: 'savings_rate', label: 'Savings rate', hint: 'Keep X% of income' },
]

export const goalKindOf = (budget) => budget?.goal_type || 'savings'

export const goalKindLabel = (kind) => GOAL_KINDS.find((k) => k.value === kind)?.label ?? 'Savings'

const DAYS_PER_MONTH = 30.4375
const PACE_WINDOW_DAYS = 90
const MIN_PACE_DAYS = 30
const WEEKLY_BELOW_DAYS = 61
const HISTORY_MONTHS = 6
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']

const round1 = (value) => Math.round(value * 10) / 10
const round2 = (value) => Math.round(value * 100) / 100
const clamp = (value) => Math.max(0, Math.min(100, value))

const addDays = (dateStr, days) => {
    const d = parseLocalDate(dateStr)
    d.setDate(d.getDate() + days)
    return toLocalDateStr(d)
}

const daysBetween = (start, end) => Math.round((parseLocalDate(end) - parseLocalDate(start)) / 86400000)

// Y-m-d of the same day N months back (clamped to the month's last day, like subMonthsNoOverflow).
const subMonths = (dateStr, months) => {
    const [y, m, d] = dateStr.split('-').map(Number)
    const target = new Date(y, m - 1 - months, 1)
    const last = new Date(target.getFullYear(), target.getMonth() + 1, 0).getDate()
    target.setDate(Math.min(d, last))
    return toLocalDateStr(target)
}

const monthKey = (dateStr) => dateStr.slice(0, 7)

const rowsBetween = (transactions, from, to) =>
    (transactions ?? []).filter((t) => {
        const date = toLocalDateStr(t.at)
        return date >= from && date <= to
    })

const incomeExpenses = (rows) => {
    let income = 0
    let expenses = 0

    for (const row of rows) {
        if (isTransfer(row)) {
            expenses += feeShare(row)
            continue
        }
        const amount = Number(row.amount) || 0
        if (amount >= 0) income += amount
        else expenses -= amount
    }

    return [round2(income), round2(expenses)]
}

const accountBalance = (transactions, ids, tags) => {
    if (!ids.size) return 0
    let balance = 0
    for (const id of ids) balance += Number(tags.find((tag) => tag.id === id)?.initial_balance) || 0

    for (const row of transactions ?? []) {
        if (isTransfer(row)) {
            const { from, to } = transferSides(row)
            if (from && ids.has(from.id)) balance -= transferDebited(row)
            if (to && ids.has(to.id)) balance += transferReceived(row)
        }
        balance += tagShare(row, ids)
    }

    return round2(balance)
}

const paidBetween = (transactions, ids, accountIds, from, to) => {
    if (!ids.size || from > to) return 0
    const categories = new Set([...ids].filter((id) => !accountIds.has(id)))
    let paid = 0

    for (const row of rowsBetween(transactions, from, to)) {
        if (isTransfer(row)) {
            const { from: source, to: target } = transferSides(row)
            if (target && accountIds.has(target.id)) paid += transferReceived(row)
            if (source && accountIds.has(source.id)) paid -= transferDebited(row)
            continue
        }
        if (categories.size) paid -= tagShare(row, categories)
    }

    return round2(paid)
}

const runway = (budget, transactions, today, tagIds, store) => {
    const config = budget.goal_config ?? {}
    const targetMonths = Number(config.target_months ?? 6)
    const lookback = Number(config.lookback_months ?? 3)
    const accounts = tagIds.length
        ? tagIds
        : store.tags.filter((tag) => tag.role === 'account' && !tag.archived_at).map((t) => t.id)

    let from = addDays(subMonths(today, lookback), 1)
    const first = (transactions ?? [])
        .filter((row) => !isTransfer(row))
        .map((row) => toLocalDateStr(row.at))
        .sort()[0]
    if (first && first > from) from = first

    const months = Math.min(lookback, Math.max(1, (daysBetween(from, today) + 1) / DAYS_PER_MONTH))
    const [, expenses] = incomeExpenses(rowsBetween(transactions, from, today))
    const burn = round2(expenses / months)
    const current = accounts.length ? accountBalance(transactions, store.expandIds(accounts), store.tags) : 0
    const target = round2(targetMonths * burn)
    const percent = target > 0 ? clamp(round1((current / target) * 100)) : 0
    const completed = target > 0 && current >= target

    return {
        target,
        saved: current,
        remaining: Math.max(0, round2(target - current)),
        percent: Math.floor(percent),
        progressPercent: percent,
        completed,
        status: completed ? 'completed' : burn > 0 ? 'in_progress' : 'no_data',
        targetMonths,
        lookbackMonths: lookback,
        currentMonths: burn > 0 ? round1(current / burn) : 0,
        monthlyBurn: burn,
        currentAmount: current,
        targetAmount: target,
        accountTags: store.tags.filter((tag) => accounts.includes(tag.id)),
        allAccounts: !tagIds.length,
    }
}

const streak = (budget, transactions, today, tagIds, startedAt, store) => {
    const config = budget.goal_config ?? {}
    const targetDays = Number(config.target_days ?? 14)
    const limit = Number(config.daily_limit ?? 0)
    const ids = store.expandIds(tagIds)
    const spent = {}

    if (ids.size && startedAt <= today) {
        for (const row of rowsBetween(transactions, startedAt, today)) {
            if (isTransfer(row)) continue
            const share = tagShare(row, ids)
            if (share < 0) {
                const day = toLocalDateStr(row.at)
                spent[day] = round2((spent[day] ?? 0) - share)
            }
        }
    }

    const passes = (day) => (spent[day] ?? 0) <= limit + 0.004
    let run = 0
    let best = 0
    let passed = 0
    let todayPass = true

    for (let day = startedAt; day <= today; day = addDays(day, 1)) {
        const pass = passes(day)
        run = pass ? run + 1 : 0
        best = Math.max(best, run)
        if (pass) passed++
        todayPass = pass
    }

    const elapsed = startedAt > today ? 0 : daysBetween(startedAt, today) + 1
    const currentStreak = startedAt > today ? 0 : run
    const completed = best >= targetDays
    const length = Math.max(7, Math.min(30, targetDays))
    const stripStart = elapsed <= length ? startedAt : addDays(today, -(length - 1))
    const recentDays = Array.from({ length }, (_, i) => {
        const date = addDays(stripStart, i)
        return {
            date,
            status: date > today ? 'future' : passes(date) ? 'pass' : 'fail',
            spent: spent[date] ?? 0,
        }
    })
    const percent = completed ? 100 : targetDays > 0 ? Math.min(100, round1((currentStreak / targetDays) * 100)) : 0

    return {
        target: targetDays,
        saved: currentStreak,
        remaining: Math.max(0, targetDays - currentStreak),
        percent: Math.floor(percent),
        progressPercent: percent,
        completed,
        status: completed ? 'completed' : elapsed > 0 && !todayPass ? 'broken' : 'in_progress',
        targetDays,
        dailyLimit: limit,
        currentStreak,
        bestStreak: best,
        daysPassed: passed,
        daysElapsed: elapsed,
        recentDays,
    }
}

const debt = (budget, transactions, today, tagIds, startedAt, amount, store) => {
    const initial = Number(budget.goal_config?.initial_paid ?? 0)
    const ids = store.expandIds(tagIds)
    const accountIds = new Set([...ids].filter((id) => store.tags.find((tag) => tag.id === id)?.role === 'account'))
    const tracked = paidBetween(transactions, ids, accountIds, startedAt, today)
    const paid = round2(initial + tracked)
    const remaining = Math.max(0, round2(amount - paid))
    const completed = amount > 0 && paid >= amount
    const percent = amount > 0 ? clamp(round1((paid / amount) * 100)) : 0

    const windowStart = [addDays(today, -(PACE_WINDOW_DAYS - 1)), startedAt].sort()[1]
    const windowPaid =
        windowStart === startedAt ? tracked : paidBetween(transactions, ids, accountIds, windowStart, today)
    const windowDays = Math.max(MIN_PACE_DAYS, daysBetween(windowStart, today) + 1)
    const perDay = windowPaid > 0 ? windowPaid / windowDays : 0
    const projectedDate = !completed && perDay > 0 ? addDays(today, Math.ceil(remaining / perDay)) : null

    const deadline = budget.target_date ?? null
    const daysLeftRaw = deadline ? daysBetween(today, deadline) : null
    const overdue = daysLeftRaw !== null && daysLeftRaw < 0 && !completed
    let requiredAmount = null
    let requiredPer = null

    if (deadline && !completed && !overdue && remaining > 0) {
        const left = Math.max(1, daysLeftRaw)
        requiredPer = left < WEEKLY_BELOW_DAYS ? 'week' : 'month'
        requiredAmount = round2(remaining / (requiredPer === 'week' ? Math.max(1, left / 7) : left / DAYS_PER_MONTH))
    }

    let status = 'behind'
    if (completed) status = 'completed'
    else if (!deadline) status = 'in_progress'
    else if (!overdue && projectedDate && projectedDate <= deadline) status = 'on_track'

    return {
        target: amount,
        startAmount: initial,
        saved: paid,
        remaining,
        percent: Math.floor(percent),
        progressPercent: percent,
        completed,
        status,
        targetDate: deadline,
        daysLeft: daysLeftRaw === null ? null : Math.max(0, daysLeftRaw),
        overdue,
        requiredAmount,
        requiredPer,
        monthlyPace: round2(perDay * DAYS_PER_MONTH),
        projectedDate,
        paidAmount: paid,
        remainingAmount: remaining,
    }
}

const savingsRate = (budget, transactions, today) => {
    const target = Number(budget.goal_config?.target_rate ?? 20)
    const monthStart = today.slice(0, 8) + '01'
    const from = subMonths(monthStart, HISTORY_MONTHS - 1)
    const byMonth = {}

    for (const row of rowsBetween(transactions, from, today)) {
        const key = monthKey(toLocalDateStr(row.at))
        ;(byMonth[key] ??= []).push(row)
    }

    const history = []
    for (let i = HISTORY_MONTHS - 1; i >= 0; i--) {
        const month = subMonths(monthStart, i)
        const [income, expenses] = incomeExpenses(byMonth[monthKey(month)] ?? [])
        const rate = income > 0 ? round1(((income - expenses) / income) * 100) : 0
        history.push({
            month: monthKey(month),
            label: MONTHS[Number(month.slice(5, 7)) - 1],
            income,
            expenses,
            rate,
            hit: income > 0 && rate >= target,
        })
    }

    const now = history.at(-1)
    const percent = target > 0 ? clamp(round1((now.rate / target) * 100)) : 0

    return {
        target,
        saved: now.rate,
        remaining: Math.max(0, round1(target - now.rate)),
        percent: Math.floor(percent),
        progressPercent: percent,
        completed: false,
        status: now.income <= 0 ? 'no_data' : now.rate >= target ? 'on_track' : 'behind',
        targetRate: target,
        income: now.income,
        expenses: now.expenses,
        savedAmount: round2(now.income - now.expenses),
        currentRate: now.rate,
        headroomOrGap: round2(now.income * (1 - target / 100) - now.expenses),
        history,
        monthsHit: history.filter((m) => m.hit).length,
    }
}

/**
 * @param {object} budget  BudgetResource with type "goal" and goal_type other than "savings"
 * @param {Array} transactions  all loaded transactions
 * @param {string} today  Y-m-d in the user's timezone
 */
export const goalKindProgress = (budget, transactions, today) => {
    const store = useTagsStore()
    const periods = budget.periods ?? []
    const current = periods.find((period) => period.active) ?? null
    const latest = current ?? periods[0] ?? null
    const startedAt = [today, ...periods.map((p) => p.starts_at).filter(Boolean)].sort()[0]
    const tags = latest?.tags ?? []
    const tagIds = tags.map((tag) => tag.id)
    const amount = Number(latest?.amount ?? 0)
    const kind = goalKindOf(budget)

    const base = {
        kind,
        startAmount: 0,
        contributed: 0,
        startedAt,
        targetDate: null,
        daysLeft: null,
        overdue: false,
        requiredAmount: null,
        requiredPer: null,
        monthlyPace: 0,
        projectedDate: null,
        expectedAmount: null,
        expectedPercent: null,
        tags,
    }

    const result = {
        ...base,
        ...(kind === 'runway'
            ? runway(budget, transactions, today, tagIds, store)
            : kind === 'streak'
              ? streak(budget, transactions, today, tagIds, startedAt, store)
              : kind === 'debt'
                ? debt(budget, transactions, today, tagIds, startedAt, amount, store)
                : savingsRate(budget, transactions, today)),
    }

    if (!current && !result.completed) result.status = 'paused'

    return result
}
