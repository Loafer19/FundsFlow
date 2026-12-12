---
title: Transactions
description: Add, edit, attach files to, and delete transactions in the FundsFlow web app.
---

## Add a transaction

Click **Add Transaction** at the top of the sidebar (on a phone, **Add** in the bottom dock):

- **Date** — **Today**, **Yesterday**, or **Other date** (opens a date picker).
- **Expense / Income / Transfer** and **amount**. The amount field understands how people type numbers:
  `1 500,50`, `1,500.50`, `12.5`, and simple arithmetic like `120+35-5` (the result is previewed below the field).
  A leading `+` or `-` switches between income and expense.
- **Type** — optional. A [type](/docs/web/types/) adds its own fields (liters, price, station…) and can fill the
  amount from a computed total. Its default tags are selected for you.
- **Tags** — pick any number of tags.
- **Split amount** — optional. Spread the amount across several of the picked categories (for example, a receipt
  that is part groceries, part home); each category gets its own share in totals, Breakdown, limits, and goals.
- **Note** — optional, up to 255 characters.
- **Attachments** — optional images (JPEG, PNG, WebP, HEIC) or PDFs, up to **5 files** of up to **8 MB** each. HEIC (iPhone)
  photos are saved as JPEG.

On a phone the form opens in express mode: the amount is focused, your six most-used categories are one tap away,
the account is prefilled from your last transaction, and **More details** (note, split, type, files) opens on
demand.

## Transfers

Pick **Transfer** to move money between two [accounts](/docs/web/tags/#accounts), for example from a card to cash.
A transfer is neither income nor an expense. Optionally add a **fee** (with a category such as Bank fees) or a
different **Received amount** when the money changes currency. [Recurring rules](/docs/web/recurring/) can be
transfers too.

## Edit a transaction

Click the edit button on a transaction in [Transactions](/docs/web/tabs/#transactions) or a calendar day. You can change all
fields, add or remove attachments, or delete the transaction.

A transaction with a place pinned from Telegram (see [Pin a place](/docs/telegram/quick-add/#pin-a-place)) shows
it under **Place**: the name and address, a button to open it in Google Maps, and **✕** to remove it.

## Attachments

Click an attachment to preview it. From the preview you can **Download** it or **Send to Telegram** (to your linked
chat).

## Delete

Delete buttons in FundsFlow are **hold-to-delete**: press and hold the 🗑 button until the progress bar fills. A
simple click does nothing, which prevents accidental deletions.

## Where transactions come from

Each transaction has a source, shown as an icon in Transactions: **web**, **Telegram**, **recurring** (created by a
[recurring rule](/docs/web/recurring/)), or **MCP** (created by an [AI assistant](/docs/ai/mcp/)).
