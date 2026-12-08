# Money rules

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
