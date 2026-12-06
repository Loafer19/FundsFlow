// Campaign token from the landing (landing/src/scripts/campaign.ts). The landing keeps it in localStorage
// ('fundsflow_campaign') and also adds ?c=<token> to its "Open app" links, so a sign-up on the web, with
// Google or with GitHub can be attributed to the campaign that brought the visitor.
const STORE_KEY = 'fundsflow_campaign'
const KEEP_MS = 30 * 24 * 60 * 60 * 1000
const TOKEN = /^[A-Za-z0-9]{8,48}$/

// The ?c= the landing link carried (an app on another origin can't read the landing's localStorage).
try {
    const fromUrl = new URLSearchParams(window.location.search).get('c')
    if (fromUrl && TOKEN.test(fromUrl)) {
        const stored = JSON.parse(localStorage.getItem(STORE_KEY) || 'null')
        if (!stored || stored.token !== fromUrl)
            localStorage.setItem(STORE_KEY, JSON.stringify({ token: fromUrl, at: Date.now() }))
    }
} catch {
    // Storage blocked: no attribution.
}

export const campaignToken = () => {
    try {
        const stored = JSON.parse(localStorage.getItem(STORE_KEY) || 'null')
        if (stored && TOKEN.test(stored.token) && Date.now() - Number(stored.at) < KEEP_MS) return stored.token
    } catch {
        // Storage blocked or malformed: no attribution.
    }
    return null
}

export const withCampaign = (url) => {
    const token = campaignToken()
    if (!token) return url
    return `${url}${url.includes('?') ? '&' : '?'}c=${encodeURIComponent(token)}`
}
