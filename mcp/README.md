# FundsFlow MCP

Streamable HTTP MCP for AI clients (Claude, Cursor, Grok, etc.).

**Production:** `https://mcp.fundsflow.fun/mcp`

Server advertises `title`, `websiteUrl`, and bee brand `icons` (PNG from fundsflow.fun) in MCP `initialize` / discovery JSON. Clients may or may not render them.

## Connect with a token (recommended)

Settings → Connections → MCP → Generate token.

- Clients with header support: `Authorization: Bearer YOUR_TOKEN`
- Tip for Grok.com (no header field): use the connection URL with `?token=…` as the only MCP URL (skip OAuth)

```bash
# Example: any MCP CLI that supports HTTP + headers
# (Grok CLI example)
grok mcp add --transport http fundsflow https://mcp.fundsflow.fun/mcp \
  --header "Authorization: Bearer YOUR_TOKEN"
```

## OAuth (optional)

Some clients can use OAuth instead of a personal token:

| Field | Value |
|-------|--------|
| MCP / Server URL | `https://mcp.fundsflow.fun/mcp` |
| Client ID | `fundsflow` |
| Client Secret | _(leave empty)_ |
| Authorization Endpoint | `https://mcp.fundsflow.fun/oauth/authorize` |
| Token Endpoint | `https://mcp.fundsflow.fun/oauth/token` |
| Scopes | `mcp` |
| Token Auth Method | `none` |

PKCE with `S256` is required. `redirect_uri` must be on the allowlist (exact match), otherwise `/oauth/authorize` answers 400 before the sign-in form.

### OAuth redirect URIs

| Redirect URI | Client | Source |
| --- | --- | --- |
| `http://127.0.0.1:<any port>/…`, `http://localhost:<any port>/…`, `http://[::1]:<any port>/…` | Claude Code, Cursor desktop (`:8787/callback`), VS Code / Copilot (`:33418/` or ephemeral), MCP Inspector, Windsurf and other native clients | RFC 8252 §7.3; https://claude.com/docs/connectors/building/authentication; https://cursor.com/docs/mcp; https://code.visualstudio.com/api/extension-guides/ai/mcp |
| `https://claude.ai/api/mcp/auth_callback` | Claude web / desktop / mobile | https://claude.com/docs/connectors/building/authentication |
| `https://claude.com/api/mcp/auth_callback` | Claude (claude.com domain) | Anthropic docs list claude.ai only; required per Microsoft Learn (Databricks MCP) and vendor guides |
| `https://chatgpt.com/connector_platform_oauth_redirect` | ChatGPT / Codex (stable) | https://developers.openai.com/apps-sdk/build/auth |
| `https://chatgpt.com/connector/oauth/<callback_id>` (one `[A-Za-z0-9_-]` segment, no query) | ChatGPT when the server does not return `iss` (our case) | https://developers.openai.com/apps-sdk/build/auth |
| `https://www.cursor.com/agents/mcp/oauth/callback` | Cursor web / Cursor Agents | https://cursor.com/docs/mcp |
| `cursor://anysphere.cursor-mcp/oauth/callback` | Cursor desktop, legacy custom scheme | still sent by some builds (forum.cursor.com) |
| `https://vscode.dev/redirect`, `https://insiders.vscode.dev/redirect` | VS Code / Copilot | https://code.visualstudio.com/api/extension-guides/ai/mcp; VS Code DCR metadata |
| `https://grok.com/connectors-oauth-exchange-code/` (and without trailing slash) | Grok custom connectors | https://docs.x.com/x-ads-api/mcp ("Grok (web)") |

To add another client set `OAUTH_REDIRECT_ALLOWLIST` (comma-separated full URIs, exact match including path and trailing slash) and restart. If a client fails with "redirect_uri is not allowed", the server log line `oauth authorize GET` shows the URI it sent. Built-in entries live in `DEFAULT_REDIRECT_ALLOWLIST` in `oauth.ts`.

## Tools

53 tools (MCP 2.0.0): account, tags (categories and accounts, default transaction type), transactions (incl. bulk create + file attachments via base64 or `source_url`, category splits, transfers with fee / fee category / received amount, location, metric readings), transaction types, budgets and goals (savings, runway, streak, debt, savings_rate; incl. pause/resume), metric trackers and readings, recurring, Analytics cards, preferences, export, wallet webhook status.

The server also sends MCP `instructions` on `initialize` (date and amount conventions, partial updates, tag semantics, which tools to prefer for totals).

`get_me` returns a slim profile: id, name, email, `today` in the user's timezone, preferences (`moneyFormat`, `dateFormat`, `decimals`, `timezone`) and the linked sign-in provider names.

