# aDataForSeo

Gets the Evolution CMS site it is installed on found in search. It reads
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

More: [all 30 demo clips](https://github.com/elcreator/videoassets/blob/main/aDataForSeo/README.md)

## Install

From the manager (Extras) or the command line of the site:

```sh
php core/artisan package:installrequire elcreator/adataforseo "*"
php core/artisan migrate
```

Then open **Modules → Search**. The migration adds three permissions (role 1
holds all of them):

| Permission | Allows |
|---|---|
| `adataforseo` | open the module, read reports and cached data |
| `adataforseo_spend` | start or approve work that costs money, within the budgets |
| `adataforseo_manage` | keys, budgets, schedules, project settings |

Applying a fix additionally needs what the CMS needs for that change, checked at
the moment of the click: `save_document` and access to the document for sSeo
fields, `new_document` for drafts, the sSeo module permission for redirects.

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

[!["Try DataForSeo for free" sign-up button](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/19-try-dataforseo-signup.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/19-try-dataforseo-signup.mp4)

[![The first-run wizard on demo data](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/01-wizard-demo-data.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/01-wizard-demo-data.mp4)

## Two ways to pay

- **Your own DataForSEO account** (above): everything is available, priced in US dollars.
- **Your ai.artur.work balance**: no DataForSEO account. Choose "Pay from my ai.artur.work balance" in the wizard, then
  either **Connect with ai.artur.work** (you allow the site there and set a spending limit; no key to copy) or **paste an API
  key** created on ai.artur.work. Index coverage, the technical audit and difficulty run through it, quoted in euros before
  you start and booked as the gateway charges them. Keyword demand, rank tracking, competitors and the API explorer need your
  own DataForSEO account (DataForSEO's terms keep keyword and search-result records out of resale); the module says so
  instead of failing. The gateway address is `gateway.url` in the configuration.

**Titles and descriptions written by AI** (optional, off by default): in Settings, set "Title and description
suggestions" to ai.artur.work. Every title or description fix then gets a **Suggest with AI** button. The first click
shows the price, the second writes three variants from the page's own data (its search, title, text, place, the pages
next to it). The gateway rejects a variant that states a figure or name the page does not have. **Use this** only fills the
field; nothing is saved until you click Apply. It is paid in euros from the ai.artur.work key, whichever way the site
pays for its analytics (about €0.001 per page).

[![Account: data source and billing](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/21-account-keys-and-billing.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/21-account-keys-and-billing.mp4)

[![Paying from an ai.artur.work balance](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/23-ai-artur-work-balance-real-run.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/23-ai-artur-work-balance-real-run.mp4)

[![Suggest with AI: three title variants](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/24-suggest-with-ai.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/24-suggest-with-ai.mp4)

## Money rules

- **No call without a price.** Prices come from DataForSEO's own price table
  (`appendix/user_data`, free), never hardcoded. Every paid call is estimated
  first and refused when it would break the job cap, the monthly cap or the
  balance.
- **Unknown is never zero.** When the price cannot be known in advance (a deep
  SERP, a result count only the answer will tell) the job waits for a manager's
  approval; after the first run the estimate is calibrated from the ledger.
- **The response's `cost` is the truth** and is booked before the answer is used.
  `task_get` answers repeat the price of the task already charged and are booked
  at 0; when DataForSEO refunds a search shorter than asked, the refund is booked
  as a negative row.
- Above `approve_above` a job waits in "waiting for approval". Every refusal is
  written to the event log.
- Repeated questions are answered from the cache (SERP 7 days, keyword data 30
  days), free.

[![API explorer with a price preview](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/11-api-explorer-price-preview.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/11-api-explorer-price-preview.mp4)

[![Approval gate](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/12-approval-gate.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/12-approval-gate.mp4)

[![Budgets and the ledger](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/13-budgets-and-ledger.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/13-budgets-and-ledger.mp4)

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

[![Index coverage](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/03-index-coverage.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/03-index-coverage.mp4)

[![Keyword demand and the page matrix](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/06-keyword-demand-page-matrix.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/06-keyword-demand-page-matrix.mp4)

[![Difficulty from the real top 10](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/07-difficulty-serp-top10.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/07-difficulty-serp-top10.mp4)

## sSeo, sLang, sMultisite

With [sSeo](https://github.com/Seiger/sSeo) installed, fixes write through
`sSeo::updateSeoFields()` (changed fields only) and its redirect table; every
change keeps the previous value and can be undone while the field still holds
what was written. Without sSeo the same findings are shown as instructions.
sLang languages and sMultisite domains are respected.

On the document form, the page's search, its demand, Google's top 10 and the
open findings are shown in a "Search" block. With an sSeo that has the
`sSeoFieldsRender` event ([Seiger/sSeo#19](https://github.com/Seiger/sSeo/pull/19)),
the block sits under sSeo's own title and description in every language tab.
**Use this** fills a suggested value into the field (with AI suggestions on,
also **Suggest with AI**). Saving the document stores it, books it in the
module's history like Apply does, so it can be undone, and closes the finding.

[![One-click title fix through sSeo](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/26-sseo-apply-title-fix.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/26-sseo-apply-title-fix.mp4)

[![A 404 becomes a 301 in sSeo](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/28-sseo-404-redirect-written.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/28-sseo-404-redirect-written.mp4)

[!["Use this" under sSeo fields on the document form](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/29-sseo-use-this-on-document.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/29-sseo-use-this-on-document.mp4)

## Configuration

`config/aDataForSeo.php`, merged under `cms.settings.aDataForSeo`; override in
`core/custom/config/cms/settings/aDataForSeo.php`. Highlights: `api.env`,
`api.cache_ttl`, `queue.driver`, `queue.pingback` (DataForSEO wakes waiting jobs
via a signed public URL), `limits.*`, `budget.monthly_cap` (5.00),
`budget.job_cap` (2.00), `budget.approve_above` (0.50), `research.weights`.

[![Settings: AI suggestions, schedules, weights, mode](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/18-settings-ai-suggestions-mode.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/18-settings-ai-suggestions-mode.mp4)

## Commands

```sh
php core/artisan adfs:tick                      # what the scheduler runs every minute
php core/artisan adfs:demo --documents --run    # seed a demo project and run every check on demo data
php core/artisan adfs:demo --sandbox --run      # the same against DataForSEO's free sandbox
```

## MCP

With [eMCP](https://github.com/evolution-cms/emcp) installed, agents get
`adataforseo.coverage`, `.audit`, `.matrix`, `.serp`, `.rankings` and `.estimate`,
plus `.apply_fix`, `.create_draft`, `.start_job` and `.undo_change` behind eMCP's
write gate, with exactly the permissions of the token's manager. Fix previews
accept the same `fields` and `new_url` overrides as applying; estimates and job
starts accept the same `options`. Drafts remain unpublished, undo refuses later
edits, and jobs still obey budgets and the module's approval gate. Undo can delete
drafts, so it also requires eMCP's destructive tools setting and scope.

The [`adataforseo` skill](skills/adataforseo/SKILL.md) guides agents through
findings, fix previews, draft pages, job estimates and undo. Install it as a
Claude Code plugin from the eMCP marketplace:

```bash
claude plugin marketplace add evolution-cms/evo-mcp
claude plugin install adataforseo@evolution-cms
```

## Development

```sh
ci/compose-evo.sh <dir> --dev && ci/run-tests.sh <dir>   # a CMS with this plugin and the test tools, then Pest
ci/demo.sh                                       # CMS + plugin + demo data in Docker, http://localhost:8080/manager/
```

See `ci/README.md` for the pipeline.

## Demo clips

- [Technical audit: title and description fixes](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/04-audit-title-description-fix.mp4)
- [404 to redirect fix](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/05-404-redirect-fix.mp4)
- [Rank tracking](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/08-rank-tracking.mp4)
- [The dashboard widget](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/09-dashboard-widget.mp4)
- [Competitors](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/10-competitors.mp4)
- [CSV and XLSX export](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/14-export-csv-xlsx.mp4)
- [Create a draft page](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/15-create-draft-page.mp4)
- [Undo a change](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/16-undo-a-change.mp4)
- [The "Search" tab on the document form](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/17-document-search-block.mp4)
- [Ignore a finding and restore it](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/20-ignore-and-restore.mp4)
- [The module in the Evolution 3.6 manager shell](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/25-evo-3-6-light-dark-theme.mp4)
- [Undo puts the previous sSeo value back](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/27-sseo-undo-restores-value.mp4)
- [Your own DataForSEO account on a real site](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/22-own-dataforseo-account-real-run.mp4)
- [DataForSEO's free sandbox](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/30-dataforseo-sandbox.mp4)

## License

GPL-3.0-or-later.
