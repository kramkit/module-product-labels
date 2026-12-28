# Storefront integration

## Placement

Catalog labels resolve against the active store, currency, shopper and selection. The page and cached product cards contain a placement marker with the product ID and surface. The response supplies the current public label text and design. Category and search results, catalog product widgets, related, upsell, cross-sell, wish list and compare use the native catalog image block. A product page has its own layout marker. Luma, Hyvä Default and Hyvä Default CSP use the same stylesheet and deferred renderer.

The renderer places labels near the configured name, price or image. Short, noninteractive captions can sit over the logical corner of a product image, with one accessible caption after the image link. Long and interactive labels use the card content column when needed to preserve the native image and its controls. Product page image placements sit at the gallery edge, outside its controls. Narrow image slots can use campaign short text. Backgrounds are opaque and foreground colors are adjusted when needed for 4.5:1 text contrast. Put essential qualifications in visible wording. The details control expands from the keyboard, pointer or touch, and Escape closes it when focused inside.

Luma listens to Magento’s native configurable and swatch updates. Hyvä uses its configurable selection events. An incomplete selection clears the previous label synchronously. After a price label has appeared on a configurable product, an option change can leave an empty, inaccessible spacer of up to 44 CSS pixels until the next label appears. It contains no offer or interactive control. The browser rejects late responses for changed or removed placements and requests a complete configuration only when it has a matching child. Related and upsell placements in Hyvä use the native slider type. Custom product cards and widgets need a supported native image role or a corresponding placement marker.

Cart placements resolve through the shopper’s current session quote. This adapter covers Luma and Hyvä PHP carts, the Luma mini-cart, the Hyvä drawer, the native Magento checkout summary and the default Hyvä Checkout item-options renderer. It submits quote line IDs and validates that each belongs to the active quote in the current store. Quote surfaces support informational catalog evidence. They cannot make savings or inventory claims based on quote totals, coupons, quantity tiers, reservations or payment details.

### Inventory and placement

When the store hides unavailable items, list, widget, related, upsell and cross-sell cards require a salable row in that website's stock index. This applies to a single card and to a mixed batch. Check the inventory index when a new product has no listing badge. Product details can still display general information about a visible item while it is unavailable. A savings or scarcity claim needs its own purchase and stock evidence. A selected child must belong to the displayed parent.

## Check draft fit

In **Preview and review**, select a store, guest audience and preview time. Enter one visible product SKU and clear the variant fields. Open **Check draft fit on real pages** and select **Check draft fit**. Allow the new tab. This uses the current draft without saving, issuing approval or publishing.

The report tests eligible placements at 390 and 1440 px. The product placement uses the product page. Listing checks use SKU search and an assigned category, or the category ID you enter. Widget checks look on the home page. For related or upsell checks, supply the ID of a host product that displays the chosen SKU. Cards outside the loaded results may require a separate manual check.

The report uses short-lived, single-use preview tickets in URL fragments and same-origin storefront frames. Open a fresh report if the 90-second tickets expire. Keep these URLs private. Retain the site's content security policy. If framing is blocked, the card is absent or the draft loses eligibility, resolve the incomplete checks separately.

Inspect warnings for clipping, crowding, covered image links and interference with prices or purchase controls. A pass describes only the observed geometry. Test real touch and keyboard interaction, zoom, dynamic galleries, longer translations and customer-specific offers separately.

## Cache and scheduling

### Public text

Cached public text starts disabled. Only enable **Render Public Text in Cached Pages** after checking tag purges, stale-page handling and recovery on every cache. Without this option the private renderer remains responsible for all decisions.

For a store with this option enabled, the layout renderer processes module-owned placement markers after block caching. It uses the shared engine and one catalog read for up to 120 distinct simple products. Price slots and short noninteractive image corners support static text. The public path requires timeless manual, collection or spotlight campaigns without audience limits, conditions, quote surfaces, details, images or links. It skips private catalog integrations and active Insights measurement. An ambiguous slot, configurable product, unsupported template or a need for live evidence keeps the private loader. Empty stores also skip the renderer.

In a mixed campaign store, an additional rule that targets only explicitly listed SKUs can be ruled out for this page. Every placement must have a known simple SKU outside those lists. The check reuses the current page data and examines up to 5,000 deferred SKU entries. An unresolved product, a matching SKU, broader targeting or a rule for the cart, drawer or checkout keeps the private loader. No deferred rule contributes copy to the cached result.

