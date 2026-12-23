---
title: MCP tool reference
description: All 53 tools exposed by the FundsFlow MCP server.
---

Amounts are **signed** plain numbers (no currency): negative for expenses, positive for income. Dates you send use `YYYY-MM-DD`, whatever date format you display. **Update tools are partial**: only the fields you pass change, and an update with no fields is refused.

Transaction responses (lists, single reads, create/update results, bulk results and `get_bootstrap`) use a **compact form**: `id`, `at`, `amount`, `kind`, `splits` (category splits), transfer fields (`transfer_from_tag_id`, `transfer_to_tag_id`, `transfer_fee`, `transfer_received_amount`, `transfer_fee_tag_id`), `note`, `source`, `transaction_type_id` with `field_values`, `location`, slim tag refs `{id, title, role, link_role?, link_amount?}` and an `attachments` summary. Empty optional fields are left out.

## Account

| Tool | Description |
| --- | --- |
| `get_me` | The signed-in user: id, name, email, `today` in your timezone, preferences (money format, date format, decimals, timezone) and the linked sign-in providers |
| `get_bootstrap` | Tags, transaction types, transactions (compact form), budgets and goals, and recurring rules in one request |
| `update_preferences` | Change money format (`de-DE`, `uk-UA`, `en-US`, `de-CH`, `en-IN`), date format (one of the app's styles, like `DD.MM.YYYY`), decimals, or IANA timezone (only the fields you pass) |
| `export_account` | The full JSON export: profile, tags, transaction types, transactions, budgets and goals, recurring rules, metric trackers with readings |
| `get_wallet_webhook_status` | Read-only status of the personal wallet webhook (Apple Pay / Google Wallet shortcuts): configured, enabled, default account tag, auto tag matching, last received time and count. Never returns or creates the webhook token |

## Tags

Tags have a `role`: `category` (what money is for) or `account` (a card, cash or jar with a balance, and an end of transfers).

| Tool | Description |
| --- | --- |
| `list_tags` | All tags, including archived ones (`archived_at` set), with `role`, `initial_balance`, `default_transaction_type_id` |
| `create_tag` | Create a tag (emoji required, optional parent). `role`: `category` (default) or `account`; `initial_balance` (accounts only, may be negative); `default_transaction_type_id`: the type a new transaction gets when this tag is picked first |
| `update_tag` | Update a tag by id; only the fields you pass change (`parent_id: null` makes it top-level; `default_transaction_type_id: null` clears the default type) |
| `delete_tag` | Archive a tag by id (and its children). Transactions keep the tag |
| `restore_tag` | Restore one archived tag (a parent's children stay archived) |

## Transactions

| Tool | Description |
| --- | --- |
| `list_transactions` | Transactions, newest first, in compact form, as `{total, returned, offset, transactions}`. Optional `period` or `from`/`to`, `type` (name or id), `tag_ids` (a parent includes its children), `kind` (`standard`/`transfer`), `q` (text in the note or a tag title), `source` (`web`, `telegram`, `recurring`, `mcp`, `monobank`, `import`, `webhook`), `has_attachments`, `has_location`, `has_splits`, and `limit` (default 50, max 500) with `offset` to page. For totals use `get_period_summary` instead |
| `get_transaction` | One transaction by id, in compact form |
| `create_transaction` | Create one transaction (source recorded as MCP) |
| `create_transactions` | Create up to 50 transactions, all-or-nothing |
| `update_transaction` | Update a transaction by id; only the fields you pass change (`tags`: leave out to keep, `[]` to clear) |
| `update_transactions` | Update up to 50 transactions, all-or-nothing; each item needs `id`, other fields optional (`tags`: leave out to keep, `[]` to clear) |
| `delete_transaction` | Delete a transaction by id |
| `delete_transactions` | Delete up to 50 transactions by id, all-or-nothing |

`create_transaction`, `update_transaction` and each item of `create_transactions` / `update_transactions` also take
`transaction_type_id`, `data` (field values by key, e.g.
`{"liters": 40, "price_per_liter": 58.9}`) and `add_options` (new choices for *one of* / *several of* fields).
`amount` can be left out when the type has a computed field that fills it; the result is saved as an expense.

**Category splits.** `splits: [{tag_id, amount}]` gives each category tag its own part of one income/expense (positive amounts, at least two category tags, one part for every category tag on the row, together at most the absolute amount; account tags cannot be split). On update, leaving `splits` out keeps the current split while the tags and amount still fit it; `null` or `[]` clears it.

**Transfers.** A move between two of your accounts: `kind: "transfer"`, a positive `amount` (what was sent), `from_tag_id`, `to_tag_id` (account tags), no `tags` or type. Optional `fee` (≥ 0, paid on top of the amount sent), `fee_tag_id` (a category for the fee; the fee then counts as spending of that category; `null` clears) and `received_amount` (what arrived, when a currency exchange makes it differ from the amount sent; `null` = same as sent). On update, `kind: "transfer"` turns an income/expense into a transfer, and `kind: "standard"` with a signed amount turns a transfer back.

**Location.** `location: {lat, lng, title?, address?}` records where it happened; `null` clears it on update.

**Metric readings.** `create_transaction` and `update_transaction` accept `metric_readings: [{tracker_id, value, note?}]`: each reading is logged on its tracker with the transaction's date after the transaction is saved (a reading already logged that day with the same value is skipped). The result is `{transaction, metric_readings: {logged, skipped, failed?}}`.

## Transaction types

| Tool | Description |
| --- | --- |
| `list_transaction_types` | All types with their fields (keys, kinds, units, options, formulas), archived ones included |
| `analyze_transaction_type` | Totals and field stats for one type (name or id): count, signed total, average, and sum/avg/min/max for numeric fields (liters, price per liter, …). Optional `filters` (e.g. `fuel=A-95`), `period` (`this_year`, `this_month`, …) or `from`/`to`, and `group_by` (`none`, `month`, or a field key) |
| `create_transaction_type` | Create a type: name, emoji, color, up to 30 fields, default tags |
| `update_transaction_type` | Update a type by id; send existing fields with their keys (a field left out is hidden, its values kept) |
| `delete_transaction_type` | Archive a type by id; its transactions keep the type and values |
| `restore_transaction_type` | Restore one archived type by id |

## Analytics

Totals follow the web app: transfers are not income or expenses, except a transfer fee with a category, which counts as spending of that category; a category split counts each tag's part only.

| Tool | Description |
| --- | --- |
| `get_tag_balances` | Analytics **Balances Per Tag**: income, expense (signed), transfers in/out, net (the balance) and count for each account tag (`role: account`; a parent includes its children). Transfers out count what left (sent + fee), transfers in what arrived. Default all time; optional `period` or `from`/`to`, `type`, `tag_ids`, `include_zero` (default true) |
| `get_period_summary` | Period totals: income, expense (signed), net and count (default `this_month`, or `from`/`to`). Optional `type`, `tag_ids`, and `compare` (default true) for the previous period |
| `get_tag_breakdown` | Spending and income per category tag, like **Top spending tags**: categories only, a parent includes its children, splits count each part, categorised transfer fees count as spending. `level` `top` (default) or `all`, `flow` `expense` (default), `income` or `all`, optional period, `type`, `tag_ids`, `compare`; also returns untagged totals |
| `list_dashboard_cards` | **My cards** on Analytics in order: custom cards (`stat`, `chart`, `pie`), built-in widgets (`forecast`, `insights`, `top_spending_tags`, `recurring`, `largest_expenses`, `account_balances`) and metric tracker cards (`metric_tracker`), with ids, keys, kind, size and current numbers (optional `period` or `from`/`to`; default this month) |
| `add_dashboard_card` | Add a custom card: `kind` `stat` (one number vs the previous period, or `metric: fields` for every number field of the type), `chart` (`line`/`bar` over time, optional `split` by `tag` or a field → up to 6 series) or `pie` (`split` required). Filters: `type`, `tags`, `filters` (`{"station": "WOG"}`, needs `type`); `metric` (`amount` or a number field), `agg` (`sum`, `avg`, `count`, `min`, `max`), `flow` (`expense`, `income`, `all`), `size` (`S`, `M`, `L`) |
| `update_dashboard_card` | Change a card: `card` is an id or a built-in widget kind. Only the fields you pass change (a custom card's other settings are kept); `kind` switches a custom card between `stat`, `chart`, `pie`. Built-in widgets and tracker cards only change `size` |
| `reorder_dashboard_cards` | Set the order of My cards: `cards` = ids and/or built-in kinds in the wanted order; the rest follow |
| `preview_dashboard_card` | Compute a `stat`, `chart` or `pie` card without saving it |
| `remove_dashboard_card` | Remove a card by id, or hide a built-in widget by its kind. Removing a metric tracker card deletes the tracker and its readings |

## Metric trackers

A tracker logs a number by hand: a **meter** (kWh, km: usage between readings) or a **snapshot** (a value at a date, e.g. investments). Each tracker has a card in My cards.

| Tool | Description |
| --- | --- |
| `list_metric_trackers` | Trackers with unit, mode, linked category `tag_id`, `card_id`, latest numbers (value, change, cost per unit for meters) and readings (newest first, with the change from the one before) |
| `create_metric_tracker` | Create a tracker: `title`, `unit`, `mode` (`meter` default, or `snapshot`), optional `tag_id` (category tag) and `size` |
| `update_metric_tracker` | Update a tracker by id; only the fields you pass change (`tag_id: null` unlinks) |
| `delete_metric_tracker` | Delete a tracker with its readings and its card (permanent) |
| `add_metric_reading` | Log a reading: `tracker_id`, `value`, `recorded_at` (YYYY-MM-DD), optional `note` |
| `delete_metric_reading` | Delete one reading: `tracker_id`, `reading_id` |

## Attachments

| Tool | Description |
| --- | --- |
| `attach_transaction_file` | Attach a JPEG, PNG, WebP, HEIC, or PDF (max 8 MB, 5 per transaction; HEIC is saved as JPEG) from base64 content or an `https` URL |
| `list_transaction_attachments` | Attachment metadata for a transaction |
| `get_transaction_attachment` | Download an attachment (images are returned as images) |
| `delete_transaction_attachment` | Delete an attachment |

## Budgets and goals

| Tool | Description |
| --- | --- |
| `list_budgets` | All budgets: limits (`type: limit`; active ones include `current_period`: start, end, amount, spent, left, percent, days left, status, plus `scope` when limited by type or field) and goals (`type: goal`) with `goal_type` (`savings`, `runway`, `streak`, `debt`, `savings_rate`), `goal_config` and a `progress` object (status `completed`, `paused`, `on_track`, `behind`, `in_progress`, `broken`, `no_data`) |
| `create_budget` | Create a limit: either `tag_ids` (at least one; a parent tag includes its child tags) OR `scope` (`{kind: "type", type_id}` or `{kind: "field_sum", type_id, field}`), plus amount, `week`, `month`, or `year`, and optional `start_date`. Or a goal: `type: goal` and `goal_type`: `savings` (default; tags, amount = target, optional `start_date`, `target_date`, `start_amount`), `runway` (`goal_config.target_months` required, `lookback_months`; optional account `tag_ids`), `streak` (`goal_config.target_days` required, `daily_limit`; `tag_ids` required), `debt` (amount = debt, `goal_config.initial_paid`; optional `tag_ids`), `savings_rate` (`goal_config.target_rate` 1–95 % required) |
| `update_budget` | Update a budget; fields you leave out keep their current values. Limits: a new amount, length, tags, or `scope` apply to the whole current period (pass `scope: null` with `tag_ids` to switch back to tags; history is kept); `start_date` moves the start of the current period in place; goals are edited in place (`goal_config` merges with the stored settings). The type and goal kind cannot change |
| `delete_budget` | Delete a budget |
| `pause_budget` | Pause a budget |
| `resume_budget` | Resume a paused budget |

## Recurring rules

| Tool | Description |
| --- | --- |
| `list_recurring` | All recurring rules |
| `create_recurring` | Create a rule: `daily`, `weekly`, `monthly`, or `yearly`. Optional `transaction_type_id` and `data` (Period and Next charge are filled from the schedule when the type has those fields). A recurring transfer: `kind: "transfer"`, positive amount, `from_tag_id`, `to_tag_id` |
| `update_recurring` | Update a rule; only the fields you pass change (`tags`: leave out to keep, `[]` to clear; `ends_at` or `transaction_type_id` null clears it), optional `data`; transfer fields as on create |
| `delete_recurring` | Delete a rule |
