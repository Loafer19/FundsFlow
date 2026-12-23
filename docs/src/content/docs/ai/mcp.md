---
title: MCP server
description: Connect AI assistants to your FundsFlow data with the Model Context Protocol.
---

FundsFlow has a remote [MCP](https://modelcontextprotocol.io/) server. Connect it to an AI assistant — Claude, ChatGPT,
Cursor, VS Code, Grok, and others — and the assistant can read and manage your FundsFlow data: “how much did I spend on
A-95 this year?”, “add yesterday's receipts”, “create a monthly budget of 300 for coffee”.

| | |
| --- | --- |
| **Endpoint** | `https://mcp.fundsflow.fun/mcp` |
| **Transport** | Streamable HTTP |
| **Auth** | OAuth 2.1 with PKCE, or a personal bearer token |

## Two ways to authenticate

- **OAuth** (recommended where the client supports it) — the client opens a FundsFlow sign-in page, you log in with your
  FundsFlow **email and password**, and the client gets an access token valid for 30 days.
- **Personal token** — generate one in **Settings → Connections → MCP** and paste it into the client.

See [Connect AI clients](/docs/ai/connect-clients/) for step-by-step setup.

:::tip[No setup needed?]
FundsFlow also has a built-in assistant — the ✨ **Assistant** panel in the [web app](/docs/web/assistant/) and the
[Telegram bot](/docs/telegram/ai-assistant/). It uses your daily AI assists instead of your own AI client. Use MCP
when you want to work with FundsFlow from Claude, ChatGPT, Cursor, or another assistant you already use.
:::

:::note[Signed up with Telegram, Google, or GitHub?]
OAuth sign-in uses email and password. Set them first in **Settings → Account → Login credentials**, or use a
personal token instead.
:::

## What the assistant can do

The server exposes 53 tools: tags (categories and accounts), transaction types (including type analytics), transactions (including bulk operations of up to 50, category splits, transfers with fees and exchange amounts, locations and metric readings), attachments, budgets and goals (savings, runway, streak, debt payoff, savings rate),
recurring rules, period totals, category breakdowns, balances per tag, Analytics cards, metric trackers, preferences, and a full JSON export. See the [tool reference](/docs/ai/tools/).

- Transactions created through MCP are marked with the **MCP** source in the web app.
- Bulk operations are all-or-nothing: if one item fails, none are saved.
- Updates are partial: only the fields the assistant passes change. For tags, leaving `tags` out keeps the current ones
  and an empty list clears them.
- The server allows 120 requests per minute per token; past that it answers with a "retry in N seconds" error.
- The assistant acts as you, with the same access as your account. Most clients ask for your approval before each tool
  call — keep that on for write tools.
