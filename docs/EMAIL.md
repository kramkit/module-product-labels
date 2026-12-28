# Frozen product information in order confirmations

Product Labels can add plain-text product information to Magento's new-order confirmation email. Use it for care or handling instructions that belong with the purchased item. Magento captures the approved wording when it converts the quote into an order. The initial confirmation and resends use the same saved product names and wording, including after the campaign ends, is paused or changes revision.

## Configure a store view

1. Open **Stores → Configuration → Catalog → Product Labels** at the intended store view. Enable storefront labels and **Freeze Notes for New Orders** under **Order Confirmation Notes**.
2. Publish the informational campaign. Use the **Manual** recipe, the **Checkout** surface, a family such as `care`, and explicit SKUs. The published revision must include the purchasing store and, for a restricted campaign, the order's customer group.
3. In **Order Confirmation Note Rules**, enter the numeric store view ID, confirm that the wording is informational, and approve each exact published campaign ID and revision, SKU list, audience and literal text. Keep any marketing, price, availability and offer wording out of the transactional note. Deploy the same configuration independently for each store view and translate its wording as needed.

```json
{
  "store_id": 2,
  "confirmed_informational": true,
  "rules": [
    {
      "campaign_id": 17,
      "revision": 3,
      "audience": "all",
      "skus": ["CARE-COTTON-01"],
      "text": "Wash at 30°C with similar colours."
    }
  ]
}
```

Use `guest`, `registered` or `all` for the audience. Different rules can address guest and registered purchases for the same SKU. Each SKU can have one rule per audience. The rules accept up to 32 entries, up to 32 SKUs per entry and up to 240 characters of wording per entry. Enter plain text without markup, links or placeholders. Storefront label wording and styling are set separately. A new published revision needs an explicit update to the rule before notes can be captured for future orders.

## Capture and resend

Capture starts with newly placed orders. Eligible lines are visible simple or virtual items with the same exact SKU and product in the quote and order. The campaign must be in its scheduled window, use explicit SKU targeting without category or other conditions, and use a family other than `offer`. Magento's persisted customer group controls any campaign audience restriction. If eligibility is unclear or more than 24 notes would be needed, the confirmation uses its normal content. There is one note for each eligible SKU even if it appears in several lines.

Native guest and signed-in email templates use the `sales_email_order_items` layout handle. Keep that handle in custom templates that should display the notes. The option applies to order confirmation emails. Invoice, shipment and refund messages, orders imported without native quote conversion and composite products are outside its scope.

Disabling new notes stops capture. Previously saved orders keep their exact notes on resend. The saved copy lives with the order and is deleted with it. Capture or rendering failures leave Magento's order processing and base email available.

## Verify in an isolated store

- Use a local mail capture service and a test payment method. Confirm a new order with the option off sends the ordinary confirmation.
- Enable a valid note rule, place a test order containing the target SKU and an unrelated SKU, then inspect the confirmation. The target note appears once, with its literal text and normal item names, quantities, prices and totals.
- Republish the campaign, change the configured text and disable capture. Resend the original confirmation and verify the original wording. Place a fresh order to verify current eligibility. Repeat with asynchronous order email enabled and process the native email queue.
- Verify a purchase in another store and a purchase by a different configured audience do not receive the note. Check a guest and a signed-in order where both are eligible. Confirm the order and its email still succeed when an optional note cannot be captured.
