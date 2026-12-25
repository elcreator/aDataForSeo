# aDataForSeo

aDataForSeo helps Evolution CMS site owners get found in search by turning
DataForSEO data into ranked, one-click changes to their own site. It reads
[DataForSEO](https://try.dataforseo.com/aDataForSeo) (Ad) — index coverage, a technical audit,
keyword demand, SERPs, rankings — and turns it into a short list of concrete
changes to **this** site, ranked by expected effect, each applied with one
click: sSeo titles and descriptions, redirects, draft pages. Work runs in the
background on the CMS task queue (or sTask), always within a budget.

- **Beginners** get a wizard (key or free demo data → where are your customers →
  budget) and plain-language "do this now" cards.
- **Professionals** get the page matrix with real (deduplicated) demand,
  difficulty measured on the actual top 10, keywords, rankings, the ledger, an API
  explorer with a price preview, CSV/XLSX exports and MCP tools for agents.

Package `elcreator/adataforseo`, Evolution CMS 3.5+, PHP 8.3+, GPL-3.0-or-later. On 3.6+ with
[evo-ui](https://github.com/evolution-cms/evo-ui) the module page lives in evo-ui's shell and follows the
manager's light/dark theme, with Tabler icons; on 3.5 it is a standalone page with the manager's Font Awesome.

## See it in action

[!["Do this now" cards](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/02-do-this-now-cards.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/02-do-this-now-cards.mp4)

More: [all demo clips](docs/videos.md)

## What it checks

| Check | What you get |
|---|---|
| Index coverage | your sitemap vs Google's `site:` results: pages Google does not show, search pages it shows instead |
| Technical audit | OnPage crawl: missing/duplicate titles and descriptions, 404s (with a redirect fix), redirect chains, canonicals, closed pages, broken links |
| Keyword demand | what people search for in your markets and languages, close variants counted once, mapped to existing pages or to pages worth creating, with a priority |
| Difficulty | the current top 10 of each important page, scored by the real strength of the sites there |
| Rank tracking | positions over time, a dashboard widget |
| Competitors | who wins your searches and which of their pages you lack |

Labs covers ~90 countries and only their local language; other languages
automatically go through Google Ads data. Places are matched in every spelling
you give (`Praha: en=Prague, uk=Прага`); the vocabulary of the vertical lives in
`config/lexicon/real_estate.php`.

## Requirements

- Evolution CMS 3.5.2+, PHP 8.3+ with curl, json, openssl and zlib
- The scheduler and a worker: the CMS task worker or sTask (see [Background work](#background-work))
- A DataForSEO account, an ai.artur.work balance, or neither: demo data needs no account

## Install

From the manager (Extras) or the command line of the site:

```sh
php core/artisan package:installrequire elcreator/adataforseo "*"
php core/artisan migrate
```

Then open **Modules → Search**. The migration adds three permissions
([Permissions](docs/permissions.md)).

### Background work

Jobs run in slices on the CMS task queue. A server needs what any Evolution
CMS 3.5 site with background tasks needs:

```sh
php core/artisan system:task-worker          # a long-running worker (supervisor/systemd)
* * * * * cd /path/to/core && php artisan schedule:run >> /dev/null 2>&1
```

The scheduler runs `adfs:tick` every minute: it wakes jobs whose DataForSEO tasks
should be ready (a slice never sleeps), re-queues jobs whose worker died, starts
scheduled checks, purges old data and reconciles the ledger with the account
balance once a day. With [sTask](https://github.com/Seiger/sTask) installed, jobs
run as an sTask worker instead (`queue.driver`: `auto` / `system` / `stask`).

## Quick start

1. Open **Modules → Search**. The wizard asks for a DataForSEO login, an ai.artur.work key, or
   demo data, then where your customers are and the budget.
2. Run the first check and work through the "do this now" cards.
3. Apply a fix with one click: titles, descriptions and redirects go through
   [sSeo](docs/integrations.md), draft pages through the CMS. Without sSeo the findings are shown as instructions.

## Your DataForSEO account

With your own DataForSEO account the data is yours: shown, stored, exported and
cached as you like (confirmed by DataForSEO's customer success team, November
2026). No account yet? The wizard, and every popup that says a DataForSEO account is
needed, has a **Try DataForSeo for free** button (an
affiliate link, marked as an ad and disclosed; the plugin's author may earn a
commission; change it with `api.signup_url`), and
**demo data** works without any account: invented but realistic answers built
around your own pages, nothing leaves the server. DataForSEO's free **sandbox**
is the third option.

The login is stored encrypted (AES-256-GCM; key from `ADATAFORSEO_SECRET` or a
generated `core/custom/adataforseo.secret`), masked in every response, never
logged and never put in queue payloads. `DATAFORSEO_LOGIN` / `DATAFORSEO_PASSWORD`
in the environment also work.

## Two ways to pay

- **Your own DataForSEO account** (above): everything is available, priced in US dollars.
- **Your ai.artur.work balance**: no DataForSEO account. Choose "Pay from my ai.artur.work balance" in the wizard, then
  either **Connect with ai.artur.work** (you allow the site there and set a spending limit; no key to copy) or **paste an API
  key** created on ai.artur.work. Index coverage, the technical audit and difficulty run through it, quoted in euros before
  you start and booked as the gateway charges them. Keyword demand, rank tracking, competitors and the API explorer need your
  own DataForSEO account (DataForSEO's terms keep keyword and search-result records out of resale); the module says so
  instead of failing. The gateway address is `gateway.url` in the configuration.

**Remove the key** in Account deletes it from this site only; it stays valid on ai.artur.work until you delete it in your
profile there. If it is deleted, rotated or restricted there, the module says so on every tab while the key is in use, else in Account (it asks when the page opens
and when its window gets the focus back) and offers **Reconnect to ai.artur.work**, which replaces the saved key. An
ai.artur.work account has one connected key per site, so do not connect a personal key and the site-wide key with the same
account: only the last one works.

The ai.artur.work key is encrypted with the same secret as the login (`ADATAFORSEO_SECRET`, or the generated
`core/custom/adataforseo.secret`). You do not need to know that secret, but back it up with the database:

- *Moving to `ADATAFORSEO_SECRET`*: the generated file is still read as the previous secret, and the key is rewritten
  under the new one the first time it is used.
- *Rotating*: put the old value in `ADATAFORSEO_SECRET_PREVIOUS` (comma-separated for several) and set the new
  `ADATAFORSEO_SECRET`. The key is rewritten on first use. A DataForSEO login is not: save it again before you remove
  the old secret.
- *Losing it* (restored database, rebuilt container, site moved without the file): the module says that the key cannot
  be read, with the Connect button right there. Connecting again replaces it.

**Titles and descriptions written by AI** (optional, off by default): in Settings, set "Title and description
suggestions" to ai.artur.work. Every title or description fix then gets a **Suggest with AI** button. The first click
shows the price, the second writes three variants from the page's own data (its search, title, text, place, the pages
next to it). The gateway rejects a variant that states a figure or name the page does not have. **Use this** only fills the
field; nothing is saved until you click Apply. It is paid in euros from the ai.artur.work key, whichever way the site
pays for its analytics (about €0.001 per page).

## Documentation

- [Permissions](docs/permissions.md) - the three module permissions and what applying a fix needs
- [Money rules](docs/money.md) - prices, caps, approval, the ledger and the cache
- [sSeo, sLang, sMultisite](docs/integrations.md) - one-click fixes, undo, the "Search" block
- [Configuration and commands](docs/configuration.md) - config keys and `adfs:*` commands
- [MCP](docs/mcp.md) - `adataforseo.*` tools for AI agents and the agent skill
- [Videos](docs/videos.md) - every demo clip

## Development

```sh
ci/compose-evo.sh <dir> --dev && ci/run-tests.sh <dir>   # a CMS with this plugin and the test tools, then Pest
ci/demo.sh                                       # CMS + plugin + demo data in Docker, http://localhost:8080/manager/
```

See `ci/README.md` for the pipeline.

## License

GPL-3.0-or-later.
