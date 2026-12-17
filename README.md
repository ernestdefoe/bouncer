# Bouncer

A bot guard for Flarum 2 that runs on your own server. It turns away the AI
crawlers you don't want and verifies real search engines by DNS. Suspicious
clients get a quick proof-of-work check, bursts are rate limited, and staff
get a log of what happened. You don't need Cloudflare's proxy or a
third-party captcha, and members get no extra JavaScript or database work.

![The challenge a suspicious client sees: "Just a moment…", with a progress bar](screenshots/challenge.png)

## Features

- **AI crawlers, one by one.** GPTBot, ClaudeBot, CCBot, Bytespider,
  Meta-ExternalAgent, Amazonbot and the other training crawlers are blocked
  by default. AI search bots (OAI-SearchBot, Claude-SearchBot,
  PerplexityBot…), assistants fetching a page for someone (ChatGPT-User,
  Claude-User…) and SEO tools are allowed by default. Switch any of them
  either way. A blocked bot gets a 403.
- **robots.txt and ai.txt.** Blocked bots are listed in `robots.txt`, so the
  polite ones stop asking. Robots-only opt-outs such as Google-Extended and
  Applebot-Extended are included. If another extension already serves a
  robots.txt, Bouncer adds its group to it. You can also serve a
  [Spawning ai.txt](https://site.spawning.ai/spawning-ai-txt) that opts the
  whole site out of training. A button checks whether your web server
  actually hands those paths to Flarum.
- **Real search engines are never challenged.** Googlebot, Bingbot,
  Applebot, Yandex, Baidu, Yahoo, Seznam and Petal are verified the way the
  engines document: the reverse DNS name must belong to the engine, and it
  must resolve back to the same address. Results are cached for a day.
  Anything that only claims to be Googlebot is turned away. That includes a
  rented Google Cloud VM, whose `googleusercontent.com` name doesn't count.
- **A challenge, not a captcha.** A suspicious guest sees a small
  self-contained page (no forum assets) whose browser works out a SHA-256
  proof of work. That takes a tenth of a second on a laptop and well under a
  second on an older phone. It then returns to the page they asked for, with
  a signed cookie for that browser and network, so they aren't asked again
  for a week. Scripts that can't
  run JavaScript never get past it. If you already use a Turnstile extension
  ([flectar/flarum-turnstile](https://github.com/flectar/flarum-ext-turnstile)),
  you can show Turnstile instead, with the same keys.
- **What earns a challenge:**
  - HTTP libraries and headless browsers (curl, python-requests, Go, Java,
    Scrapy, HeadlessChrome, Puppeteer, Playwright…), and requests with no
    user agent at all;
  - "browsers" missing the headers every real browser sends (no
    Accept-Language, or a recent Chrome or Firefox without Sec-Fetch headers
    on HTTPS);
  - visitors from data-centre networks: about 55 cloud and hosting networks
    (AWS, Google Cloud, Azure, Hetzner, OVH, DigitalOcean, Alibaba,
    ByteDance…), with their prefixes from RIPEstat, refreshed weekly;
  - bursts: more than 60 requests a minute from one address (adjustable),
    with a hard limit (429) above 300;
  - everyone, when you switch on "under attack".
  Each signal can be switched off, and some can block instead.
- **Your server, your addresses.** Behind nginx, a container or a load
  balancer, tell Bouncer which header your proxy sets (`X-Forwarded-For` or
  `X-Real-IP`). The overview shows what your own request carried, so you
  can pick the right one. That header is read only for requests from your
  proxy (a private address, or one you list). Bouncer believes
  `CF-Connecting-IP` only when the request really came through Cloudflare's
  published ranges. Until it can see visitors' addresses, the admin page
  says so, and the per-address checks stand down instead of challenging
  everyone.
- **A log for staff.** Allowed bots, challenges, solved and failed answers,
  blocks and rate limits, with the address, user agent, path, reason and hit
  count. One row per address and reason every ten minutes, so a hammering
  bot writes a handful of rows. The overview shows the last seven days and
  the busiest bots. Entries are kept for 14 days (adjustable).
- **Monitor only.** Log what Bouncer would do without challenging anyone,
  to see what it catches before switching it on.
- **Allow and block lists.** Addresses and ranges, user-agent text, paths
  that are never checked (feeds, sitemaps and robots.txt by default), extra
  AS numbers to count as data centres, or ones to leave out.

- **A world map.** Where requests come from, through six lenses: turned
  away, bot share, AI crawlers, real visitors, scanner probes, and
  impostors (fake search engines, and data-centre addresses sent to the
  challenge). Each lens comes with a ranking. Click a country for its
  dossier: who came, its busiest crawlers, the hour of day, and the last 14
  days. Today, 7 or 30 days, compared with the period before, with zoom to
  Europe or Asia.
  - **Nothing personal is kept.** Requests are counted by country and kind,
    and no address is ever stored for the map.
  - **Small counts are hidden:** a country with one or two members reads
    "fewer than 3".
  - **Retention:** daily totals are kept for 90 days (adjustable).

![The admin overview: the week by action, the busiest bots, and the address Bouncer sees](screenshots/admin-overview.png)

![The world map: countries coloured by requests turned away, with a ranking beside the map](screenshots/admin-map.png)

## What it never touches

- **Signed-in members**: they are never checked. The map counts a member
  once per session, which costs one session value and no query. No
  JavaScript is added to the forum for anyone.
- **API clients with a token** (apps, bots, a GitHub release announcer) and
  Flarum's own internal API calls.
- **The server itself.** Requests from loopback (a Docker health check
  curling `http://127.0.0.1/`, a cache warmer, cron) are never checked.
- **Anything but GET and HEAD.** Logins, posting, webhooks and payment
  callbacks go straight through.
- **Ordinary visitors' database work.** A guest who isn't suspicious costs
  one counter increment (in APCu if PHP has it, otherwise Flarum's cache)
  and no database queries. Counting the request for the map adds a country
  lookup in a local file and one ~12-byte line appended to a file: about
  11 µs on Linux, measured with `tools/bench-map.php`.

## Install

```sh
composer require ernestdefoe/bouncer
php flarum migrate
php flarum cache:clear
```

Then enable Bouncer in the admin. To start gently, set the mode to **Monitor
only** for a day and read the log.

The data-centre list is refreshed weekly by Flarum's scheduler, so make sure
`php flarum schedule:run` runs from cron. A snapshot ships with the
extension, so it works from the first request. You can refresh by hand with
`php flarum bouncer:networks`, or with **Refresh now** on the Overview tab,
which runs in the background (on Flarum's queue worker if you run one, or
else from the scheduler within a minute) and reports back when it's done.

The map's country database (DB-IP's free IP to Country Lite, about 4.5 MB)
is downloaded by the same scheduler within a few minutes of installing, then
once a month. It is never fetched while a page loads. You can also run
`php flarum bouncer:map --download`, or use **Download now** on the Map tab.
Every minute, the scheduler folds the map's counts into totals. Turn the map
off under **Rules → World map**.

### Good to know

- **robots.txt and ai.txt** have to reach Flarum. Many nginx setups answer
  `/robots.txt` from disk (`location = /robots.txt { … }`). Use **Check what
  crawlers see** on the Crawlers tab.
- **Reverse proxy:** choose the header on the Overview tab. Use the one your
  proxy sets itself. With nginx that's `X-Forwarded-For` with
  `proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;`, or
  `X-Real-IP` with `proxy_set_header X-Real-IP $remote_addr;`. A header the
  proxy only passes along can be forged by anyone.
- **Allowed bots, link previews and monitors** are let in by name, so they
  can't use more than the burst limit (60 requests a minute per address).
  Real crawlers never need more. Real search engines are verified, so the
  limit never applies to them.
- **Your own JSON endpoints** that other servers fetch as guests with an HTTP
  library (licence or update feeds, for example): add their paths under
  **Never check these paths**.
- With OPcache (on by default in PHP-FPM), the data-centre list costs
  nothing to load. Without it, about 3 ms on the requests that need it. If
  OPcache is set never to check timestamps (`opcache.validate_timestamps=0`),
  PHP-FPM picks up a refreshed list at its next restart.
- Run Flarum's scheduler as the web server's user, as Flarum's docs say. A
  refresh run as root leaves a list the admin page's **Refresh now** can't
  replace.
- **API rate limits:** guests' API calls only ever meet the hard limit
  (429). A challenge there would reach the forum's page as an error it
  can't act on, and guests behind one shared address browse the API
  together.

- **Scanner probes the web server answers itself** never reach Flarum, so
  the map can't count them. With Flarum's usual nginx config, that's paths
  ending in `.php` (`/wp-login.php`) and dotfiles (`/.env`). Probes for
  `/wp-admin/`, `/phpmyadmin/`, `/cgi-bin/` and the like do reach Flarum and
  are counted.
- **The map behind Cloudflare** takes the visitor's country from Cloudflare's
  `CF-IPCountry`, but only when the request really came through Cloudflare.
  Behind your own proxy, it looks up the address Bouncer resolves, so set
  the header on the Overview tab first.

## Credits

- IP geolocation by [DB-IP](https://db-ip.com), licensed
  [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). It is
  downloaded to your server and never shipped with the extension.
- Map outlines: [Natural Earth](https://www.naturalearthdata.com) 1:110m
  (public domain), via [world-atlas](https://github.com/topojson/world-atlas)
  (ISC), projected once with `tools/build-world-map.mjs`.

## Screenshots

| | |
|---|---|
| ![Crawlers](screenshots/admin-crawlers.png) | ![Rules](screenshots/admin-rules.png) |
| ![Log](screenshots/admin-log.png) | ![Challenge on a phone](screenshots/challenge-phone.png) |
| ![The map in dark mode](screenshots/admin-map-dark.png) | ![A country's dossier on a phone](screenshots/admin-map-phone.png) |

## Support

Bug reports and questions: the
[support forum](https://ernestdefoe.online/t/bouncer) or
[GitHub issues](https://github.com/ernestdefoe/bouncer/issues).

☕ If you like the things I have built, consider
[buying me a coffee](https://buymeacoffee.com/ernestdefoe).

MIT licensed.