`list_transactions` can filter by `period` or `from`/`to`, `type`, `tag_ids`, `kind`, `q` (note or tag title), `source`, `has_attachments`, `has_location` and `has_splits`, and pages with `limit` (default 50, max 500) and `offset`; it returns `{total, returned, offset, transactions}`. `get_transaction` reads one row by id. Transaction responses are compact: slim tag refs `{id, title, role, link_role?, link_amount?}` instead of full nested tags, `splits`, transfer sides / fee / received amount, `field_values` for type fields, `location`, and an attachments summary.

**Splits and transfers.** `splits: [{tag_id, amount}]` on the transaction tools gives each category tag its part (positive; at least two; together at most |amount|); on update omit it to keep the current split, `null`/`[]` clears it. Transfers (`kind: "transfer"`, `from_tag_id`, `to_tag_id`) also take `fee`, `fee_tag_id` and `received_amount` (currency exchange). MCP checks obvious mistakes early; the backend validates everything again.

**Metric readings with a transaction.** `create_transaction` / `update_transaction` accept `metric_readings: [{tracker_id, value, note?}]`, logged on the trackers with the transaction date after the save (identical readings on that day are skipped); the result is `{transaction, metric_readings: {logged, skipped, failed?}}`. Transactions created via MCP are stored with `source=mcp` (only transactions have a `source` field; tags, budgets and recurring rules are not marked). Bulk (up to 50, all-or-nothing): `create_transactions`, `update_transactions`, `delete_transactions`. Transaction types with custom fields (e.g. Fuel: liters, price per liter, a computed total that fills the amount): `list_transaction_types`, `analyze_transaction_type` (totals and field stats, with filters, a period, and optional grouping), `create_transaction_type`, `update_transaction_type`, `delete_transaction_type` (archives), `restore_transaction_type`; `create_transaction` / `update_transaction` take `transaction_type_id`, `data` (values by field key) and `add_options`, and `amount` may be left out when the type fills it; the bulk `create_transactions` / `update_transactions` take the same fields per item. Analytics: `get_tag_balances` (Balances Per Tag for account tags: income, expense, transfers in/out incl. fees and exchange amounts, net, count; default all time), `get_period_summary` (period totals, optional vs previous; categorised transfer fees count as expenses), `get_tag_breakdown` (spending/income per category, split parts and fee categories respected), and **My cards**: `list_dashboard_cards` (custom cards, built-in widgets, metric tracker cards), `add_dashboard_card`, `update_dashboard_card`, `reorder_dashboard_cards`, `preview_dashboard_card`, `remove_dashboard_card` (id or built-in kind). Metric trackers: `list_metric_trackers`, `create_metric_tracker`, `update_metric_tracker`, `delete_metric_tracker`, `add_metric_reading`, `delete_metric_reading`. `get_wallet_webhook_status` is read-only and never exposes the token. Attachment tools: `attach_transaction_file`, `list_transaction_attachments`, `get_transaction_attachment`, `delete_transaction_attachment` (JPEG/PNG/WebP/PDF, max 8 MB, 5 per transaction).

`attach_transaction_file` accepts **exactly one** of:
- `content_base64` — raw base64 (no `data:` prefix); `name` + `mime` required
- `source_url` — public `https` URL; MCP downloads (max 8 MB, blocks private/localhost hosts), sniffs type, then uploads via the existing base64 API. `name` / `mime` optional.

Optional fields like `note` (and recurring `ends_at`) are omitted from the API body when not provided — MCP does not send `null`, except where `null` means "clear" (`splits`, `location`, `fee_tag_id`, `received_amount`, `default_transaction_type_id`, `tag_id`, …).

**Updates are partial.** `update_transaction(s)`, `update_tag`, `update_recurring`, `update_budget`, `update_transaction_type` and `update_preferences` change only the fields you pass (an update with no fields is refused). `tags` on transactions and recurring rules (and `tag_ids` on budgets): omit to keep the current ones, `[]` to clear them. `update_preferences` accepts only the app's own `dateFormat` keys and `moneyFormat` locales (`de-DE`, `uk-UA`, `en-US`, `de-CH`, `en-IN`); the backend validates the same lists.

**Rate limit.** `POST /mcp` allows 120 requests per minute per token (per client IP when there is none); `MCP_RATE_LIMIT_PER_MIN` changes it. Over the limit the server answers HTTP 429 with a `Retry-After` header and a JSON-RPC error (`code -32029`, `data.retry_after_seconds`).

## Tests and checks

```bash
bun test              # analytics + payload/validation unit tests
bunx tsc --noEmit -p . # typecheck (also run in CI)
```
