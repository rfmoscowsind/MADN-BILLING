# QA operator dialogs and disconnects
Native modal dialogs use showModal and close on Escape when idle. Confirmation dialogs focus Cancel, keep names as text, and wait for explicit acceptance. Plan deactivation is reversible. Removing an add-on or splitter output edits the draft only.

Admin local gis-account adds disconnects (up to three observed OLT online to offline transitions in 30 days, adjacent samples at most 15 minutes apart; null on unavailable identity) and history (optional private PPPoE session end snapshot). The snapshot under storage/app/private/gis-session-history.jsonl is mode 0600, one JSON record per unique mapped PPPoE account with id, username, asof, ends (three latest Unix times). Never commit exports. Session ends are not proof of optical failure.

Regression: use a temporary QA plan to test create/edit/toggle, Escape cancellation, explicit confirmation and cleanup. Open customer and finance dialogs, cancel and accept draft removal. Verify monthly chart focus updates day and amounts, 390px layout, session history and OLT reasons separately. Restore previous manifest, resources and GisAccount.php together for rollback. No migrations.
