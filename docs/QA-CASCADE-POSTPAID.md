# QA on CT157

The GIS screen uses a map and node list. Open an ODP to configure outputs. A custom splitter uses 1–64 distinct port numbers, with power percentages totaling 100. Select a direct child, local branch or spare. Zero denotes local and negative IDs address imported customer points. The port number is the splitter output, distinct from a physical cable port. Attach direct children first. No new fiber connection is inferred from a name. A missing branch or local fanout makes the optical estimate partial. Calculations assume ideal split losses plus configured losses and mapped fiber distance.

Plans default to prepaid. New postpaid subscriptions use a manually selected service start. First and subsequent periods are [start, next monthly anchor), clamped to month end. Issue on the exclusive end date. Payment deadline equals that date plus terms_days (0–90 days). The job catches up missed periods. Charges and extras are snapshotted at issue time. Paying an old postpaid invoice does not reset the service clock. Existing subscriptions keep their original billing mode.

POST /billing/expense requires admin, spent_on (YYYY-MM-DD), unique reference, category, description and positive integer amount in rupiah. POST /billing/export with month YYYY-MM downloads CSV. Invoice totals are by due date, cash receipts by payment time in Jakarta, expenses by spent_on. Net cash excludes unpaid invoices.

POST /api/v1/mobile/subscriptions, invoices and payments return addons (array of name and amount), addons_total in rupiah and billing_mode. Home includes addons on both Langganan and Tagihan. Subscription/invoice periods use period_start and period_end. The payments list reflects actual QA ledger entries only.

Run php scripts/qa-postpaid.php in the QA application after migrations. All fixtures are rolled back.
