// @ts-check
import starlight from '@astrojs/starlight'
import { defineConfig } from 'astro/config'

// Served by the frontend Caddy container at https://fundsflow.fun/docs/
// (see docker/frontend and docker/Caddyfile.frontend).
export default defineConfig({
    site: 'https://fundsflow.fun',
    base: '/docs',
    trailingSlash: 'ignore',
    // Responsive srcset for <Image> (the splash hero is 400px wide, so 2x screens get the 800px variant).
    image: { layout: 'constrained' },
    integrations: [
        starlight({
            title: 'FundsFlow Docs',
            description:
                'How to use FundsFlow: the web app, Telegram bot, Mini App, and MCP server for AI assistants.',
            logo: { src: './src/assets/logo-header.webp', alt: 'FundsFlow' },
            favicon: '/favicon-32.png',
            head: [
                // Sharper tab/bookmark icon on high-DPI screens (generated from the original 1024px logo, see git history).
                { tag: 'link', attrs: { rel: 'icon', type: 'image/png', sizes: '96x96', href: '/docs/favicon-96.png' } },
                { tag: 'link', attrs: { rel: 'apple-touch-icon', href: '/docs/apple-touch-icon.png', sizes: '180x180' } },
                // Shared with the landing (served at /landing/ by the same container).
                { tag: 'meta', attrs: { property: 'og:image', content: 'https://fundsflow.fun/landing/og-share.png' } },
                { tag: 'meta', attrs: { property: 'og:image:width', content: '1200' } },
                { tag: 'meta', attrs: { property: 'og:image:height', content: '630' } },
                { tag: 'meta', attrs: { name: 'twitter:card', content: 'summary_large_image' } },
                { tag: 'meta', attrs: { name: 'twitter:image', content: 'https://fundsflow.fun/landing/og-share.png' } },
                // Public-page visit stats only (not used in the signed-in app). Cookieless, DNT respected.
                {
                    tag: 'script',
                    attrs: {
                        defer: true,
                        src: 'https://stats.talelog.fun/script.js',
                        'data-website-id': '6409772f-f65e-489f-9b31-536b5cfc32d6',
                        'data-do-not-track': 'true',
                    },
                },
                // Adds the landing's campaign token to bot/app links (localStorage only, no network calls).
                { tag: 'script', attrs: { src: '/docs/campaign-links.js', defer: true } },
            ],
            customCss: ['./src/styles/brand.css'],
            sidebar: [
                { label: "What's new", slug: 'whats-new', badge: { text: 'New', variant: 'tip' } },
                {
                    label: 'Getting started',
                    items: [
                        { slug: 'getting-started/introduction' },
                        { slug: 'getting-started/sign-in' },
                        { slug: 'getting-started/first-steps' },
                    ],
                },
                {
                    label: 'Telegram bot',
                    items: [
                        { slug: 'telegram/overview' },
                        { slug: 'telegram/quick-add' },
                        { slug: 'telegram/receipts' },
                        { slug: 'telegram/voice' },
                        { slug: 'telegram/ai-assistant' },
                        { slug: 'telegram/commands' },
                        { slug: 'telegram/notifications' },
                    ],
                },
                { label: 'Mini App', items: [{ slug: 'mini-app' }] },
                {
                    label: 'Web app',
                    items: [
                        { slug: 'web/overview' },
                        { slug: 'web/assistant' },
                        { slug: 'web/import' },
                        { slug: 'web/transactions' },
                        { slug: 'web/tabs' },
                        { slug: 'web/tags' },
                        { slug: 'web/types' },
                        { slug: 'web/budgets' },
                        { slug: 'web/recurring' },
                        { slug: 'web/settings' },
                        { slug: 'web/reports' },
                    ],
                },
                {
                    label: 'AI & MCP',
                    items: [{ slug: 'ai/mcp' }, { slug: 'ai/connect-clients' }, { slug: 'ai/tools' }],
                },
                {
                    label: 'Self-hosting',
                    items: [
                        { slug: 'self-hosting/storage' },
                        { slug: 'self-hosting/report-pdf' },
                        { slug: 'self-hosting/admin-panel' },
                        { slug: 'self-hosting/queue-worker' },
                    ],
                },
                {
                    label: 'Help',
                    items: [
                        { slug: 'help/faq' },
                        { slug: 'help/monobank' },
                        { slug: 'help/privacy' },
                        // The landing page, served at /landing/ by the same container (an absolute URL, or Starlight prefixes /docs).
                        { label: 'About FundsFlow', link: 'https://fundsflow.fun/landing/' },
                    ],
                },
            ],
        }),
    ],
})
