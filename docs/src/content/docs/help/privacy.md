---
title: Privacy Policy
description: What FundsFlow stores, what is sent to AI providers, and how to export your data.
---

This page describes how FundsFlow handles your data, based on how the product works today.

## What FundsFlow stores

- **Account** — name, email, and a hashed password if you set one; linked Google, GitHub, and Telegram identities;
  preferences like timezone and formats. The account also stores a few first-time timestamps (how you signed up,
  when Telegram was linked, when you added a first transaction) and a short product-event log for the operator's
  activation view. These are not used for advertising and are removed if the account is deleted.
- **Your finance data** — transactions (including a type and its fields, and a place if you pin one), tags,
  budgets and goals, recurring rules, Analytics cards you add, and the files you attach (receipts and PDFs).
- **Web login** — a login token in your browser's local storage (not a cookie). Signing out removes it.
- **Monobank** — if you connect it, an encrypted copy of your personal API token, the list of cards you
  chose to sync, and merchant-to-tag rules learned from your corrections. The token is never shown again,
  included in a data export, or sent to an AI provider. Disconnecting deletes the token.
- **Telegram** — your chat id, to message you, and short-lived conversation state (pending drafts, kept for minutes).
- **Support requests** — what you write to us and our replies, with the app version and your browser (web) so we
  can reproduce a problem.
- **MCP access tokens** — if you create a token in **Settings → Connections → MCP**, a hashed copy is stored so
  your AI client can connect. The token is shown only once when you create it; you can revoke it there at any time.
- **AI assistant conversation** — the recent messages shared by the web panel and your private Telegram chat, kept in
  the server cache for about an hour after your last message (by default) and cleared by **New chat** or `/reset`.

FundsFlow never asks for your monobank password. Connecting monobank uses a personal token that you copy
from [api.monobank.ua](https://api.monobank.ua/). See [Monobank sync](/docs/help/monobank/).

## AI processing (xAI)

FundsFlow's AI features are powered by **xAI's Grok API**. When — and only when — you use one of them, on the web or
in Telegram, the content needed for that request is sent to xAI for processing:

| Feature | What is sent to xAI |
| --- | --- |
| AI assistant (web panel and Telegram) | Your message text, recent conversation context, and the account data its tools look up to answer you (transactions, tags, budgets, recurring payments) |
| Receipt reading | The receipt photo |
| Voice messages | The audio recording, to turn it into text |
| Document import | PDF, Word, and HTML text (HTML only when the page has no readable table); scanned PDFs and screenshots as images; for a spreadsheet with columns FundsFlow doesn't recognise, the header and a few sample rows; for an instruction that isn't a common phrase, your message plus a short summary of the import (file names, a sample of notes and dates, tag names) |

Some things never go to an AI provider:

- The ➕ Add keypad, commands, menu buttons and widgets, and the web app's tabs and forms.
- OFX / QFX, QIF, and FundsFlow JSON files, and CSV, Excel (`.xlsx`), OpenDocument (`.ods`), and HTML tables whose
  columns are recognised — these are read on the FundsFlow server. Common import instructions (*only expenses*,
  *tag everything Travel*) are also applied without AI.

xAI processes this data under its own terms; see the
[xAI privacy policy](https://x.ai/legal/privacy-policy). Each AI request counts toward your
[daily AI limit](/docs/telegram/ai-assistant/#daily-ai-limit). If you don't want anything sent to xAI, don't use the AI
features: everything else in FundsFlow works without them.

The server administrator can turn all AI features off, or set your daily AI limit to zero, in the admin panel. When AI
is off, AI requests are refused and nothing is sent to xAI; manual entry, the ➕ Add keypad, and the menus keep working.

When **you** connect an AI client over [MCP](/docs/ai/mcp/), that client (Claude, ChatGPT, Cursor, etc.) receives the
data its tools request, under that provider's own terms.

## Sign-in providers

If you sign in with Google, GitHub, or Telegram, FundsFlow receives basic profile information from that provider to
create or link your account.

## Your control

- **Export**: **Settings → Data & reports → Download JSON** (or `export_account` over MCP).
- **Delete data**: delete transactions, tags, budgets, recurring rules, and attachments at any time.
- **Telegram**: `/mute` stops proactive messages; `/unlink` disconnects the chat.
- **MCP**: revoke your personal token in **Settings → Connections → MCP**.
- **Account deletion**: **Settings → Account → Danger zone → Delete account** permanently removes your account and all its data. See [How do I delete my account?](/docs/help/faq/#how-do-i-delete-my-account)

## Public pages

Anonymous visit stats for the public landing and documentation pages come from our own self-hosted Umami:
cookieless, no IP addresses stored, and Do Not Track respected. This does not run inside the signed-in app.

When you open the landing from a link with campaign tags (`utm_*`), the page tells our own server which campaign it was,
the site you came from, and a random id kept in your browser. The IP address isn't stored. If you then create an account
(Telegram bot, email, Google or GitHub), the new account remembers that campaign, so we can see which links bring people
in. Nothing is sent if your browser has Do Not Track or Global Privacy Control on. Visits are deleted after 180 days.
