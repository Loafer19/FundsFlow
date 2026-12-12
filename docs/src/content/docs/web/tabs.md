---
title: Tabs
description: Dashboard, Transactions, Calendar, Flow, Trend, Breakdown, and Goals & Limits in the FundsFlow web app.
---

On a computer the pages are in the [sidebar](/docs/web/overview/#sidebar): **Dashboard**, **Transactions** and
**Calendar** at the top, **Insights** (Flow, Trend, Breakdown) and **Plan** (Goals & Limits, Recurring). On a phone
they are grouped in a dock at the bottom — **Overview**, **Insights** and **Goals** — next to **Add** and **More**;
each group remembers the page you used last.

All pages use the period and tag filter selected at the top of the page.

## Dashboard

Stat cards for the selected period, each compared with the previous period: **Income**, **Expenses**, **Net**,
**Savings rate** (share of income kept), **Transactions**, and **Avg daily expense**. Below them:

- **Forecast** — expected income, expenses, and net at the end of the period, while it is still running.
- **Insights** — short notes such as the biggest change in a tag, the priciest weekday, and no-spend days.
- **Top spending tags** (top-level tags, each including its child tags) with their share and change; click one to
  filter by it.
- **Recurring** — next to Top spending tags when you have active expense recurring rules: an approximate
  monthly total (daily × 365/12, weekly × 52/12, yearly ÷ 12) and the yearly equivalent, how many are active,
  the next charge, and a bar per type (typeless rules under **No type**). The card is hidden when there are
  none, and is not included in printed reports. **View all** opens [Recurring](/docs/web/recurring/); click a
  type to open the list filtered to it.
- **Largest expenses** of the period; **See all** opens Transactions.
- **Balances Per Tag** — the balance of every [account](/docs/web/tags/#accounts) (its initial balance, its
  transactions, and transfers in and out), for **This period** or **All time**.

All of these live under **My cards**, together with cards you add yourself (**Add card**): a **Stat**, a **Chart**
over time, a **Pie**, or a **Metric tracker**. Each card's ⋮ menu changes its size (S, M, L) or hides it; drag the
handle to reorder, and **Reset to defaults** brings back the original set.

A **Metric tracker** follows a number you log by hand. A **Meter** (electricity in kWh, a car odometer) records
readings and shows what you used between them; linked to a category, it shows **Cost / unit** (for example, cost per
kWh or per km). A **Snapshot** logs values such as weight or a portfolio total.

## Calendar

- **Week / Month** — a day grid with each day's totals. Click a day to see its transactions and upcoming
  recurring payments.
- **Year** — a card per month with income, expenses, and the number of upcoming recurring payments; click a month to
  open it.

Cards at the top show actual **Income**, **Expenses**, and **Net** compared with the previous period, plus a
forecast that includes upcoming [recurring](/docs/web/recurring/) payments in the period.

## Goals & Limits

Your [goals and spending limits](/docs/web/budgets/) with progress for the current period, pause/resume, edit,
delete, and history. **+ New** adds one.

## Breakdown

Income and expenses by tag, as **Donuts** or a **List**. The donuts show top-level tags; the list shows every tag,
indented under its parent, with its amount and its change versus the previous period. A parent's amount includes its
child tags, and a transaction counts once per tag.

Click a donut slice or a tag in the list to open its details: total, transactions, and average amount versus the
previous period, the last 12 months, subtags, and the largest transactions (**See all** opens them in Transactions).

## Flow

Money flow as bars of income and expenses, grouped by **Day**, **Week**, or **Month**. Cards above the chart show
**Income**, **Expenses**, **Net**, and the average expenses per day, week, or month.

Click a bar to open Transactions for that day, week, or month.

**Compare with previous period** (on by default) overlays the previous period on the chart and shows the change on
the cards.

:::note
Weeks run Monday to Sunday. The first and last weeks only count the days inside the selected month or year.
:::

## Trend

A line chart of your running balance over the selected period, with cards for **Net**, **Avg daily change**, the
**Low** and **Peak** (with their dates) and, while the period is running, a **Forecast** of the net at its end.
**Compare with previous period** (on by default) shows the previous period's line and the change on the cards.

## Transactions

A table of all transactions in the period:

- **Search notes** to filter by note text, type name or field values.
- Sort by **Date** or **Amount** (click the column header).
- Each row shows the source icon, date, amount, type (when the transaction has one), tags, note and attachments. A
  type appears as a color stripe plus a **Type** column of field segments — see [Transaction types](/docs/web/types/).
- Click a tag to open its details, the same view as on Breakdown.
- A transfer shows ⇆ with its two accounts (and a fee, if any); a split transaction shows each category's share.
- Edit or hold-to-delete each row.
