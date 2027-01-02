# Release notes

## 1.0.0-rc.9

Campaign imports check the 2 MiB limit while reading the file and before processing the campaign data.

Use the normal Magento deployment process and clean the affected caches. Verify this prerelease in staging.

## 1.0.0-rc.8 · 2026-12-28

- Align Composer and local archive installation instructions with the matching Product Labels and Product Labels Insights 1.0.0-rc.8 prereleases. Magento behavior and the schema are unchanged.

## 1.0.0-rc.7 · 2026-12-28

- Load the Hyvä runtime when a selection, shopper input or cart event requires it. An untouched eligible product page waits up to 1.2 seconds. Keep the normal private lookup on pages with possible parent offers.
- Keep selections independent when two cards for the same configurable product initialize at different times. Preserve expanded details and keyboard focus when a responsive title moves.
- Announce a verified selection or the removal of its previous label using a polite status region. Routine refreshes do not repeat the message.
- Start new installations with cached public captions off. Verify every proxy and explicitly enable the option per store. Refresh layout, block, full-page and upstream caches on upgrade.

## 1.0.0-rc.6

- Avoid the initial lookup on a single configurable page when no published candidate can show a parent label. The regular refresh remains active. Keep the normal flow for preview and Insights.
- On eligible Hyvä pages, let the gallery paint before loading the label runtime. Early shopper input activates it immediately. Luma keeps its native selection events.
- Read variant data on demand, reuse the last exact combination and avoid measuring the heading for an empty result. Deploy the layout, templates and scripts together.

## 1.0.0-rc.5

- Review the decisions, competing labels and verified regular and final prices for an entire configurable family. Filter by SKU or outcome and follow authorized links to the campaigns.
- Apply twelve design presets, inspect narrow and wide samples, undo edits and reuse versioned store color pairs. Run schema upgrade to create the palette history table.
- Check draft labels on real product, category and search pages at two widths. Review available home page and carousel placements. Preview permissions, guest-only decisions and short-lived tickets apply.
- Choose 7, 14 or 30 days of net sales for bestseller and trend labels. Insert verified quantities, periods and store-local campaign end dates. Refresh the signal snapshot after upgrading.

## 1.0.0-rc.4

- Keep the public caption on a simple product when a separate campaign can only match different SKUs. Use the existing catalog read. Fall back to the private renderer for ambiguous targets, incomplete matches, quote placements and configurable products.
- Keep an empty price line when switching away from a labeled variant. Clear the previous offer immediately without moving purchase controls on every switch.
- Purge cached store pages and refresh browser assets during deployment.

## 1.0.0-rc.3

- Stop running checks during native bulk product attribute writes, product import deletions and category deletion. Keep existing live revisions unchanged until the next successful check.
- Retain the scheduled page refresh after a failed label purge on standard Magento Varnish connections. Retry through the regular maintenance job. Check every proxy and CDN in the target deployment.
- Rebuild Magento generated code and configuration when upgrading. The new interceptors must be active in Admin, cron and import processes.

## 1.0.0-rc.2

- Queue final approval and publication in a separate cron group. Admin returns a receipt, reports progress across up to four full comparisons and supports cancellation and recovery after leaving the page.
- **API change**. Publication now returns a job receipt in the encoded document. Poll the status route before assuming a revision went live. Retrying the same reviewed request returns the original receipt during retention.
- Recheck account status, permissions, scoped access, approval policy, review evidence, competing publications and the campaign revision before applying a change. Stop pending work on draft changes and interrupted scans on catalog edits.
- Install the new schema and run the actions group alongside the existing review group. See [background jobs](docs/ReviewJobs.md) for expiry, retries and upgrade checks.

## 1.0.0-rc.1

- Render eligible public text with a single batched catalog read on a page miss. Serve warm pages without a label request or renderer script. Use store, product and category identities for invalidation.
- Build a revision-specific, store-scoped SKU and category index, compile candidate sets once per batch and support Magento's alternate stock indexes for static facts.
- Keep unavailable listing cards consistent across single and mixed requests. Continue to check selected variants and purchase eligibility independently.
- Check store and theme readiness, inspect suppressed decisions and revalidate up to four saved review contexts before publication.
- Support mapped CSV migrations, reviewed design updates and opt-in immutable confirmation wording for eligible new orders.
- Add mixed catalog, stock, tax, currency, email, candidate and review regressions. Refresh both packages, rebuild the index and clear upstream page caches on upgrade. See the [installation guide](README.md).

## 0.1.0-beta.1

- Added 15 recipes, nested conditions, store-view copy, six design families and surface-specific settings.
- Added separate drafts and publications, scheduled activation, optional second review, history, rollback and campaign transfer.
- Added SKU diagnosis, before-and-after coverage, a one-use guest preview and cancellable background comparisons.
- Added shared Magento and Hyvä rendering, selection-aware decisions, batch GraphQL, REST management and operational commands.
- Added stock observations and expiring sales and rating evidence. The optional Insights companion runs separately.
- This prerelease requires store-specific acceptance. See [verification](docs/Verification.md) for current limits.
