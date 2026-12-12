import { nowDateStr, parseLocalDate, toLocalDateStr } from './formatters.js'
import { goalKindOf, goalKindProgress } from './goalKinds.js'
import { tagShare } from './splits.js'
import { useTagsStore } from './tags.js'

// Savings goal progress — a client-side mirror of
// backend/app/Actions/Budgets/CalculateGoalProgressAction.php so the card
// reacts to new transactions without a refetch (limits work the same way).
//
// Sign rule: contributions are transactions carrying ANY of the goal's tags
// or their child tags (counted once) from the goal start through today. Money moved
// into savings is logged as an expense, so saved = -(net of those
// transactions): a -500 transfer adds 500, a +200 withdrawal takes 200 off.
// Progress = start_amount + saved, never below zero.
// A goal with budget.monobank_jar uses the jar balance from client-info
// instead of tagged contributions (same branch as CalculateGoalProgressAction).

const PACE_WINDOW_DAYS = 90
const MIN_PACE_DAYS = 30
const DAYS_PER_MONTH = 30.4375
const WEEKLY_BELOW_DAYS = 61

const round2 = (value) => Math.round(value * 100) / 100

const addDays = (dateStr, days) => {
    const d = parseLocalDate(dateStr)
    d.setDate(d.getDate() + days)

    return toLocalDateStr(d)
}

// Y-m-d strings compare lexicographically (Math.min/max would coerce them to NaN).
const earliest = (dates) => [...dates].sort()[0]
const latestOf = (a, b) => [a, b].sort()[1]

const daysBetween = (start, end) => Math.round((parseLocalDate(end) - parseLocalDate(start)) / 86400000)

export const isGoal = (budget) => budget?.type === 'goal'

export const isMonobankJarGoal = (budget) => Boolean(budget?.monobank_jar?.id)

const contributedBetween = (transactions, tagIds, from, to) => {
    if (!tagIds.size || from > to) return 0

    let sum = 0

    for (const t of transactions) {
        const date = toLocalDateStr(t.at)

        if (date < from || date > to) continue
        // A transfer moves money between accounts; it is not a goal contribution.
        if (t.kind === 'transfer') continue
        // A split transaction counts only the parts of the goal's tags.
        sum += tagShare(t, tagIds)
    }

    return round2(-sum)
}

/**
 * @param {object} budget  BudgetResource with type "goal"
 * @param {Array} transactions  all loaded transactions
 * @param {string} [today]  Y-m-d in the user's timezone
 */
export const goalProgress = (budget, transactions, today = nowDateStr()) => {
    // Runway, streak, debt and savings-rate goals: services/goalKinds.js.
    if (goalKindOf(budget) !== 'savings') return goalKindProgress(budget, transactions, today)

    const periods = budget.periods ?? []
    const current = periods.find((period) => period.active) ?? null
    const latest = current ?? periods[0] ?? null
    const startedAt = earliest([today, ...periods.map((p) => p.starts_at).filter(Boolean)])

    // A goal's tags include their child tags.
    const tagIds = useTagsStore().expandIds((latest?.tags ?? []).map((tag) => tag.id))
    const target = Number(latest?.amount ?? 0)
    const jar = budget.monobank_jar
    let startAmount = Number(budget.start_amount ?? 0)
    let contributed
    let windowContributed
    let windowStart
    let saved

    if (jar) {
        startAmount = Number(jar.balance_at_link ?? 0)
        saved = Math.max(0, round2(Number(jar.balance ?? 0)))
        contributed = round2(saved - startAmount)
        windowContributed = Math.max(0, contributed)
        windowStart = startedAt
    } else {
        windowStart = latestOf(addDays(today, -(PACE_WINDOW_DAYS - 1)), startedAt)
        contributed = contributedBetween(transactions, tagIds, startedAt, today)
        windowContributed =
            windowStart === startedAt ? contributed : contributedBetween(transactions, tagIds, windowStart, today)
        saved = Math.max(0, round2(startAmount + contributed))
    }
    const remaining = Math.max(0, round2(target - saved))
    const completed = target > 0 && saved >= target

    const windowDays = Math.max(MIN_PACE_DAYS, daysBetween(windowStart, today) + 1)
    const perDay = windowContributed > 0 ? windowContributed / windowDays : 0
    const projectedDate = !completed && perDay > 0 ? addDays(today, Math.ceil(remaining / perDay)) : null

    const deadline = budget.target_date ?? null
    const daysLeftRaw = deadline ? daysBetween(today, deadline) : null
    const overdue = daysLeftRaw !== null && daysLeftRaw < 0 && !completed

    let requiredAmount = null
    let requiredPer = null

    if (deadline && !completed && !overdue && remaining > 0) {
        const left = Math.max(1, daysLeftRaw)
        requiredPer = left < WEEKLY_BELOW_DAYS ? 'week' : 'month'
        const units = requiredPer === 'week' ? Math.max(1, left / 7) : left / DAYS_PER_MONTH
        requiredAmount = round2(remaining / units)
    }

    // Dated goals: where a straight line from the start to the deadline would be today ("expected by today").
    let expectedAmount = null
    let expectedPercent = null

    if (deadline && !completed && !overdue && current && target > 0) {
        const span = daysBetween(startedAt, deadline)

        if (span > 0) {
            const elapsed = Math.min(span, Math.max(0, daysBetween(startedAt, today)))
            expectedAmount = round2(startAmount + (Math.max(0, target - startAmount) * elapsed) / span)
            expectedPercent = Math.min(100, (expectedAmount / target) * 100)
        }
    }

    let status = 'behind'
    if (completed) status = 'completed'
    else if (!current) status = 'paused'
    else if (!deadline) status = 'in_progress'
    else if (!overdue && projectedDate && projectedDate <= deadline) status = 'on_track'

    return {
        target,
        startAmount,
        contributed,
        saved,
        remaining,
        percent: target > 0 ? Math.floor(Math.min(saved / target, 9.99) * 100) : 0,
        completed,
        status,
        startedAt,
        targetDate: deadline,
        daysLeft: daysLeftRaw === null ? null : Math.max(0, daysLeftRaw),
        overdue,
        requiredAmount,
        requiredPer,
        monthlyPace: round2(perDay * DAYS_PER_MONTH),
        projectedDate,
        expectedAmount,
        expectedPercent,
        tags: latest?.tags ?? [],
        kind: 'savings',
    }
}

export const goalStatusLabel = (status) =>
    ({
        completed: 'Completed',
        paused: 'Paused',
        on_track: 'On track',
        behind: 'Behind',
        in_progress: 'In progress',
        broken: 'Streak broken',
        no_data: 'No data yet',
    })[status] ?? status

export { formatMonthYear } from './formatters.js'
