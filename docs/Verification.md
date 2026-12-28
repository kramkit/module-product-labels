# Release verification and deployment checks

This build targets Magento Open Source. Test each exact storefront, patch level and stock configuration before advertising compatibility.

| Reference environment | Evidence |
| --- | --- |
| 2.4.8-p5, PHP 8.4.18 | Local Composer installation of both modules without Hyvä dependencies, schema upgrade and status, dependency injection compilation, Luma and Admin en_US static deployment, synthetic catalog and background review |
| 2.4.9, PHP 8.5.3 | Local Composer installation and upgrade from the development copy, production mode, dependency injection compilation, en_US deployment, campaign, pricing, inventory, transfer, permission, selection, API and browser checks |
| Luma, Hyvä Default 1.5.7, Hyvä Default CSP 1.5.7 on 2.4.9 | Chrome at 390 and 1440 CSS pixels. Search and product details, keyboard disclosure, selected variant and reset. Mobile add and remove in the native cart. The category performance fixture uses the same first 36 simple products across all three themes. |
| Optional integrations | Scoped checks with Catalog Permissions and Customer-Specific Pricing enabled. Insights starts disabled. Consent, withdrawal, deduplication and native cart attribution were checked separately. |

## Verify configurable startup

1. On a single configurable page, publish only an offer that requires an exact selection. Keep measurement off and cached rendering enabled. Open the page as a new shopper and inspect network activity before the first 20-second refresh. An empty selection should not start a label batch. On Hyvä confirm the runtime activates after loading and also when interacting immediately.
2. Select an eligible combination and then an excluded one. Check the amount, clear a required option, switch back rapidly and resize the viewport. The previous saving must disappear at once. Repeat with a native preselection link after the theme has applied the selection. Verify a drawer and another product placement separately.
3. Publish a parent offer and reload the original URL. It must be evaluated in the initial batch. Repeat with a preview and with consented measurement enabled. Inspect the browser console for blocked scripts, including any theme that rewrites inline content or moves templates.
4. Compare the same gallery image, currency and theme at 390 and 1440 CSS pixels with the module off and on. Alternate run order, separate HTTP and browser measurements, and retain raw LCP element timings, CLS, interaction samples and request counts. Use matched field traffic for release acceptance.
5. On Hyvä, open Details with the keyboard. Change from desktop to narrow width. Check that the price disclosure stays open and focused, and any name label follows the visible title. Repeat with two cards of the same product and change the first card before the second one enters the viewport. Neither card may inherit the other selection.
6. Check a clean store with cached captions off. Load a guest product and inspect the shared HTML for claims. Verify the private response. Enable cached text only after completing the purge drill below, then repeat on a cold and warm URL.

## Check the background publication upgrade

Stop workers on the old build during the deployment. Upgrade the schema, rebuild generated code and deploy Admin assets. Ensure the cron groups `kramkit_label_reviews` and `kramkit_label_actions` run on the new code. Perform the [queue checks](ReviewJobs.md) including cancellation and role withdrawal. Verify REST integrations read the [receipt](Contract.md) before expecting the new revision.

Use two distinct active Admin IDs for the finalization fixture. Replace 1 and 29 with a publisher and approver for store 1. Start with no actionable jobs, a small catalog and the second-person requirement disabled. On the separate mixed fixture, append `--finalize --admin=1` to the mixed benchmark, using a publisher for all four stores. The benchmark reports submission and full verification separately and rolls back the fixture. Run only against an isolated database.

## Repeat the tests

Use an isolated Magento database, a local mail sink, dedicated search indexes and no external checkout credentials. Ensure the test store is enabled. Run the PHP and JavaScript unit suites in the module directory. Point the PHPUnit executable to the Magento development installation.

```sh
vendor/bin/phpunit --bootstrap Test/Unit/bootstrap.php --do-not-cache-result Test/Unit
node --test Test/Js/*.js
```

From the isolated Magento root set `MODULE` to the installed module directory. The integration checks roll back their SQL changes. Sequence counters and application caches can still change. Never run the disposable fixtures on a shared or production environment.

