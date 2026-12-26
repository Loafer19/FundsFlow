---
title: What's new
description: What's new in FundsFlow 3.1 — a smarter in-app AI assistant, MCP Server 2.0, Telegram search and exports, and clearer accounts and transfers across the app.
---

FundsFlow 3.1 builds on 3.0: the in-app AI assistant understands everything 3.0 added and remembers your chats, the
MCP server catches up with 3.0, the Telegram bot can search and export your transactions, and accounts and transfers
look the same everywhere. Self-hosting and technical changes are listed in the
[GitHub releases](https://github.com/Loafer19/FundsFlow/releases).

## 3.1.0 — 26 December 2026

### In-app AI assistant

- **Everything from 3.0.** The assistant works with transfers (including fees and currency exchange), split
  transactions, goals and limits, and metric trackers, and can create and change them.
- **Chat history.** Your conversation is saved, so it is still there after a reload. **New chat** starts fresh.
- **Memory.** Ask the assistant to remember something, such as “Salary arrives on the 5th”. **Settings → Assistant
  memory** lists what it keeps: add a note, keep or remove a guess, or turn off guesses about your habits.
- **Voice.** Tap the microphone to record a message (up to two minutes); it is turned into text in the input box.
- **Edit before you confirm.** A Confirm card has **Edit**, which opens the matching form filled in with the
  proposal, so you can adjust it before saving.

### MCP Server 2.0

- MCP clients such as Claude and Cursor can now use the 3.0 features too: split transactions, transfers with fees
  and currency exchange, metric trackers, goals, dashboard cards, and the same filters as the app.

### Telegram bot

- **/find** searches your transactions by note, tag or exact amount. Switch between **This month** and **All time**,
  see a total for what was found, and open any result.
- **Same-name tags.** When two tags share a name, the bot adds the parent tag, for example
  *Groceries (Home)* and *Groceries (Office)*.
- **Edit a limit in /budgets.** **✏️ Edit limit** changes a spending limit with quick steps (±50, ±100, ±250,
  ±500) or an exact amount you reply with.
- **Inactivity reminder.** Turn on **Inactivity reminder** in **/notifications** to get a gentle note at 20:00 your
  time when nothing has been logged for three days.
- **Export a month.** **📥 Export CSV** in **/month** sends that month's transactions as a CSV file in the chat.

### Accounts, transfers and the table

- **Accounts as mini-cards.** Accounts show as small neutral cards instead of plain tags, and **Tags & Accounts**
  lists **Accounts** and **Categories** separately. Tag pickers and the tag filter do the same, so an account looks
  the same in Transactions, Calendar, Recurring, Tags & Accounts and every picker.
- **Clearer transfers.** Transfer amounts use a high-contrast outline that stays readable on dark themes, and the
  fee (`+fee`) or exchange amount sits right next to the amount as a small chip.
- **Amounts line up.** In Transactions, amounts are right-aligned with fixed-width digits, so large and small sums
  are easy to compare.
- **Days stand out.** When several transactions share a day, the repeated dates are faded, and a stronger line
  separates one day from the next.
- **Calendar day list.** A transfer with a note or a fee uses two lines in the day panel, so account names are no
  longer cut off.

### Quality of life

- **Paste files.** Paste a screenshot or file from the clipboard straight into the transaction form.
- **Metric readings.** When a transaction's tags are linked to a metric tracker, the form lets you add the reading
  right there.
- **Themes.** 18 themes grouped into **Light**, **Dark** and **Fun**.
- **Pages instead of windows.** Tags & Accounts, Types and Recurring are full pages, the period switcher stays put,
  and pages no longer scroll sideways.
- **On a phone,** Transactions is a stacked list grouped by day: tap a row to edit it.
- **Polish** to forms, Settings and Calendar after 3.0.

### Self-hosting

- **Migrations:** run `php artisan migrate`. New: `agent_messages` (saved assistant chat) and `memories`
  (assistant memory).
- **Docker:** the backend image pins `phpredis 6.3.0`, which fixes a build error.
- **MCP 2.0.0:** splits, transfer fees and currency exchange, metrics, goals, dashboard cards and filters.
- **Telegram:** the bot command list adds **/find**, so run `php artisan telegram:webhook-set` to update the
  command menu. The inactivity reminder is sent by the hourly scheduler (`telegram:inactivity-nudge`).

## 3.0.0 — 12 December 2026

### A new workspace

- **Sidebar.** On a computer, everything lives in a sidebar on the left: **Dashboard**, **Transactions** and
  **Calendar** at the top, then **Insights** (Flow, Trend, Breakdown), **Plan** (Goals & Limits, Recurring) and
  **Library** (Tags & Accounts, Types), with **Import** and **Settings** pinned to the bottom. **Add Transaction**
  sits at the top of the sidebar, and **Ctrl+K** / **⌘K** opens the assistant. The period bar (Week / Month / Year,
  the date, **Filter tags**) and **Ask AI** share one row above the content.
- **Collapse it.** **«** shrinks the sidebar to a slim icon rail with tooltips, so charts and tables get the full
  width. FundsFlow remembers your choice.
- **Profile menu.** Your name at the bottom of the sidebar opens a menu with **Docs**, **Feedback** and **Log out**
  (in the icon rail, click your avatar).
- **Clearer names.** Analytics is now **Dashboard**, List is **Transactions**, the Tags tab is **Breakdown**,
  Manage Tags is **Tags & Accounts**, and Budgets is **Goals & Limits**. Printed reports use the same names.
- **Drawers.** Add and Edit forms for transactions, recurring rules, tags, goals and limits open as a panel on the
  right, so the page you were on stays in view.
- **On a phone** nothing moves: the bottom dock (**Overview · Insights · Goals · Add · More**) stays, with
  full-width tabs and a tidier **More** sheet.

### Accounts, transfers and splits

- **Accounts.** Mark a tag as an **account** (a card, cash, a savings jar) in **Tags & Accounts** and give it an
  **Initial balance**. Its balance appears in **Balances Per Tag** on the Dashboard: the initial balance, plus its
  transactions, plus transfers in and out. This replaces the **Show in Balances** switch: tags you had marked become
  accounts (the built-in expense categories stay categories).
- **Transfers.** **Add Transaction** has **Expense · Income · Transfer**. A transfer moves money from one account to
  another without counting as income or an expense. Add a **fee** (with an optional category, such as Bank fees),
  or a different **received amount** when the money changes currency. Transfers show with ⇆ in Transactions, the
  calendar and Recurring, and recurring rules can be transfers too (for example, a monthly “To savings”).
- **Split amount.** Spread one transaction across several categories, such as a supermarket receipt that is part
  groceries and part home. Each category gets its own share in totals, Breakdown, limits and goals.
- **monobank** payments between two of your own cards become one transfer when both cards map to account tags.
- The assistant and MCP can create and edit transfers too.

### Goals & Limits

- **Five goal types** next to spending limits: **Savings** (save toward a target, as before), **Runway** (how many
  months your accounts would last at your usual spending), **Streak** (days in a row under a daily cap on chosen
  categories, such as no cafés for two weeks), **Debt payoff** (pay down a loan by a date, with what you already
  paid before) and **Savings rate** (the share of income you keep each month, with a month-by-month record).
- **+ New** opens one picker with all six kinds (**Spending Limit**, **Savings**, **Runway**, **Streak**,
  **Debt payoff**, **Savings rate**): one click and you are in the right form. Edit keeps the type and shows it
  as a badge.
- Each card shows what matters for its type: months of runway, the current and best streak, percent paid and an
  estimated payoff date, or the savings rate against your target.
- The Telegram bot's goal messages and the **weekly digest** use the same headline for every goal type.

### Dashboard and My cards

- **My cards** holds all six built-in cards (Forecast, Insights, Top spending tags, Recurring, Largest expenses
  and Balances Per Tag) together with your own Stat, Chart and Pie cards. Resize, reorder, hide and bring back any of
  them, or use **Reset to defaults**.
- **Metric trackers.** Track any number over time with its own card: a **Meter** (electricity in kWh, a car
  odometer in km) records readings and shows what you used between them, and a **Snapshot** logs values like
  weight or a portfolio. Link a meter to a category and it shows **Cost / unit**, such as 10.89 per kWh or
  1.31 per km.
- **Default type on tags.** Give a tag a **Default type** (for example, Car → Fuel) and picking that tag selects
  the type for you, ready for its fields.

### Apple Pay and Google Wallet

- **Settings → Connections → Wallet webhook** gives you a personal URL. An iOS **Shortcuts** automation sends each
  Apple Pay purchase there, and on Android **MacroDroid** or **Tasker** does the same for Google Wallet (or your
  bank's app) notifications. The payment appears in FundsFlow a second later, from any bank.
- Pick a default account and turn on **Auto-match category from past merchants**. **Send test transaction** checks
  the setup, and **Rotate token** replaces a leaked URL. Step-by-step instructions are on the same screen.

### Quick add on phones

- **Add Transaction** on a phone opens an express form: the amount is focused with a number keyboard, the six
  categories you use most are one tap away, the account is prefilled from your last transaction, and **More
  details** (note, split, type, files) opens only when you need it. Amount, category, Save: three taps.

### Polish

- **Calendar:** recurring payments land on the right dates, empty “vs 0” comparisons are hidden, compact cards on a
  phone, a day list, and a tag filter for upcoming payments.
- **Money Flow:** a broken axis keeps one big previous-period bar from squashing the chart, a year is grouped by
  month, and there is a legend and compact cards on a phone.
- **Recurring:** one form for Add and Edit with a sticky footer, a delete confirmation, ISO dates, and a row menu on
  a phone.
- **Settings:** edit your name, set the date format and timezone, unlink a login, and delete your account from
  **Danger zone**.
- **Sign-in:** a cleaner login screen, onboarding actions and password reset.
- **Telegram bot:** consistent wording, a confirmation before **/unlink**, and command suggestions. Receipts without
  a year get the nearest past date.

### Self-hosting

- **Migrations:** run `php artisan migrate`. New: account role and initial balance on tags, transfers on
  transactions, a wider dashboard card kind, a default transaction type on tags, metric trackers and readings,
  expanded goal types, wallet webhooks, `password_set_at` on users, and campaign attribution tables.
- **MCP 1.7.0:** partial updates (only the fields you pass change), tag-safe bulk updates, a slimmer `get_me`,
  server `instructions` on initialize, enums in tool schemas, paging on `list_transactions`, and a rate limit of
  120 requests per minute per token (`MCP_RATE_LIMIT_PER_MIN`).
- The wallet webhook is public at `POST /api/webhooks/wallet/{token}` (rate limited to 60 requests per minute).
- Bot command list is unchanged; `php artisan telegram:webhook-set` is not required for this release.

## 2.6.0 — 1 December 2026

### Web app

- **Types modal.** Manage Types is easier on a phone: fields sit in a flat list, you can start a type from a
  template (Fuel, Restaurant, Subscription, Workout and others), and a preview shows how it will look. Closing
  with unsaved edits asks you to discard them.
- **Goals.** Each goal card has a menu and a **Contribute** button that opens **Add Transaction** with the goal's
  tags already picked. The goal form is tighter, and on a phone Recurring, Tags and Types stay in **More** so the
  header fits on one row.
- **Tags.** **Manage Tags** is a collapsible tree with a search box and a transaction count on each tag. Branches
  you open stay open for the session. Add and Edit share one form, with an unsaved-changes warning if you close
  mid-edit. The row menu has Edit, Add child tag and Archive. An empty account can start from a ready-made set
  (Daily life, Business or Travel).
- **Tag distribution.** Colors stay the same from one period to the next. Click a slice or a row to drill down;
  a breakdown list sits under the chart. The view no longer overflows sideways on a phone.
- **Trend.** The previous period is drawn muted; if there is nothing to compare, the chart stays clean. A year is
  plotted by month, today is marked, and a legend names the series. On a phone the summary cards are more compact.
  Click a point to open the List for that day or period.
- **Add and Edit Transaction** are one form. Save, Update and Delete stay visible in a sticky footer. Selected
  tags show as chips; a **Tags** button opens the tree instead of taking half the form, and long tag names are no
  longer clipped. Closing with unsaved edits asks you to discard them, and reopening Edit starts clean. Delete
  asks for confirmation (no hold-to-delete). **Ctrl+S** / **⌘S** saves while the modal is open. Save stays
  disabled until there is an amount.
- **Clearing type fields.** Emptying a custom type field in Edit — including a date — actually clears the stored
  value, instead of leaving the old one in place.
- **UX polish.** **Clear all** resets the List filters (tags, Untagged, search and a picked day), including from
  an empty filtered state; import has the same for "No rows in this filter". Period, tag filter, search, Compare
  and List grouping/sort are remembered. Amounts on Analytics and the calendar are not clipped (the tooltip shows
  the amount). Logged-out empty states go to **Log in**. Confirmations for Undo, Disconnect, and similar actions
  use in-app dialogs with a named button. Loading states use a short label, not a bare spinner, and failed
  requests show a clear message (with Retry where it helps, such as import).
- **/privacy.** A public privacy page is linked from the footer.

### Telegram bot and assistants

- MCP tools can fetch **Balances Per Tag** and a **period summary** (the same figures as Analytics), filter
  `list_transactions` by period, type and tags, and **restore** an archived transaction type.

### Self-hosting

- No new migrations.
- **MCP 1.6.0:** `get_tag_balances`, `get_period_summary`, optional period/type/tag filters on
  `list_transactions`, and `restore_transaction_type`. The MCP image includes the analytics tools, and a deploy
  is checked against the public MCP health endpoint as well as the web app.
- Bot command list is unchanged; `php artisan telegram:webhook-set` is not required for this release.

## 2.5.0 — 22 November 2026

### Web app

- **Types on recurring rules.** Add Recurring and Edit Recurring let you pick a type and fill its fields, just
  like a regular transaction. Period and Next charge on a Subscription (or any type with those fields) follow the
  rule's frequency and next date, and stay read-only. Each generated transaction copies the type and values, with
  Next charge set to that occurrence's date.
- **Recurring card on Analytics.** Next to Top spending tags: an approximate monthly and yearly total of
  active expense recurring rules, how many are active, the next charge, and a bar per type (typeless rules
  under **No type**). **View all** opens Recurring; click a type to filter the list. The card is hidden when
  there are none.
- **Recurring list** shows type segments for typed rules.
- **Limits per type or numeric field.** On the Budgets tab, a spending limit can now **Limit by** **Tags**, **Type** (all expenses of a transaction type), or **Field** (the sum of a numeric field like Tips or Liters). Limit cards show a clickable type/field badge that opens its analytics.
- **My cards on Analytics.** Add your own cards under **My cards**: a **Stat** (a total, average, count, min or max of the amount or a number field, compared with the previous period), a **Chart** over time (line or bar, optionally split by tag or a field value such as Station, up to 6 lines), or a **Pie** (share by tag or field value). Each card can filter by type, tags and a field value (Station = WOG) and follows the Analytics date range. The ⋮ menu switches the size (S, M, L) and has Edit and Delete; drag the handle to reorder. The editor shows a live preview.
- **Places on transactions.** A place pinned from Telegram shows in **Edit Transaction** under **Place**, with a
  button to open it in Google Maps and one to remove it.
- **Add to home screen (Mini App).** In the Telegram Mini App, **Settings → Appearance** offers **Home screen → Add**
  where Telegram supports it (Telegram 8.0+).
- **Archive tags.** In **Manage Tags**, hold-to-archive replaces delete. Archiving a parent archives its children.
  Archived tags sit at the bottom of the list with **Restore** (a restored parent does not restore its children).
  They leave the picker, the tag filter and new transactions, but stay visible on records that already have them.
- **Place ratings in Type analytics.** Types with a **Rating** field (including the default **Restaurant** type, which now includes a 1–5 **Rating** field) show a **Best rated / Best value** card grouped by place in Overview, comparing average rating, visits, average check, and rating per 100 spent.

### Telegram bot and assistants

- `/recurring` (text list) shows the type and service when a rule has them. The command itself is unchanged.
- The assistant and MCP `create_recurring` / `update_recurring` tools accept `transaction_type_id` and `data`.
- **Smarter type and field filling from receipts and messages.** When the assistant reads a receipt photo or PDF (in Telegram or on the web) or logs a transaction from free text, it picks the matching transaction type and fills its fields from the receipt — for example liters, price per liter, fuel grade, and station for Fuel, or the store name for Groceries — and shows them on the confirmation card.
- The assistant and MCP can answer type-field questions (“how much did I spend on A-95 this year?”, liters in October, average price per liter) with `analyze_transaction_type`.
- The assistant and MCP can list, add and remove Analytics cards (`list_dashboard_cards`, `add_dashboard_card`, `remove_dashboard_card`); in the assistant, adding or removing asks for Confirm.
- `budget_status`, `update_budget`, and MCP budget tools support type and numeric-field limit scopes (`scope`).
- **Rich cards when widgets are refused.** Widget → rich message → plain text: if Telegram refuses widgets, `/month`,
  `/recent`, `/budgets`, `/recurring`, the weekly digest, limit alerts and recurring reminders come as rich cards
  with tables and bars; if rich messages are refused too, as plain text. The pinned month summary switches to a rich
  card that keeps updating. Self-hosters can turn rich messages off with `TELEGRAM_RICH_MESSAGES=false`.
- **Recurring reminders with buttons.** **✓ Done** logs the payment today, **⏰ +1 day** reminds again tomorrow
  evening, **⏭ Skip** skips this payment; after any of them **↩️ Undo** puts things back for a day.
- **Locations.** Send a location or venue as a reply to a transaction card to pin the place to it. A location
  without a reply offers your recent transactions to choose from, or **✕ Ignore**.
- **Status while working.** In a private chat the bot shows a short status (*Thinking…*, *Analyzing receipt…*,
  *Transcribing voice…*, the tool it's running) instead of a silent wait.
- **No fake “saved”.** If the assistant's reply says something was saved or changed but no change was actually made,
  it is asked to check and fix it before answering, on Telegram and on the web.

## 2.4.0 — 20 November 2026

### Web app

- **Transaction types with your own fields.** Make a *Fuel* type with Liters, Price per liter and a Station, a
  *Groceries* type with the store, or a rating for restaurants. A computed field (`liters * price_per_liter`) can fill
  the amount, and you can still type your own. Pick the type in **Add Transaction**. Manage types with the **Types**
  button in the header, or in **Settings → Data & reports → Manage Types**. New accounts start with ⛽ Fuel,
  🛒 Groceries, 🔄 Subscription and 🍽 Restaurant. [Learn more](/docs/web/types/)
- **Type column.** In the List, Calendar, largest expenses and tag details, a colored stripe and a **Type** column
  split the type and its values into segments: *⛽ Fuel | 40 l | 58,90 ₴ | +1*. The type is tinted with its color;
  the values stay grey. Hover a segment to see the field name; *+N* lists the rest.
  [Learn more](/docs/web/types/)
- **Type analytics.** Click a type segment, or **Analytics** in Manage Types, to see counts, totals, the average, a
  month-over-month comparison, top field values and numeric trends (**Overview**), plus a breakdown of spend by a
  field (top values and *Other*) as a pie and six-month stacked bars (**Breakdown**).
  [Learn more](/docs/web/types/#type-analytics)
- **Types in bank imports.** The import preview suggests a type for known merchants (OKKO → Fuel, Silpo →
  Groceries, Netflix → Subscription) and lets you set one per row or for the whole file.
  [Learn more](/docs/web/import/#preview-page)
- **Photos and files together.** The assistant accepts receipt photos and statement files in one message, in any
  order, including a paste from the clipboard. If the text already has an amount, no AI assist is used. A single CSV
  no longer fails to preview. [Learn more](/docs/web/assistant/#receipt-photos)

### Telegram bot

- **Types in the bot.** Write `Fuel: 40 l at 58.9` and the assistant saves a *Fuel* transaction with its fields and
  the amount from the total. Anything that doesn't fit a field is kept in the note. `/recent` shows the type and its
  fields. [Learn more](/docs/web/types/#with-the-assistants)
- **Assistants manage types.** In the web app or in Telegram, ask *create these types: Fuel (liters, price/l, fuel type,
  station, total), Groceries, Subscription, Restaurant* and confirm one card. You can also add, rename or hide fields,
  change options and default tags, or archive a type the same way.
- **Text cards when widgets are blocked.** Since 13 November 2026 Telegram has been refusing widgets for general
  bots, even in a private chat. When that happens, `/month`, `/budgets`, `/tags`, `/recent`, `/recurring`,
  `/notifications` and ➕ Add come as text, and **✏️ Edit** turns the card into an editor with buttons for the
  amount, tags, date and note, plus delete and attach. The bot tries widgets again after about an hour, so they
  return on their own if Telegram allows them. Groups already used these text cards.
  [Learn more](/docs/telegram/quick-add/#edit-a-transaction)
- **Receipt tags from your tags.** Suggested tags on a receipt now come only from your existing tags, not invented
  names. [Learn more](/docs/telegram/receipts/)

## 2.3.0

### Web app

- **Grouped tabs.** Tabs are now grouped into **Overview** (Analytics, Calendar, List), **Plan** (Budgets, Tags) and
  **Charts** (Flow, Trend), and each group remembers your last tab. On a phone they sit in a dock at the bottom, with
  **Add** and **More** next to them. [Learn more](/docs/web/tabs/)
- **Settings in a side panel** with five sections: Appearance, Account, Connections (Telegram, MCP, monobank),
  Data & reports, and Support. [Learn more](/docs/web/settings/)
- **An Import page.** **Import** on the List tab (or **More → Import** on a phone) opens a page with your past imports;
  pick a file there to preview it. [Learn more](/docs/web/import/)
- **Forecast on the Trend chart.** A dashed line shows where your balance is heading for the rest of the period.
- **Design polish:** a close button on every dialog, clearer toggles, tag pickers in popovers, dates as DD.MM.YYYY in
  forms, friendlier empty screens and consistent messages.
- **No more “This view failed to load” after an update.** If the app was open during an update, it now reloads
  itself once to load the new version.

### Telegram bot

- **Live widgets.** `/month`, `/budgets`, `/tags`, `/recent`, `/recurring` and `/notifications` open small widgets
  in a private chat that update by themselves after every transaction. ➕ **Add** is a keypad that never uses AI.
  [Learn more](/docs/telegram/commands/)
- **Just write it.** Every text or voice message goes to the assistant, so `кава 80`, `+15000 salary` or
  `40 taxi yesterday` work in any language. [Learn more](/docs/telegram/quick-add/)
- **A simpler menu.** Six buttons below the message field (Add, Recent, Month, Budgets, Tags, Recurring), 12
  commands, and a shorter `/start` and `/help`.
- **Edit and Undo on every new card.** **✏️ Edit** opens an editor with a keypad, expense or income, date arrows,
  tag chips and a note; **↩️ Undo** removes a new entry within 5 minutes. Receipt drafts use the same editor.
  [Learn more](/docs/telegram/quick-add/#after-saving)
- **Clearer confirmations.** When the assistant wants to change something, the card shows only what changes
  (old value crossed out) and turns into the result after you tap **✅ Confirm** or **↩️ Cancel**.
- **Alerts with progress bars.** Budget alerts, reached savings goals and the weekly digest come as widgets with
  bars and buttons to open your budgets or the month. [Learn more](/docs/telegram/notifications/)
- **Reminders before recurring payments.** The evening before a payment the bot reminds you, with **Skip** and
  **Pause**. [Learn more](/docs/telegram/notifications/#recurring-reminders)
- **Pinned month summary.** Turn it on in `/notifications` to keep a live `/month` pinned at the top of the chat; a
  new one is pinned when the month changes. [Learn more](/docs/telegram/notifications/#pinned-month-summary)
- **10 AI assists a day** by default, up from 5.
- **Other currencies.** Tell the assistant *it was $50* or *і це 2200 доларів* and it converts the amount at the
  official NBU rate for that day, keeping the original in the note. [Learn more](/docs/telegram/ai-assistant/)
- **Files on existing transactions.** **📎 Files** in `/recent` lists a transaction's files with **Send** and 🗑 for each
  and **+ Attach** to add a photo or PDF (a reply to a transaction's card works too) instead of starting a new receipt.
  [Learn more](/docs/telegram/receipts/#attach-to-an-existing-transaction)
- **iPhone photos and WebP.** HEIC photos can be attached everywhere (web, Telegram, MCP) and are saved as JPEG;
  WebP and HEIC receipts are read by AI too instead of asking for the amount.
- **`/summary` and `/analytics` are gone.** Use `/month`, or ask the assistant about any period.

## 2.2.0

- **Monobank sync.** Connect a personal token in Settings → Bank: cards sync automatically, including the last 31
  days, with auto-tagging and optional Telegram pings. UAH jars can be tracked as savings goals. Purchases you
  delete stay deleted, even after **Sync now**. A small bank icon in the List shows where a transaction came from.
  [Learn more](/docs/help/monobank/)
- **Import preview.** Click **Import** on the List tab (or send a file to the assistant) and a preview page opens
  before anything is saved. It finds duplicates and transfers between your own cards, lets you match the bank's
  categories to your tags, tag a shop in bulk or skip rows, and then import — or undo the whole batch later. The
  bank's file format is remembered for next time. The assistant opens that page; the Telegram bot
  sends a link instead of importing right away. [Learn more](/docs/web/import/)

## 2.1.0

- **Ask for help right from the app.** Click **Feedback** in the footer to report a problem or share an idea.
  Follow your requests and our replies in **Settings → Support**; replies also reach you in Telegram if it's linked.
- **Or from Telegram.** Send `/support` with your message, or just tell the assistant something isn't working.
- **See what's new after an update.** A short list of highlights appears once when the app updates, with a link to
  this page.
- **Answers to common questions.** A new [FAQ](/docs/help/faq/) covers sign-in, Telegram, imports, budgets and more.
- **Parent tags include their child tags everywhere.** A limit or savings goal on *Food* now also counts *Groceries*
  and *Restaurants* under it, so you don't have to pick every subtag. The same goes for the tag filter, the Tags
  tab, reports and the Telegram bot. A transaction is still counted only once.
  [Learn more](/docs/web/tags/)

## 2.0.1

- **See your totals under the List.** Below the table you now get income, expenses and net for the period, plus
  averages: spend per day, average expense, days with spending, and your busiest day. They follow the period, tag
  filter, picked day and search.
- **No more empty screens while loading.** Right after you sign in, a short “Loading your data…” shows until
  your numbers are ready.
- **A tidier footer** with the app version (opens this page), the Telegram bot and Feedback. It stays at the
  bottom of the screen on short pages.

## Assistant

- **Ask the AI assistant about your money on the web.** Click ✨ **Assistant** in the header, or press **/** or
  **Ctrl+K** (**⌘K** on a Mac). It answers with your real numbers, draws charts and shows cards.
  [Learn more](/docs/web/assistant/)
- **Talk to the bot in plain words.** In Telegram, write or say anything that isn't a quick add (“how much did I
  spend on food this month?”), and the bot answers. If something is unclear, it asks.
  [Learn more](/docs/telegram/ai-assistant/)
- **Nothing changes without your OK.** When the assistant wants to add, edit or delete something, you see a
  **Confirm** card first. Tapping an old button twice can't apply a change twice.
- **Start on your phone, finish on your laptop.** The web chat and your private Telegram chat share one
  conversation. **New chat** on the web or `/reset` in Telegram starts over.
- **It can do more:** set up and check budgets, manage recurring payments, compare periods (“this month vs last
  month”), make PDF reports, and answer questions about the tab you have open.
- **Handy chat tools on the web:** copy an answer, edit your last message, or ask again. The page refreshes after
  you confirm a change.
- **A smoother bot:** you see when it's typing, answers appear as they're written, and long answers are split into
  several messages. Reply to a bot message to ask about it.
- **A daily AI limit**, shared by all AI features. The assistant shows how many requests are left and when they
  reset; you can also see it in **Settings → Accounts**.
- **Better suggestions:** the example questions in the assistant fit your data, like budget questions once you
  have budgets.

## Imports

- **Bring in transactions from files.** Send a bank statement or a list to the assistant on the web or in
  Telegram: PDF (even scanned), Word, CSV, Excel, OpenDocument, OFX/QFX, QIF, a FundsFlow export, a saved bank web
  page, or screenshots of your bank app.
- **Up to 5 files at once**, checked together on one Confirm card. A transaction that shows up in two files or on two
  overlapping screenshots is added only once.
- **Say what you want** in the same message: *only expenses*, *skip transfers*, *tag everything Travel*, and so
  on. The card shows what was applied.
- **New tags?** If the file mentions tags you don't have, the assistant asks whether to create them, use your own
  tags, or skip them. [Learn more](/docs/web/import/)

## Telegram

- **Snap a receipt.** Send a photo without an amount, and the bot reads the total, date, note and tags into a
  draft for you to confirm. Send an album to save it as one transaction or one per photo. The web assistant reads
  receipts too. [Learn more](/docs/telegram/receipts/)
- **Send a voice message** instead of typing: add a transaction, ask a question or make a change.
  [Learn more](/docs/telegram/voice/)
- **Charts in the chat.** Ask for spending by tag, income vs expenses, or your balance over time, and the bot sends
  a picture, optionally next to the previous period.
- **Manage tags in words:** “rename tag Cafe to Coffee”, “create tags Gym and Pool”, each with a preview first.
- **Mini App:** the back button closes the open form, the main button saves it, the amount field understands
  `1 500,50` and `120+35`, and Today / Yesterday buttons pick the date. [Learn more](/docs/mini-app/)
- **Clearer budgets in the bot:** `/budgets` shows each limit's dates, what's left or over and days left, and how
  each savings goal is going. Budget alerts come once per period, even if you edit the limit.
  [Learn more](/docs/telegram/commands/)
- **The weekly digest** now ends with your limits and savings goals. [Learn more](/docs/telegram/notifications/)

## Reports & analytics

- **Good-looking PDF reports** in your app theme with the same charts as the tabs. Download them, send them to
  Telegram, or ask the assistant for one. [Learn more](/docs/web/reports/)
- **A richer Analytics tab:** income, expenses, net, savings rate, number of transactions and average daily
  spend, each compared with the previous period; a forecast for the end of the period; tips like your priciest
  weekday and no-spend days; your top tags and largest expenses. [Learn more](/docs/web/tabs/#dashboard)
- **Tag details:** click a tag to see its total, transactions, the last 12 months, subtags and the biggest
  expenses. [Learn more](/docs/web/tabs/#breakdown)
- **Flow:** totals and averages per day, week or month; click a bar to open those transactions in the List.
  [Learn more](/docs/web/tabs/#flow)
- **Trend:** your net change, average daily change, lowest and highest points, and a forecast.
- **Calendar:** totals compared with the previous period and a forecast that includes upcoming recurring payments.
  Click a month in the year view to open it.

## Web app

- **Savings goals** on the **Budgets** tab: set a target, the tags you save with, an optional deadline and how
  much you already have. See how much you need per month and when you'll get there.
  [Learn more](/docs/web/budgets/)
- **Clearer spending limits:** On track / Near limit / Over, what's left, how much you can spend per day, and
  where you'll end up at your current pace.
- **Start a limit on any day:** a monthly limit from the 15th runs from the 15th to the 14th.
- **Editing a limit keeps the period:** a new amount counts everything you've spent since the period started.
- **Limit history:** one row per period, so you can see how each month went.
- **Easier tag picking:** subtags fold under their parent, and you can search when you have many tags.
- **Forms that look alike:** transactions, tags and recurring payments share one layout, and signing in shows clear
  Google, GitHub and Telegram buttons.
- **Help pages** at [fundsflow.fun/docs](/docs/) (you're here) and a new
  [landing page](https://fundsflow.fun/landing/).
- **Faster:** tabs load when you open them, and pages are smaller.
- **Fixes:** budget alerts, the bot, the assistant and reports now count everything you log today; recurring
  payments on the 31st no longer move to the 28th; editing records with deleted tags works again. Plus security
  fixes.