The standard stylesheet is included in the head through Magento's secure renderer. An oversized theme override or one referencing relative files uses the normal deployed CSS URL. On mixed lists a timeless, unfiltered, all-product price caption can reserve one line while the deferred batch is in flight. This space contains no customer information.

A public response carries the actual label and a `data-kramkit-static` marker. The full-page hit makes no label request. Existing browser documents retain that text until reloaded. Use a schedule for any time-limited claim. Publish, pause and reindex dispatch Magento cache invalidation for affected store IDs. The default cron group repeats the purge after a short delay to catch requests already in flight. Static decisions also depend on product and target category tags. Verify that every proxy honors Magento purge requests. A successful dispatch cannot establish that an external cache accepted a purge.

Do not cache private batch or preview responses. For grids that replace fragments without full navigation, disable cached text in the store view, clear page caches and verify newly inserted cards. Only enable it again after checking the replacement path.

### Configurable product startup

The first private lookup can wait on a page with one configurable product marker when the published candidate index shows that no label can be displayed for the unselected parent. The hint contains no prices, audience or campaign IDs. A preselected child still gets a lookup. The first ordinary refresh checks the latest campaigns even when no selection was made. Selection changes always clear the previous offer before requesting a replacement.

On these pages Hyvä waits up to 1.2 seconds before loading the renderer. Early pointer, keyboard, focus, selection and cart events start loading immediately. A URL fragment or an already selected native option also triggers loading. The ordinary 20-second refresh interval starts when the renderer runs. The original external script and recognized inline styles are retained in a template. The activation code uses Magento's secure renderer. An external stylesheet stays linked. The Admin check reads the template without executing its scripts. Exclude this template from third-party script rewriting. Luma keeps its regular deferred script. Preview, measurement, possible parent offers and pages with several markers keep the regular initialization path.

When multiple cards show the same configurable product, a selection event without a source card is resolved from each card's own controls. Switching between the narrow and wide product title keeps existing price details in place. Name labels move with the title. A study that measures title visibility refreshes its anchor.

A configurable product uses a polite status region for the selected option. It announces the visible label text or the removal of a previous label. It stays silent on routine refreshes. A label withheld by a study is excluded from the message. Check announcements with the assistive technology used on your storefront.

The label follows the theme's actual option controls. A link alone cannot establish a valid selection. When a theme initializes options on intersection, check the form after scrolling it into view. Confirm that the native price and selected options agree with the badge on a fresh visit, after reset and on a fast switch.

### Deferred decisions

Scheduled, contextual and interactive decisions use `POST productlabels/label/batch` from the active storefront origin. The response is private with `Cache-Control: private, no-store, max-age=0`. Magento derives scope and audience from the authenticated request. Posted IDs identify product selections or active quote items. A normal batch cannot override the audience, store, currency or evaluation time. The separate, single-use [Admin preview](Contract.md) request can retrieve only a precomputed guest snapshot. Missing or denied items return empty label lists. Deferred pages contain placement IDs and renderer configuration. The shared response excludes customer decisions and discount evidence.

The browser deduplicates identical placements and batches up to 120 rows per request. A visible tab refreshes approximately every 20 seconds or at an earlier known boundary. It removes labels at their exclusive validity deadline using the server’s evaluation time and a conservative transport allowance. A sleeping or backgrounded tab clears the previous decision and requests fresh evidence when it returns. An unavailable endpoint lets displayed decisions expire within 30 seconds of their original snapshot. This deferred strategy needs client-side JavaScript and adds an origin request to a warm catalog view.

## GraphQL catalog read

Use the standard Magento GraphQL store header and customer token when needed. The field is uncached. Each ordered row represents one requested placement, and a denied or missing selection has an empty `labels` list. The response contains no rule, revision, customer ID, quote data or diagnostic trace.

```graphql
query {
  kramkitProductLabels(
    requests: [
      {product: 42, surface: list}
      {product: 42, selected: 57, surface: product}
    ]
  ) {
    product
    selected
    surface
    labels {
      text
      short_text
      detail
      url
      image
      style
      color
      foreground
      position
      family
      end
    }
  }
}
```

Supported catalog surfaces are `list`, `product`, `widget`, `related`, `upsell`, `crosssell`, `wishlist` and `compare`. A batch accepts up to 120 rows. The `end` field is an exclusive Unix timestamp in seconds, with zero for an open end. Match the label request to the exact product and selection used by the storefront.
