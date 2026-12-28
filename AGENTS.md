# FundsFlow Agent & Contributor Guidelines

## Stack & Language
- **Frontend:** Vue 3 (`<script setup>`), Tailwind CSS v4, DaisyUI 5, Biome.
- **Language:** All UI copy, code comments, commit messages, and documentation must be in **English**.

## Frontend UI Conventions

### Tooltips
- Always use DaisyUI `tooltip` + `data-tip` (never the native HTML `title` attribute, except on `<iframe>` or component props like `<EmptyState title="...">`).
- Never place `tooltip` on the same element as `overflow-hidden` or `truncate`: put `tooltip` + `data-tip` on a non-clipping wrapper and `truncate` on the inner element, or use `Teleport` when inside a clipping container.
- For multi-word tips, cap width with `before:max-w-52` or `before:max-w-56` and `before:text-left`.

### Buttons & Loading States
- Icon-only buttons: `btn-square`, explicit `aria-label`, and `type="button"` (unless submitting a form or inside `<form method="dialog">`).
- Modal / drawer close buttons: `btn btn-ghost btn-sm btn-square` with `<X :size="18" />`.
- Deletions: always use `askConfirm` (`danger: true`) — or `DeleteHold` in the desktop transactions table. Never use native `alert()`, `confirm()`, or `prompt()`.
- Spinners: always pair `loading loading-spinner` with an explicit size (`loading-xs` or `loading-sm`, `loading-md` for full-panel loaders).

### Forms & Validation
- Use DaisyUI 5 `input`, `select`, and `textarea` classes without legacy v4 `*-bordered` modifiers.
- Keep field label styling consistent within each form family (`fieldset` + `fieldset-legend pb-1` for transaction/recurring drawers; `mb-1.5 block text-xs font-semibold` for budget/tag/tracker forms).
- Money inputs: always use `AmountField` or `MoneyInput` (with `allow-negative` when negative values such as initial balances are valid), never raw `<input type="number">`. Display validation errors visibly below the field (`text-error`), not only in a tooltip.
- Status alerts: use `alert alert-soft` (`alert-error`, `alert-success`, `alert-warning`).

### Numbers, Money, Percentages & Dates
- Format money with `formatMoney`, decimals with `formatDecimal`, and percentages with `formatPercentage` from `src/services/formatters.js`. Never hardcode `.` or `,` as decimal separators.
- Use typographic minus `−` (U+2212), not ASCII hyphen `-`, when prefixing negative amounts.
- Apply `tabular-nums` to all numeric amounts, totals, badges, and aligned figures.
- Format dates with `formatDate` / `formatDateTime` / `formatMonthYear` so user date format preferences (`settings.dateFormat`) are always respected. Never hardcode `DD.MM.YYYY`.

### Badges, Tags & Account Chips
- Account mini-cards: use the shared `.account-chip` class (defined in `src/assets/css/main.css`, with `.account-chip--selected` and `.account-chip--muted` variants).
- Category pills: `badge badge-soft badge-info`.
- Status badges: `badge-soft` with semantic color (`badge-success`, `badge-warning`, `badge-error`, `badge-primary`, `badge-info`, or `badge-ghost`) and `badge-sm`.

### Modals, Drawers & Empty States
- Use `ModalHeader` for centered modals and `DrawerBox` for right-hand drawers (`modal modal-end`).
- Form drawers must guard against losing unsaved edits on close (Esc, backdrop click, `X`, and Cancel) via `askConfirm({ title: 'Discard changes?', ... })`.
- Page-level empty states: use `EmptyState`. In-card empty-state copy: `text-sm text-base-content/60`.

### Themes & Styling
- Use DaisyUI semantic color tokens (`base-*`, `primary`, `success`, `error`, `warning`, `info`, and `var(--color-*)`) for UI elements so all 18 themes work cleanly. Avoid hardcoded hex colors for semantic UI states (chart series palettes and user-selected type colors are data, not theme tokens).
- Prefer Tailwind's typography scale (`text-xs`, `text-sm`, etc.) over arbitrary `text-[Npx]` sizes unless constrained by a micro grid cell.

## Verification
Before committing or opening a PR for frontend changes, run from `frontend/`:

```bash
npx biome ci .
npm run prod
```
