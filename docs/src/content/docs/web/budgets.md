---
title: Goals & Limits
description: Set spending limits and goals in FundsFlow — savings, runway, streak, debt payoff, and savings rate — pause and resume them, and review history.
---

**Goals & Limits** (in the sidebar under **Plan**) holds two kinds of budgets:

- a **limit** — a spending limit for one or more tags that repeats **weekly**, **monthly**, or **yearly**;
- a **goal** — a **savings** target you save toward (optionally by a deadline), or one of the
  [other goal types](#other-goal-types): runway, streak, debt payoff, or savings rate.

Both are built on tags, so there is nothing extra to log: tag your transactions as usual.

## Create a limit

Click **+ New** and keep **Spending Limit** selected:

- **Title** — optional; without it the budget is labelled by its tags' emojis, or by its type / field name.
- **Limit by** — choose **Tags**, **Type**, or **Field**:
  - **Tags** — pick at least one tag. Spending on these tags and their child tags counts toward the budget (a limit on
    *Food* also counts *Groceries* and *Restaurants* under it). A transaction counts once, even with several of the tags.
  - **Type** — counts all expenses with the picked transaction type (for example, all *🍽 Restaurant* visits).
  - **Field** — sums a numeric or computed field across expenses of the picked type (for example, *Tip* on *Restaurant* or *Liters* on *Fuel*).
- **Amount** — the limit per period.
- **Weekly / Monthly / Yearly**.
- **Start date** — by default the start of the current calendar week, month or year (Monday, the 1st or
  January 1), so spending already made this period counts and periods follow the calendar. Pick another day only
  if your budget runs on its own schedule: periods then repeat from that day (a monthly limit from the 15th runs
  from the 15th to the 14th, a weekly one from that weekday). It can't be in the future. The hint under the field
  shows the current period.

### The limit card

- a status: **On track**, **Near limit** (80% or more of the limit spent) or **Over**;
- **Spent X of Y** with the percentage and a progress bar coloured by status. The thin marker on the bar shows how
  much of the week/month/year has passed, so you can see at a glance whether spending runs ahead of time;
- the amount **left** (or **over** the limit);
- the pace: how much you can spend per day for the rest of the period (**keep under ~N/day**) and where the current
  pace leads (**At current pace ~X by …**: spent so far ÷ days elapsed × days in the period);
- the period dates, frequency and **day N of M**;
- **History** (collapsed by default): the average spent and how many periods stayed within the limit, then one row
  per week/month/year, newest first and the current one marked **now**, with the percentage, spent / limit and a
  bar on a shared scale (the marker is the limit).

Spending counts every transaction dated within the period, including everything logged today. The percentage is
rounded down, so a limit shows 100% only once it is actually reached. The Telegram bot, the assistant and the API
show the same figures.

## Create a savings goal

Click **+ New** and pick **Savings**:

- **Goal name** — e.g. “🛟 Emergency fund”. Optional; without it the goal is labelled by its tags' emojis.
- **Target amount** — how much you want to have saved.
- **Savings tags** — at least one. Transactions with these tags or their child tags are your contributions.
- **Start date** — the day contributions start counting from. Defaults to today; pick an earlier date if you
  already started saving (e.g. transfers you logged last month). It cannot be in the future or after the deadline.
- **Deadline** — optional date you want to reach the target by; today or later. A goal whose deadline has passed
  keeps it until you change it.
- **Already saved** — optional amount you had before the start date.

### How progress is counted

Saving money is usually logged as a transfer *out* of your wallet, i.e. an expense on a savings tag. So:

- **Progress = Already saved + the net of transactions with the goal's tags since the goal started, with the sign
  flipped**: a −500 transfer to savings adds 500, a +200 withdrawal back to your wallet takes 200 off.
- A transaction counts once, even if it has several of the goal's tags. As with limits, child tags count too: a goal
  on *Savings* includes transfers tagged *Emergency fund* under it.
- Progress never goes below zero, and it can go above the target.
- Pausing a goal does not reset it: progress always counts from the start date. Changing the **Start date** when
  editing recalculates progress from the new date.

Tip: create a dedicated tag (e.g. 🏦 Savings, or one tag per goal) and put every transfer to savings on it.

A goal linked to a monobank jar is different: progress is the jar's current balance from monobank, not
tagged transactions. The card shows a **Mono jar** badge. You can still set a deadline; required pace and
the projected date use that balance. See [Jars as savings goals](/docs/help/monobank/#jars-as-savings-goals).

### The goal card

- **Saved X of Y** with a progress bar and percentage, and the amount **left to save**;
- with a deadline: **days left** and how much you **need per month** (per week when less than two months are left);
- the pace projection: **“At current pace you will reach it in …”**, based on your average contributions over the
  last three months (at least a 30-day window, so a single early transfer does not skew it);
- a status: **On track** (the projection meets the deadline), **Behind**, **In progress** (no deadline), **Paused**,
  or **Completed**.

A completed goal gets a **Completed** badge and stays on the list until you delete it — it is never removed
automatically. The summary above the goals shows the total saved, what is left, and how many goals are complete.

## Other goal types

**+ New** offers four more goal types. Each card shows the figures that matter for it:

- **Runway** — how many months your chosen accounts would last at your usual spending (the average of the last few
  months, transfers excluded), against a target such as 6 months.
- **Streak** — days in a row under a daily cap on chosen categories (a cap of 0 means no spending at all), toward a
  target number of days. The card shows the current and best streak.
- **Debt payoff** — pay down a loan: the amount, the tags your payments go to, a start date, an optional deadline,
  and what you **already paid** before. The card shows percent paid, what is left, and an estimated payoff date.
- **Savings rate** — the share of income you keep each month (income minus expenses, transfers excluded) against a
  target percentage, with a month-by-month record.

## Pause, resume, edit

- **Pause** stops tracking; **Resume** starts a new period from today with the same settings. A paused goal keeps
  its progress.
- **Edit** changes a limit. A new amount, length or tags apply to the whole current period: spending since the
  period started still counts, so raising the limit on the 20th doesn't reset what you spent. Earlier periods keep
  their old settings in history instead of being rewritten, and an alert already sent for this period is not sent
  again. Changing the **Start date** moves
  the start of the current settings instead (it can't go before the previous settings ended); periods then repeat
  from the new date. Editing a paused limit resumes it from its start date.
- **Edit** on a goal changes it in place (target, tags, start date, deadline, already saved); its progress is
  recalculated.
  A limit cannot be turned into a goal or back — create a new one instead.
- Delete with hold-to-delete.

## Alerts

With Telegram linked, the bot sends a budget alert at **80%** and **100%** of a limit. Savings goals never trigger
limit alerts; instead the bot sends a one-time 🎉 message when a goal reaches its target. See
[Notifications](/docs/telegram/notifications/).
