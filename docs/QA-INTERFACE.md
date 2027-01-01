# QA review of admin and customer views

This change affects the Vue app, its shared dialogs, the stylesheet and the account, ONU and GIS views. It preserves invoice, provisioning and collector behavior. No schema migration is required. The repository also includes the existing read-only account adapter used by the QA installation. It reads the native ACS optical subtree and virtual RX separately, checks serial identity, and returns timestamped leaves under `ont.optical.native` and `ont.optical.virtual` when available. The adapter is used behind existing scoped endpoints. No new public route is introduced.

## What to check

- Run `npm run typecheck`, `npm run build` and `php -l app/GisAccount.php` in an isolated LXC with the matching lockfiles. Vite compiles the Vue templates. The TypeScript command alone does not cover Vue templates.
- Log in with a QA administrator and a customer separately. Visit all visible navigation items at desktop and phone widths. Check keyboard focus, Escape, close button alignment, table overflow, and the menu drawer. Cover the new customer, subscription, package, add-on, payment, expense and ticket forms. Close without submitting.
- With an authenticated Playwright page, invoke the following helper from the repository root in an existing QA browser harness. Use a unique customer label whose first match is exact, with an optical reading and positive sub-MB usage this month. The distribution point needs a customer outlet and room for one extra output. Use test fixture values only.

```js
const checkInterface = require('./scripts/qa-interface.cjs')
await checkInterface(page, {
  customer: process.env.QA_CUSTOMER_LABEL,
  point: process.env.QA_POINT_LABEL
})
```

The helper checks the three layouts at 1440, 820 and 360 pixels, expands ACS diagnostics, switches months, opens the splitter editor, drills into a child and returns, then cancels an unsaved add-on. It does not submit forms. Also verify chart behavior with browser-only responses for a zero day, missing month and a single recorded day in February. A missing sample has no bar. A recorded zero remains distinguishable from a missing day. OLT and ACS observations keep separate labels and timestamps.

## Release and rollback

Back up the current source and manifest privately. Compare the staged source with the intended revision. Install immutable hashed assets before switching the manifest atomically. Check the served files against the build and repeat the browser pass without asset interception. Keep the previous assets for old sessions. To revert, restore the prior source and manifest together, remove only newly introduced components for that revision, and verify the prior login bundle. Do not reset the database or change any integration settings for this release.
