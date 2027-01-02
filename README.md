# KramKit Product Labels

## 1.0.0-rc.9 · Staging release

Campaign imports check the 2 MiB limit while reading the file and before processing the campaign data.

Test on a staging copy before production use. Use the normal Magento deployment process and clean the affected caches.

**1.0.0-rc.9 · Magento Open Source · Prerelease**

Product Labels shows short, verifiable messages beside catalog products. An operator can inspect the price, audience, selected option and competing campaign behind a decision before publishing. The module runs on Magento infrastructure and starts disabled. No external account is required.

[Merchant guide](#create-a-campaign) · [Campaign and API contract](docs/Contract.md) · [Storefront integration](docs/Storefront.md) · [Background reviews](docs/ReviewJobs.md) · [Sales and reviews](docs/Signals.md) · [Test procedures](docs/Verification.md) · [Import mapping](MIGRATION.md) · [Design plans](docs/Design.md) · [Order confirmations](docs/EMAIL.md) · [Release notes](CHANGELOG.md)


Install this prerelease on a disposable Magento store for compatibility and merchant acceptance.

## Install on a test store

Use the core package on its own for Luma or a supported Hyvä theme. The optional Insights package adds consented measurement. The distribution archives contain Composer modules with the manifest at the root. The commands below assume you extracted the core archive into an otherwise empty directory called `packages/product-labels` under the Magento root.

```sh
composer config --json repositories.kramkit-labels '{"type":"path","url":"packages/product-labels","options":{"symlink":false,"versions":{"kramkit/module-product-labels":"1.0.0-rc.9"}}}'
composer require kramkit/module-product-labels:1.0.0-rc.9
bin/magento module:enable KramKit_ProductLabels
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f en_US
bin/magento cache:clean
bin/magento setup:db:status
```

Use your normal maintenance window, backups and deployment process. Run Magento cron. Deploy any additional locales used by your store. Keep the package source directory for subsequent Composer installations. For a manual development installation, the equivalent directory is `app/code/KramKit/ProductLabels`. Use one installation method at a time.

The local reference environments were Magento Open Source 2.4.8-p5 with PHP 8.4 and 2.4.9 with PHP 8.5. Check [the verification scope](docs/Verification.md) before choosing a store. The package uses Magento Inventory Sales and Configuration APIs, GD for image decoding, internationalization and multibyte text. See [composer.json](composer.json) for the complete requirements.

### Upgrade an earlier build

For an upgrade from RC6, replace the extracted packages, update the local path repository versions and require the matching packages in one Composer transaction. If using Insights, run `composer require kramkit/module-product-labels:1.0.0-rc.9 kramkit/module-product-labels-insights:1.0.0-rc.9 --with-all-dependencies`. Repeat the Magento deployment steps above. Cached text now defaults to off. An explicit store, website or default setting is preserved. Verify every configured cache before opting in and clear previously cached pages even if you leave it off.

From RC5, deploy the updated module code, layout and templates together with the storefront JavaScript. Rebuild static assets in a clean deployment directory and invalidate layout, block, page and upstream caches. Check a parent offer, a selected variant offer and a reset on each theme. RC6 adds no schema change to RC5.

When upgrading from RC4, run `bin/magento setup:upgrade` to add the store palette table. Build Admin and storefront assets together in a clean deployment directory. Verify the deployed campaign CSS, Insights CSS when installed and storefront label script against the intended build. A successful incremental deployment can retain older files. After the first successful hourly `kramkit_labels_signals` job, verify the new sales windows before relying on their totals. Existing bestseller and trending campaigns retain their original windows.

When upgrading from RC2, deploy the new global interceptors to every worker. Regenerate dependency injection, clean the configuration cache and restart long-running queue consumers through the normal deployment process. Run the [verification checks](docs/Verification.md) before reopening traffic.

Back up the store database, configuration, package versions and label media together. Test restoration before applying the update. Install matching core and Insights versions, run schema upgrade, regenerate dependency injection and storefront assets, then use the following commands in a maintenance window.

```sh
bin/magento kramkit:labels reindex
bin/magento kramkit:labels audit --store=1
bin/magento cache:clean config layout block_html full_page
```

Repeat the audit for each store ID and purge third-party caches. Existing publications remain eligible for the full evaluator until the candidate index is rebuilt. Enable **Render Public Text in Cached Pages** only on standard layouts after verifying Magento tag invalidation and origin recovery on every cache. Disable it on pages that rely on custom asynchronous card injection or caches without a tag purge integration. Verify **Marketing → Product Labels Theme Readiness** on each store. Use the direct links if the browser cannot read a different storefront origin.

Before reopening traffic, request a previously warmed category URL and a fresh URL for the same category. Check the active revision, then pause and republish a test label on staging. Both URLs must change together. If only the fresh page changes, verify the store tag, proxy purge and cache namespace. During an upgrade an old page can outlive its tag index. Switch to a fresh, site-specific full-page cache namespace through the deployment process and repeat the test. Never flush a cache shared with other applications.

## Create a campaign

1. In **Stores → Configuration → Catalog → Product Labels → Campaigns**, enable storefront labels in the test store view. Refresh Magento and upstream page caches after changing this setting. Keep measurement disabled for the initial check.
2. Open **Marketing → Product Labels**. Choose **Show actual savings**. Enter a name, store views, guest or customer groups, a discounted SKU and **Product page**. Select a minimum saving of 20 and enter `{percent}% off`. A comparable regular price of 20.00 and final price of 15.00 should produce **25% off**.
3. Set the placement near the price. Choose a family, priority and design. A smaller priority number wins. Review the short copy at narrow widths. Keep important terms in the visible text. Save the draft.
4. Under **Preview and review**, set the store, group, surface and time. Enter a single SKU for diagnosis. Compare the regular and final prices, switch between live and draft, and check the winning campaign. For a guest preview on a real product page, enter one visible SKU and clear the parent and variant fields. Choose **Open guest product-page preview**. The new tab identifies the draft snapshot and expires within 90 seconds. Use **Return to live page** to reload the storefront.
5. Clear the SKU and option filters. Review the saved campaign across the website. Large scans run in the [background](docs/ReviewJobs.md). Inspect additions, replacements, removals and suppressed choices. Repeat for important audiences and surfaces. **Reviewed contexts** keeps the four latest comparisons. Selecting a previous snapshot lets you inspect its saved page. Run a fresh review to unlock approval or publication. Use **Show suppressed decisions** to locate competing labels across the whole report. Preview a future campaign inside its scheduled interval.
6. If approval is required, have a different operator choose **Approve**. Follow the [final check](docs/ReviewJobs.md) in the editor, refresh the campaign after approval and review the new revision. Choose **Publish** to queue verification. You can leave the page, reopen it to see progress or cancel pending work. The previous publication stays in place until the worker succeeds. The earliest included review expires 15 minutes after it was issued. Leave time for cron and the entire scan. A stale or expired check requires a new review.
7. Open the product and listing in a separate shopper session. Check the amount, variants, keyboard controls, expiration and the unaffected store. Deferred messages refresh on a short lease. Reload a page to refresh static messages. **Pause** removes a campaign from the active set. **Restore** copies an earlier revision into a draft. Review and publish to make it live.

The editor can recover local, unsaved form changes in the same tab session. Saving a draft leaves the current publication intact. A version conflict shows the current saved fields alongside your changes. List filters and the calendar help locate planned transitions. Select up to 25 published campaigns and choose **Review selected campaigns for pause** to see the affected store views. Confirm once. A changed revision cancels the whole operation. Use the product editor's campaign links to start with a specific SKU.

## Choose a recipe

| Recipe | Evidence or required action |
| --- | --- |
| Actual savings, amount saved | Comparable regular and final unit prices, public sale eligibility and a minimum percentage or displayed currency amount |
| Ending soon | A verified offer end within the configured number of hours |
| New | Magento new-from or new-to dates |
| Manual pick, new collection | Explicit selection by the merchant, with a campaign schedule for time-limited claims |
| Category spotlight | At least one directly assigned target category |
| Store exclusive | One store, a targeted selection and merchant confirmation |
| Attribute highlight | An allowed attribute condition |
| Low stock | Positive verified salable quantity at or below the threshold, with no backorders |
| Sold out | Verified unavailability. A product sold in fractions can remain available below one unit |
| Back in stock | Recorded transition from unavailable to available within the configured number of days |
| Bestseller, trending, top rated | Aggregate evidence, minimum samples and freshness checks described in [Signals](docs/Signals.md) |

Label text, short text, details and translations can use `{name}` and `{sku}` in the message fields. Price recipes also support `{percent}` and `{amount}`. Use `{end_date}` with a scheduled end. For bestseller and trending campaigns, choose a 7, 14 or 30-day window and use `{sales_count}` and `{period_days}` for verified retained units and window length. A missing required value suppresses the claim. Store-specific copy falls back field by field. Use the customer's language for the target store view. A text label remains mandatory with an image. Upload PNG, JPEG or WebP up to 2 MB and 2048 × 2048 pixels. Magento stores a re-encoded asset under `pub/media/kramkit/productlabels`. Use a store-relative path or an HTTPS link without credentials.

## Design, conflicts and diagnostics

Use [Design library and brand colors](docs/Design.md) to try twelve presets and save reusable color pairs by store. Inspect [the variant table](docs/Variants.md) to compare live and draft decisions for a configurable family. Run [Check draft fit](docs/Storefront.md#check-draft-fit) before publishing to test a guest SKU on the actual theme. With the optional Insights package, use **Marketing → Label Insights** to review eligible observations and schedule a product-page holdout.

Choose pill, rectangle, outline, ribbon, round or compact styling. **Brand styles and surface overrides** copies the design from a saved campaign, including colors, placement, scale, inset, border and corner radius. Each copy is a snapshot. Existing publications keep their appearance when the source changes. Use a [design plan](docs/Design.md) to update selected campaigns as reviewable drafts. A surface can inherit the campaign design or use a different saved snapshot. Inline tools show text contrast and an illustrative card. The storefront uses a contrasting foreground when needed.

A listing card can show one message. A product page can show two at distinct positions from distinct families. Identical visible messages compete even across families. Ties favor the lower campaign ID. Check **Decision reasons** for coverage, exclusions and direct category assignments above 60% density. This is a review warning. Check actual merchandising density on filtered pages, lazy lists and custom cards.

For a configurable product, inspect the parent and selected variant SKUs together. If public prices differ, a parent-level discount may be absent until a shopper completes a valid selection. Unavailable evidence suppresses the affected claim. Customer-specific pricing agreements and hidden prices prevent a generic savings claim. The optional Catalog Permissions and Customer-Specific Pricing modules must be tested with the intended policy and pricing configuration.

## Operations and recovery

- Assign separate view, edit, diagnose, asset, import, approve, publish, restore and configuration permissions to Admin roles. The optional operator restrictions map role IDs to allowed store IDs, for example `{"4":[1,2],"7":[]}`. Unlisted roles retain normal access. Restrict access to CLI execution separately.
- Export a JSON backup before a batch change. Validate JSON or CSV in **Transfer**, inspect the names and counts, then apply as drafts. Undoing the most recent session batch restores prior drafts and withdraws newly created drafts. A subsequent edit blocks undo. A withdrawn key can be imported again. Campaign JSON includes media paths. Copy the referenced assets separately.
- Run `bin/magento kramkit:labels audit --store=1` to check publication revision numbers. Run `bin/magento kramkit:labels reindex` to reconstruct published rows from the live revisions in a transaction. The rebuild lock prevents concurrent rebuilds. A failed transaction keeps the earlier rows. The storefront evaluates time boundaries on each uncached request even if cron is delayed.
- For an emergency shutdown, disable the storefront setting and refresh configuration, layout, block and page caches including upstream caches. Verify that the endpoint returns no labels. Disable Insights before disabling the core module. For a full rollback restore matching code, database, settings and media together. Keep the original database backup until restoration is verified.

Public, timeless text can render directly in HTML. Interactive, selected-option, scheduled and personalized messages need JavaScript. Price and stock offers are withheld on quote surfaces. Custom layouts, alternate stock configurations, payment pages, reverse proxies and shared login changes require store-specific checks. Merchant pilot approval is pending.
