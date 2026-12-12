---
title: Tags & Accounts
description: Organize FundsFlow transactions with emoji tags and nested categories, and track accounts with balances and transfers.
---

Open **Tags & Accounts** in the sidebar (under **Library**; on a phone, **More → Tags & Accounts**) to see, add, edit,
and archive tags. New accounts start with a set of starter tags.

Each tag has:

- **Title**
- **Parent** — optional. Nest tags (for example *Fast Food* under *Food*). A parent includes its children everywhere:
  totals on Breakdown and the Dashboard, the tag filter, limits, savings goals, reports, and the Telegram bot. A
  transaction with several tags under one parent counts once for it.
- **Emoji** — chosen from a picker.
- **Role** — a **category** (what money is spent on or comes from) or an **account** (where it is: a card, cash, a
  jar). See [Accounts](#accounts).
- **Default type** — optional. Picking the tag on a transaction selects this [type](/docs/web/types/) (for example,
  Car → Fuel).

Archiving a tag uses hold-to-archive. A parent is archived with its children. Archived tags sit at the bottom
of the list with **Restore**; restoring a parent does not restore its children. Archived tags leave the picker,
the tag filter, and new transactions, but stay on records that already have them.

Tags can also be created from Telegram with
[`/newtag`](/docs/telegram/commands/#newtag) or by asking the [AI assistant](/docs/telegram/ai-assistant/).

A [transaction type](/docs/web/types/) can add default tags to every new transaction of that type.

## Accounts

An account tag has an optional **Initial balance**. Its balance — the initial balance, plus its transactions, plus
transfers in and out — appears in **Balances Per Tag** on the [Dashboard](/docs/web/tabs/#dashboard). Accounts are
also what a **Transfer** moves money between (see [Transactions](/docs/web/transactions/#transfers)), and what the
[wallet webhook](/docs/web/settings/#connections) and the express quick add on a phone prefill.

## Filter by tag

Use **Filter tags** at the top of the page to show only some tags, or **Untagged** transactions, across all tabs.
Selecting a parent tag also shows transactions with its child tags.
