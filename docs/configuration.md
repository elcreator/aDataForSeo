# Configuration

`config/aDataForSeo.php`, merged under `cms.settings.aDataForSeo`; override in
`core/custom/config/cms/settings/aDataForSeo.php`. Highlights: `api.env`,
`api.cache_ttl`, `queue.driver`, `queue.pingback` (DataForSEO wakes waiting jobs
via a signed public URL), `limits.*`, `budget.monthly_cap` (5.00),
`budget.job_cap` (2.00), `budget.approve_above` (0.50), `research.weights`.

## Commands

```sh
php core/artisan adfs:tick                      # what the scheduler runs every minute
php core/artisan adfs:demo --documents --run    # seed a demo project and run every check on demo data
php core/artisan adfs:demo --sandbox --run      # the same against DataForSEO's free sandbox
```
