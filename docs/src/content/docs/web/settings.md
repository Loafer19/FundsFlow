---
title: Settings
description: Appearance, account, connections (Telegram, MCP, monobank), data import and export, reports, and support requests in FundsFlow.
---

Open **Settings** at the bottom of the sidebar (on a phone, **More → Settings**). It opens as a side panel with five sections.

## Appearance

- **Date** format. Each choice shows today's date in that format (`05.12.2026`, `12/05/2026`, `2026/12/05`, `05 Dec 2026`, …);
  the default is `DD.MM.YYYY`.
- **Money** format: `1.234,56`, `1 234,56`, `1,234.56`, `1'234.56`, or `12,34,567.89`, and **Show decimals**.
- **Timezone** — starts as your browser's timezone; used for “today”, dates of transactions you log in Telegram, and the daily AI limit reset.
- **Theme** — pick one of the built-in color themes (the default is *Bumblebee*). Star themes to keep them in
  **Favorites** at the top.

Changes apply right away and sync to your account a moment after you stop clicking (you'll see **Settings saved!**).

## Account

- **Name** — how the account is named. Save it with its own button.
- **Login credentials** — set an email and password, so you can log in without Telegram, Google, or GitHub. This is also
  what MCP OAuth sign-in uses.
- **Google**, **GitHub** — linked status, **Link** and **Unlink**. Unlinking is only possible while another way to sign in
  remains: a password you set here or by the reset link, or another linked login (Google, GitHub, Telegram).
- **Danger zone → Delete account** — permanently deletes the account and all its data: transactions and attachments,
  tags, budgets, recurring rules, types, linked logins, tokens and the Monobank connection. You confirm by typing your
  email. Download a [backup](#data--reports) first if you may need your data. Admin accounts cannot be deleted here.

## Connections

- **Telegram** — linked status. **Open Bot** links your chat
  ([details](/docs/telegram/overview/#link-telegram-to-an-existing-account)); **Unlink** disconnects it (same rule as
  Google and GitHub: another way to sign in must remain).
- **MCP** — generate a personal token for AI clients. The date it was created is shown next to it. See [MCP](/docs/ai/connect-clients/#personal-token).
- **Wallet webhook** — a personal URL for logging Apple Pay (iOS **Shortcuts**) and Google Wallet (**MacroDroid** or
  **Tasker** on Android) payments automatically, from any bank. Pick a default account, optionally
  **Auto-match category from past merchants**, and use **Send test transaction** to check the setup; **Rotate
  token** replaces the URL. Step-by-step instructions are on the same screen.
- **AI assists today** — used / limit and the reset time for the [daily AI limit](/docs/telegram/ai-assistant/#daily-ai-limit), shared
  by the Telegram bot and the web [AI assistant](/docs/web/assistant/).
- **Monobank** — connect a personal token so new transactions are imported automatically. Only UAH cards
  are synced; transfers between your own cards and jars are not counted; pending purchases appear right
  away and update when they settle; jars can be tracked as savings goals. See
  [Monobank sync](/docs/help/monobank/).

## Data & reports

- **Tags & Accounts** and **Types** (pages in the sidebar) — open the [tags and accounts](/docs/web/tags/) and [transaction types](/docs/web/types/)
  editors.
- **Import statement** — opens the [import page](/docs/web/import/) to check a bank file before anything is saved.
- **Report** — pick the sections and **Download PDF** or **Send to Telegram**. See [Reports](/docs/web/reports/).
- **Backup** — **Download JSON** exports all your data in one file: account, tags, transactions (with attachment
  metadata), budgets, recurring rules, and transaction types. Not available inside the Telegram Mini App.

## Support

Your requests to the FundsFlow team and our replies. Click a request to read the conversation and answer; answering
a closed request opens it again. **New request** opens the same form as **Feedback** at the bottom of the page.
Replies also come to Telegram when it's linked. See the [FAQ](/docs/help/faq/#how-do-i-report-a-problem-or-send-feedback).
