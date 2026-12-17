# Money rules

- **No call without a price.** Prices come from DataForSEO's own price table
  (`appendix/user_data`, free), never hardcoded. Every paid call is estimated
  first and refused when it would break the job cap, the monthly cap or the
  balance.
- **Unknown is never zero.** When the price cannot be known in advance (a deep
  SERP, a result count only the answer will tell) the job waits for a manager's
  approval; after the first run the estimate is calibrated from the ledger.
- **An audit is priced by the pages the site has**: what the last complete crawl met,
  else the sitemap, else the published documents. The "Pages to crawl" limit is the
  most it can cost, and that is what the budgets are checked against. The default,
  10000, means the whole site: the crawl then stops at three times the known pages
  (at least 1000; 5000 at most through ai.artur.work), because the price of the limit
  is taken in advance and the unused part comes back after the crawl. Index coverage
  through ai.artur.work is priced the same way, by the pages Google returned last time.
- **A list cut off by its limit proves nothing about the rest**: when Google has more
  results than index coverage may read, no page is reported as missing from Google.
- **The response's `cost` is the truth** and is booked before the answer is used.
  `task_get` answers repeat the price of the task already charged and are booked
  at 0; when DataForSEO refunds a search shorter than asked, the refund is booked
  as a negative row.
- Above `approve_above` a job waits in "waiting for approval". Every refusal is
  written to the event log.
- Repeated questions are answered from the cache (SERP 7 days, keyword data 30
  days), free.

## See it in action

[![API explorer with a price preview](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/11-api-explorer-price-preview.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/11-api-explorer-price-preview.mp4)

[![Approval gate](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/12-approval-gate.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/12-approval-gate.mp4)

[![Budgets and the ledger](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/13-budgets-and-ledger.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/13-budgets-and-ledger.mp4)
