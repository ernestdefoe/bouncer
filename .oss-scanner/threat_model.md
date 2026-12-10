# Threat model: Bouncer (ernestdefoe/bouncer)

## What this project does
Bouncer is a bot guard for Flarum 2 that runs inside the forum. Middleware on the forum stack (src/Http/Guard.php) and the API stack (src/Http/ApiGuard.php) inspects guests' GET and HEAD requests and lets them through, shows a proof-of-work (or Turnstile) challenge page, blocks them (403) or rate limits them (429). src/Inspector.php decides, in order: loopback and the admin's address and user-agent lists; search engines verified by reverse and forward DNS (src/Crawler.php); listed AI bots the admin blocks; per-address burst counts (src/Counter.php); allowed bots and link previews; a valid pass cookie; then the signals that earn a challenge (everyone, no or tool user agent, missing browser headers, data-centre networks, bursts). A solved challenge earns a signed "bouncer" pass cookie bound to the user agent and network (src/Tokens.php). It also serves or extends robots.txt and ai.txt (src/Http/RobotsFiles.php), keeps a log for admins (bouncer_log), and refreshes data-centre and Cloudflare ranges from RIPEstat and cloudflare.com into a PHP file (src/Network/Updater.php).

It sits in front of every guest page, so both bypasses and false blocks matter.

## Where untrusted input enters
- Every guest GET/HEAD request on the forum and API: User-Agent, Accept-Language, Sec-Fetch-Mode, the path and query, the bouncer cookie, and the address headers X-Forwarded-For, X-Real-IP, CF-Connecting-IP and Forwarded.
- src/ClientIp.php: REMOTE_ADDR, then only the header the admin picked (ip_header, default none), read only when the connection comes from a private, loopback or admin-listed proxy, walked from the right. CF-Connecting-IP is believed whenever the resolved address is in Cloudflare's published ranges.
- POST /bouncer/verify (src/Http/VerifyController.php): CSRF-exempt, no auth. Takes the signed challenge "c", the solution "s" or a Turnstile response. Challenges last ten minutes, are bound to the network (/24 or /48) and user agent, can be used once (nonce in cache), and are capped at 20 tries a minute per address. Success redirects to the return path, always under the forum's base URL.
- Reverse DNS answers (PTR, then A/AAAA) for addresses claiming to be search engines. Lookups are capped at 30 a minute forum-wide; a DNS error or a spent budget is "unknown", not "fake".
- Network data fetched by `bouncer:networks` (weekly) or Admin "Refresh now", written as a PHP file with var_export and loaded with include.
- Admin-only API: the resource bouncer-log (index, DELETE clear) and /api/bouncer/status, POST and GET /api/bouncer/networks, GET /api/bouncer/robots-check (fetches only the forum's own robots.txt and ai.txt). Settings are saved through core's settings endpoint.
- Guest-supplied user agents and paths stored in the log and shown on the admin Log tab.

## Trust boundaries
- Signed-in users, requests with an API key, Flarum's internal API calls, and anything but GET/HEAD are never inspected. A guest who can make Guard think they are one of these skips every check.
- The pass cookie and the challenge are HMACs with the secret ernestdefoe-bouncer.secret (generated on first use, 32+ bytes). Forging, replaying across networks, or stretching either one is a boundary crossing.
- Address headers from the internet are untrusted. Only a trusted proxy's header counts. Anything that lets a guest pick their own address can evade rate limits and lists, or push another person's address over the limit.
- A user agent proves nothing. Allowed bots and friendly agents are let in by name, but only under the burst limit. Search engines get unlimited access only after DNS verification.
- Blocking or challenging real visitors is a failure too: members, loopback (with no proxy header), exempt paths (robots.txt, sitemap, feeds, .well-known and others by default) and POSTs must stay untouched.

## Components that matter most / least
- Most: src/Http/Guard.php (who is skipped), src/ClientIp.php, src/Inspector.php, src/Tokens.php, src/Http/VerifyController.php (token check, replay, rate cap, redirect), src/Crawler.php and the ENGINES suffix list in src/Agents.php, src/Http/Challenge.php and resources/views/challenge.blade.php (escaping of the token and return path), src/Network/Updater.php and Networks.php (fetched data becomes an included PHP file), src/Network/RangeSet.php (CIDR matching), the admin Log tab (js/src/admin/components/LogTab.tsx) rendering guest-supplied strings.
- Less: src/Robots.php output, src/Log.php aggregation, src/Console/PruneCommand.php, the overview charts.
- Out of scope: Cloudflare Turnstile and RIPEstat themselves, reverse proxies the owner runs, DNS infrastructure, Flarum core's session and API key authentication.

## How to exercise it
- `ext-test` runs the unit suite (tests/unit: Agents, ClientIp, RangeSet, Tokens, Updater) and the integration suite (tests/integration/api: Admin, Challenge, Guard, Queries, Refresh, Robots) offline on SQLite.
- `forum-start` serves a forum with Bouncer enabled at http://127.0.0.1:8080/ through PHP's built-in server, so there is no real proxy and every request comes from 127.0.0.1. Accounts: admin (administrator), mod (Mods group), alice and bob (members), password "password"; a discussion by alice exists. Mail goes to the log.
- Loopback with no proxy header is always let through, so to act as an outside guest set the address header setting (ernestdefoe-bouncer.ip_header) to X-Forwarded-For on the Overview tab (loopback is a trusted proxy) and send `X-Forwarded-For: <public address>`. Then try curl and empty user agents, missing Accept-Language, bot names, many requests a minute, and forged, replayed or cross-network pass cookies and challenges.
- There is no network: DNS fails, so every claimed engine is "unknown" (unverified, not fake), and network refreshes fail. The shipped snapshot resources/networks.php is used. Do not report offline DNS failure itself as a bypass.

## How we rate severity
- Critical: code execution, for example fetched or admin-entered network data reaching the included PHP file as code; admin takeover; a guest reading the secret.
- High: forging or replaying a pass or challenge (wrong network, wrong user agent, expired, used twice); stored XSS on the admin page from a guest's user agent or path; an open redirect from /bouncer/verify; a guest choosing their own address despite ip_header (header spoofing that is honoured from an untrusted hop), used to get another visitor's address rate limited or blocked; a guest made to look signed in, internal or key-authenticated; any /api/bouncer or bouncer-log endpoint reachable by a non-admin.
- Medium: a bypass that only lets a crawler or scraper through, such as faking a search engine past DNS verification, spending the DNS lookup budget so fakes stay "unknown", a suffix match that accepts a look-alike domain, or evading bursts by rotating within one network; blocking or challenging members, exempt paths or ordinary browsers by mistake; CSRF on low-impact actions.
- Low: denial of service that needs an admin (bad lists, a very high difficulty), log growth, hardening without a demonstrated exploit.
- Administrators are fully trusted. An admin who blocks every visitor or trusts a spoofable header on purpose has not found a vulnerability.

## Anything to leave alone
- Monitor mode logs and lets everything through by design.
- Allowed bots are let in by user agent name, under the burst limit, as the README says.
- A DNS error means "unknown" on purpose, so a resolver hiccup never locks out a real crawler.
- /bouncer/verify is CSRF-exempt on purpose; the worst a forged post does is give a pass the visitor could earn anyway.
- Guests' API calls only meet the hard limit, never a challenge.
