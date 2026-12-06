// Adds the landing's campaign token to bot and app links (docs visitors who came from an ad):
// t.me/funds_flow_bot gets ?start=c_<token>, links to the app (site root) get ?c=<token>.
// Reads localStorage only, the visit itself is reported by the landing (landing/src/scripts/campaign.ts).
// Does nothing when Do Not Track or Global Privacy Control is on.
;(function () {
    try {
        if (navigator.doNotTrack === '1' || navigator.globalPrivacyControl) return
        var stored = JSON.parse(localStorage.getItem('fundsflow_campaign') || 'null')
        if (!stored || !/^[A-Za-z0-9]{8,48}$/.test(stored.token) || Date.now() - Number(stored.at) > 30 * 24 * 60 * 60 * 1000) return
        var links = document.querySelectorAll('a[href]')
        for (var i = 0; i < links.length; i++) {
            var url = new URL(links[i].href, location.href)
            if (url.hostname === 't.me' && url.pathname === '/funds_flow_bot') {
                url.searchParams.set('start', 'c_' + stored.token)
            } else if (url.origin === location.origin && url.pathname === '/') {
                url.searchParams.set('c', stored.token)
            } else {
                continue
            }
            links[i].href = url.href
        }
    } catch (e) {}
})()
