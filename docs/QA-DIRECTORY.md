# R06 • Customer and traffic detail

POST /workspace/gis-directory returns rows for local, coordinate-matched legacy map accounts. POST /workspace/subscription-detail takes a positive subscription id and uses the shared GIS reading view with native profile and manual payments. Both require authenticated admin access and return private no-store data. The legacy and native identifier spaces are separate. Native telemetry and OLT transitions start at binding. An absent binding must not expose another identity's readings.

Traffic rows may carry subscription_id or legacy_id. Prefer the actual binding. Legacy IPoE labels require a verified address (cached at most 30 seconds, live check again on detail). Queue rows without a customer are not interactive. The legacy payment and PPPoE history remain snapshots.

Regression checklist for isolated QA
- Open a mapped account from the traffic table, customer archive and GIS. Compare daily values and the session/event panels across all three. Change month, use keyboard focus, then Escape.
- Open two separate native services, including one with no verified binding. Check absence of traffic on the latter. Confirm no legacy payments appear on either.
- At 390px check that the plot and events are visible, not just that the dialog fits. Open a row directly at that width in each table.
- Non-admin requests to both endpoints must return 403. Restore prior resources, PHP and Vite manifest together for rollback. No migration.
