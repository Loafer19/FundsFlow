const GOAL_TITLES = {
    savings: 'Savings Goal',
    runway: 'Runway Goal',
    streak: 'Streak Goal',
    debt: 'Debt Payoff Goal',
    savings_rate: 'Savings Rate Goal',
}

/** Drawer title: "Add Runway Goal", "Edit Savings Goal". */
export const goalTitle = (verb, kind) => `${verb} ${GOAL_TITLES[kind] ?? GOAL_TITLES.savings}`

// Request body for POST/PATCH /budgets (BudgetStoreRequest validates per type).
export const budgetPayload = (form) => {
    const base = { title: form.title, amount: form.amount }

    if (form.type === 'goal' && form.goal_type && form.goal_type !== 'savings') {
        return goalKindPayload(form)
    }

    if (form.type === 'goal') {
        return {
            ...base,
            tag_ids: form.tag_ids,
            type: 'goal',
            // Empty = today on create, keep the current start on update.
            start_date: form.start_date || null,
            target_date: form.target_date || null,
            start_amount: form.start_amount === '' || form.start_amount == null ? null : form.start_amount,
        }
    }

    // Buckets repeat from start_date (empty = today on create). On edit an untouched start is
    // omitted so the API keeps the current schedule.
    const start = form.start_date && form.start_date !== form.start_original ? form.start_date : null

    if (form.limit_by === 'type') {
        return {
            ...base,
            type: 'limit',
            length: form.length,
            start_date: start,
            tag_ids: [],
            scope: { kind: 'type', type_id: Number(form.scope_type_id) },
        }
    }

    if (form.limit_by === 'field_sum') {
        return {
            ...base,
            type: 'limit',
            length: form.length,
            start_date: start,
            tag_ids: [],
            scope: { kind: 'field_sum', type_id: Number(form.scope_type_id), field: form.scope_field },
        }
    }

    return {
        ...base,
        type: 'limit',
        length: form.length,
        start_date: start,
        tag_ids: form.tag_ids,
        scope: null,
    }
}

const num = (value, fallback = 0) =>
    value === '' || value == null || Number.isNaN(Number(value)) ? fallback : Number(value)

// Runway, streak, debt and savings-rate goals: settings go in goal_config; a headline target kept there
// (months, days, percent) needs no amount. Empty start/deadline: today / none on create, kept on update.
const goalKindPayload = (form) => {
    const kind = form.goal_type
    const base = { type: 'goal', goal_type: kind, title: form.title }

    if (kind === 'runway') {
        return {
            ...base,
            tag_ids: form.tag_ids ?? [],
            goal_config: { target_months: num(form.target_months), lookback_months: num(form.lookback_months, 3) },
        }
    }

    if (kind === 'streak') {
        return {
            ...base,
            tag_ids: form.tag_ids,
            start_date: form.start_date || null,
            goal_config: { target_days: num(form.target_days), daily_limit: num(form.daily_limit) },
        }
    }

    if (kind === 'debt') {
        return {
            ...base,
            amount: form.amount,
            tag_ids: form.tag_ids ?? [],
            start_date: form.start_date || null,
            target_date: form.target_date || null,
            goal_config: { initial_paid: num(form.initial_paid) },
        }
    }

    return { ...base, tag_ids: [], goal_config: { target_rate: num(form.target_rate) } }
}

export const isBudgetFormValid = (form) => {
    if (form.monobank_jar) return true

    if (form.type === 'goal' && form.goal_type && form.goal_type !== 'savings') {
        const kind = form.goal_type
        if (kind === 'runway') return num(form.target_months) >= 0.5 && num(form.target_months) <= 120
        if (kind === 'streak')
            return Boolean(form.tag_ids?.length) && num(form.target_days) >= 1 && num(form.daily_limit, -1) >= 0
        if (kind === 'debt') return num(form.amount) > 0
        return num(form.target_rate) >= 1 && num(form.target_rate) <= 95
    }

    if (form.type !== 'goal' && form.limit_by === 'type') {
        return Boolean(form.scope_type_id)
    }

    if (form.type !== 'goal' && form.limit_by === 'field_sum') {
        return Boolean(form.scope_type_id && form.scope_field)
    }

    return Boolean(form.tag_ids?.length)
}
