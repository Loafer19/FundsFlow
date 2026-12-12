# FundsFlow landing

Astro site (static, zero client JS) for the marketing page at `https://fundsflow.fun/landing/`.
Routing on fundsflow.fun: Vue app at `/`, Starlight docs at `/docs/`, landing at `/landing/`.
The frontend image builds it like the docs (`landing` stage in `docker/frontend`) and Caddy serves it from
`/srv/landing` (`docker/Caddyfile.frontend`), so a Dokploy deploy needs no extra setup.

```bash
bun install
bun run dev      # http://localhost:4321/landing/
bun run build    # -> dist/ (static HTML + one CSS file + optimized logo webp)
bun run preview
```

## Config (`src/config.ts`, overridable with `PUBLIC_*` env at build time)

| Constant | Default | Notes |
| --- | --- | --- |
| Astro `site` / `base` (`LANDING_SITE`, `LANDING_BASE`, in `astro.config.mjs`) | `https://fundsflow.fun`, `/landing` | Canonical, `og:url`, `og:image`, sitemap and asset paths follow them. A different base also needs the `/landing` routes in `docker/Caddyfile.frontend` changed. |
| `APP_URL` (`PUBLIC_APP_URL`) | `/` | "Open app" CTAs. On a separate domain use the full URL, e.g. `https://fundsflow.fun/`. |
| `DOCS_URL` (`PUBLIC_DOCS_URL`) | `/docs/` | Same: full URL on a separate domain. |
| `TELEGRAM_BOT_USERNAME` (`PUBLIC_TELEGRAM_BOT_USERNAME`) | `funds_flow_bot` | The Docker build passes the app's `VITE_TELEGRAM_BOT_USERNAME`. |
| `REDIRECT_LOGGED_IN` (`PUBLIC_REDIRECT_LOGGED_IN=true`) | off | Renders an inline script: if `localStorage.token` exists → `location.replace(APP_URL)`. The Docker build adds its hash to the CSP (`LANDING_SCRIPT_HASHES`). |
| `VERSION` (`PUBLIC_VERSION`) | `version` in `frontend/package.json` | Footer and hero badge. The Docker build passes it from `frontend/package.json`; a local build reads that file; if neither exists the version is left out. |

## Notes

- Theme: DaisyUI 5 `bumblebee` (same overrides as `frontend/src/assets/css/main.css`) + a custom `fundsflow-dark`
  theme applied via `prefers-color-scheme: dark`.
- CSS is emitted as an external file (`inlineStylesheets: 'never'`) and there are no `style=""` attributes, so a strict
  CSP needs no `unsafe-inline`. `application/ld+json` is a data block, not executed. The mobile menu's tiny script is inlined
  by Astro; the Docker build hashes it into the CSP together with the others (`LANDING_SCRIPT_HASHES`).
- Product visuals: the Hero (the 3.0 Dashboard with the sidebar), the New in 3.0 section (phone quick add), the Features gallery (Goals & Limits, Transactions, Calendar, My cards) and the Assistant section use real web app screenshots with demo data (`src/assets/app-*-{light,dark}.webp`; desktop shots at 2x, side shots are the 1024×686 main column), rendered by `ThemedShot.astro`, which picks the variant by `prefers-color-scheme`. The Hero Telegram chat is an HTML/CSS replica of the bot's `/month` rich card (`RichCards::monthSummary`) with demo numbers.
- FAQ copy is condensed from `docs/src/content/docs/help/faq.md`; keep in sync.
- `public/og-3.0.png` (1200×630, also in `frontend/public`; rename it when the banner changes so link previews refresh), `favicon-32.png`, `apple-touch-icon.png` and `src/assets/logo.png` are copies from `frontend/public`.
- No `robots.txt` here: robots is per host, so the app's `frontend/public/robots.txt` lists the landing sitemap
  (`/landing/sitemap-index.xml`). Add one if the landing gets its own domain.
