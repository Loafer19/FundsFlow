// Campaign attribution. Reports the visit (UTM tags, referrer, an anonymous random id) to the API once, then
// sends Telegram bot clicks to t.me/<bot>?start=c_<token> and "Open app" clicks to the app with ?c=<token>,
// so a new account (bot, email, Google or GitHub) can be attributed to the campaign. No IP is stored and
// nothing is sent when Do Not Track or Global Privacy Control is on. The token is kept in localStorage
// ('fundsflow_campaign'), which the app (same origin) reads too: frontend/src/services/campaign.js.
import { TELEGRAM_BOT_URL, VISITS_URL } from '../config'

const STORE_KEY = 'fundsflow_campaign'
const VISITOR_KEY = 'fundsflow_vid'
const DEDUPE_MS = 30 * 60 * 1000
const KEEP_MS = 30 * 24 * 60 * 60 * 1000
const UTM = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content'] as const

type Stored = { token: string; key: string; hasUtm: boolean; at: number }

const read = (): Stored | null => {
    try {
        return JSON.parse(localStorage.getItem(STORE_KEY) || 'null')
    } catch {
        return null
    }
}

const visitorId = (): string => {
    try {
        const saved = localStorage.getItem(VISITOR_KEY)
        if (saved && /^[A-Za-z0-9_-]{16,64}$/.test(saved)) return saved
        const id = crypto.randomUUID().replace(/-/g, '')
        localStorage.setItem(VISITOR_KEY, id)
        return id
    } catch {
        return crypto.randomUUID().replace(/-/g, '')
    }
}

// Telegram start payloads allow [A-Za-z0-9_-] and 64 characters, so c_<12-char token> fits.
const rewriteLinks = (token: string) => {
    for (const a of document.querySelectorAll<HTMLAnchorElement>(`a[href^="${TELEGRAM_BOT_URL}"]`)) {
        const url = new URL(a.href)
        url.searchParams.set('start', `c_${token}`)
        a.href = url.href
    }
    for (const a of document.querySelectorAll<HTMLAnchorElement>('a[data-app-link]')) {
        const url = new URL(a.href, location.href)
        url.searchParams.set('c', token)
        a.href = url.href
    }
}

const run = async () => {
    const nav = navigator as Navigator & { globalPrivacyControl?: boolean }
    if (nav.doNotTrack === '1' || nav.globalPrivacyControl) return

    const params = new URLSearchParams(location.search)
    const utm = Object.fromEntries(UTM.map((name) => [name, (params.get(name) || '').trim().toLowerCase().slice(0, 100)]))
    const hasUtm = UTM.some((name) => utm[name] !== '')
    const key = UTM.map((name) => utm[name]).join('|')
    const now = Date.now()
    const stored = read()

    // Same visit (30 minutes), or a plain visit after a tagged one (30 days): keep the earlier campaign.
    if (stored && ((stored.key === key && now - stored.at < DEDUPE_MS) || (!hasUtm && stored.hasUtm && now - stored.at < KEEP_MS))) {
        rewriteLinks(stored.token)
        return
    }

    try {
        const response = await fetch(VISITS_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ visitor_id: visitorId(), ...utm, referrer: document.referrer }),
            keepalive: true,
        })
        if (!response.ok) return
        const { token } = (await response.json()) as { token: string | null }
        if (!token) return
        localStorage.setItem(STORE_KEY, JSON.stringify({ token, key, hasUtm, at: now } satisfies Stored))
        rewriteLinks(token)
    } catch {
        // Offline or blocked: the links keep working without attribution.
    }
}

void run()