```sh
MODULE=vendor/kramkit/module-product-labels
php -d memory_limit=1G "$MODULE/Test/Integration/finalization.php" --disposable 1 29
php -d memory_limit=1G "$MODULE/Test/Integration/lifecycle.php" --disposable TEST-SIMPLE 1
php -d memory_limit=1G "$MODULE/Test/Integration/signals.php" --disposable TEST-FIRST TEST-SECOND
php -d memory_limit=1G "$MODULE/Test/Integration/commercial.php" --disposable 1 4
php -d memory_limit=1G "$MODULE/Test/Integration/email.php" --disposable 1 2
php -d memory_limit=1G "$MODULE/Test/Integration/variants.php" --disposable 1 2
php -d memory_limit=1G "$MODULE/Test/Integration/isolation.php" --disposable TEST-DISCOUNT 1
```

- Lifecycle needs a visible, salable simple product, guest access, single-publisher mode and a free priority range near −90000. It covers review scope, publishing, restoration, stale versions, schedules, bulk pause and reversible imports.
- Signals needs two simple products assigned to the store, standard Default Stock, the default source, reviews and a usable category. Run it before introducing any conflicting merchandising rules.
- Commercial checks require a Default Stock website and an additional website with a different indexed stock, an active nondefault currency with a conversion rate, customer groups 1 and 2, and the standard inventory and tax modules.
- The email fixture renders guest and registered confirmation templates in memory. It uses an isolated transaction with shared sales and catalog storage, without sending mail.
- Variants requires two store views on separate websites, guest access and standard product storage. It generates 250 configurable families and 5,000 children. It checks a scheduled rule on one website and the exclusion of the second website.
- Isolation requires the two optional permission and pricing modules enabled, an empty customer table, no active label campaigns, no permission rules, group 1, and a visible discounted SKU. Check both store flags before testing. Customer-Specific Pricing starts with `kramkit_customer_pricing/general/enabled` off. Enable this flag and `catalog/kramkit_catalogpermissions/enabled` in the disposable store. The fixture injects shopper contexts into Magento services and exercises the real policy and agreement stores. It does not sign into customer browsers.
- On a **separate empty, unprefixed installation** use `php -d memory_limit=1G "$MODULE/Test/Performance/catalog.php" --disposable-empty-catalog --queue`. It creates 100,000 synthetic simple products, 100 campaigns and one million category memberships. Include `--review` to also time a synchronous comparison. The two SQL reads in the static path are publication and fact retrieval. HTTP bootstrap, remote caching and browser rendering are outside that counter.

Run `php -d memory_limit=1G "$MODULE/Test/Performance/mixed.php" --disposable 1,5,4,6 --queue` on a separate disposable installation with a small catalog, an empty review queue, four active store views, two websites, two indexed stocks, two current currencies and the default customer groups. Supply two store IDs for each website. The workload adds 100,000 products, including configurable families, 100 campaigns and one million product-category memberships to a rollback-only transaction. Allow room for transaction logs and rollback. Record the exact machine, Magento mode and existing catalog size alongside the output.

## Acceptance checklist

On an isolated Varnish setup, warm a public static label. Retain the guest's Magento variation cookie if issued and confirm a cache hit on the same URL before testing. Make one purge target unavailable. Pause the campaign. After 15 seconds, run the normal maintenance job and confirm the affected store stays in `kramkit_label_page_refresh`. Repeat with an HTTP error from one target. Restore every target, run the sweep again and confirm the row clears and the same public URL loses the label. Magento must be configured for the Varnish cache application with the standard cache invalidation module. A successful socket response does not establish that an upstream CDN or custom adapter removed content. Keep static rendering off where purge behavior cannot be verified.

1. Warm a guest product page. Publish, pause, restore and expire one campaign. Verify exact inclusivity at start, exclusivity at end, a clean public document and private label responses. Reopen a background tab and change variants quickly. Reject a child from another parent.
2. Inspect a sponsored card and a product page at phone and desktop widths. Tab to Details, toggle with Enter, close with Escape, verify the image link name, zoom, price, native sale messaging, controls, swatches and cart submission. Test narrow containers, RTL copy, long translations, screen readers and forced colors on each target theme.
3. Check every enabled surface in that store, including slider clones, AJAX results, wish list, compare and the quote surfaces in use. Confirm purchase restrictions, customer-specific pricing, tax, currency, salable stock and alternative stocks against native totals.
4. Rehearse the [background worker checks](ReviewJobs.md). Run the nightly operations and emergency disable procedures. Restore a matched database and media backup in staging. Verify misses, warmed cache hits, upstream grace and purge behavior with the intended reverse proxy and CDN.
5. Complete a merchant acceptance cycle with real catalog operators and a shopper usability test. Record time to first correct label, missed restrictions, help needed and rollback success. A synthetic fixture or automated browser pass cannot establish user comprehension or production readiness.
