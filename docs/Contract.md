# Campaign and API contract

## Campaign document

A positive integer identifies the local campaign. The stable external key in an export identifies it across imports. The draft, current published payload and history are separate. Times are UTC Unix seconds. Zero opens a boundary. Start is inclusive, end exclusive. An IANA time zone determines how the editor converts local input. Ambiguous local times require an explicit offset.

```json
{
  "name": "Winter markdowns",
  "recipe": "sale",
  "text": "{percent}% off",
  "short_text": "",
  "detail": "Included in the displayed price.",
  "url": "",
  "image": "",
  "family": "offer",
  "priority": 20,
  "style": "pill",
  "color": "#006347",
  "foreground": "#ffffff",
  "position": "price",
  "scale": 100,
  "border": -1,
  "radius": -1,
  "inset": 4,
  "overrides": {"product": {"style": "rectangle", "position": "name"}},
  "surfaces": ["list", "product"],
  "stores": [1, 2],
  "groups": [0],
  "start": 0,
  "end": 0,
  "timezone": "UTC",
  "all_products": false,
  "skus": ["PACK-01", "PACK-02"],
  "exclude": [],
  "categories": [],
  "minimum": 20,
  "threshold": 5,
  "signal_window": "default",
  "conditions": {"all": [{"field": "type", "op": "in", "value": ["simple", "configurable"]}]},
  "translations": {"2": {"text": "{percent}% de remise"}},
  "variant": "auto",
  "confirmed": false
}
```

For bestseller and trending campaigns, `signal_window` accepts the strings `"7"`, `"14"`, `"30"` and `"default"`. Omitting the field retains the default. See [Signals](Signals.md) for the counting rules, text variables and freshness limits.

Adapt store IDs, product SKUs and translations to your catalog. Unknown fields are rejected. Specify stores and surfaces explicitly. Group 0 means guests. An empty group array matches all groups. A SKU or category match is sufficient before checking additional conditions. Exclusions take precedence. Global targeting requires `all_products`. An exclusive pick requires `confirmed`, a specific selection and one store.

| Field | Choices |
| --- | --- |
| Recipe | `sale`, `amount`, `new`, `manual`, `low_stock`, `sold_out`, `back_in_stock`, `attribute`, `ending`, `collection`, `spotlight`, `exclusive`, `bestseller`, `trending`, `top_rated` |
| Variant | `auto`, `parent`, `selected` |
| Surface | `list`, `product`, `widget`, `related`, `upsell`, `crosssell`, `wishlist`, `compare`, `cart`, `minicart`, `checkout` |
| Style | `pill`, `rectangle`, `outline`, `ribbon`, `round`, `compact` |
| Position | `price`, `name`, `above`, `below`, `top-start`, `top-end`, `bottom-start`, `bottom-end` |
| Design | Six-digit hex colors. Integer scale 90–150%, border 0–6 px, radius 0–48 px, inset 0–32 px. A border or radius of −1 inherits the shape default. Only design fields can be overridden per surface. |
| Conditions | Nest `all`, `any` and `none` around predicates. An empty array means unconditional. Missing facts remain unknown through negation. |
| Predicate field | `sku`, `type`, `attribute_set`, `category`, `regular_price`, `final_price`, `discount_percent`, `discount_amount`, `stock_status`, `stock_qty` or an allowed `attribute:code` |
| Operator | `eq`, `neq`, `in`, `not_in`, `gt`, `gte`, `lt`, `lte`, `contains`, `exists`, `missing` where applicable to the field type |

## Management API

Use a Magento integration authorized for the operation. The base path is `/rest/{storeCode}/V1/kramkit/labels`. The response includes `id`, `version`, `status` and a JSON-encoded `document` string. The document contains the draft or the requested comparison. Read its contents before presenting changes for approval.

| Operation | Input | Permission |
| --- | --- | --- |
| GET `/{id}` | Current campaign | View |
| PUT `/0` | `version` 0 and the encoded campaign in `document` | Edit |
| PUT `/{id}` | Current `version` and complete encoded campaign | Edit |
| POST `/{id}/review` | Numeric `store`, `group`, string `surface` and optional Unix `time` | Diagnose |
| POST `/{id}/publish` | Current `version` and `token` from a qualifying review. Queues a job. | Publish |
| GET `/{id}/finalizations/{job}` | Read the submitting operator's receipt | Publish |
| POST `/{id}/finalizations/{job}/cancel` | Stop a pending action. Read the returned state in case completion already won. | Publish |
| POST `/{id}/pause` | Current `version` | Publish |

A returned token is tied to one saved campaign version, a reviewed context and a decision digest. To verify several reviewed contexts for one version, join one to four distinct tokens with a period in the publication request. Each must match a current, complete review of that version. Review tokens expire after 15 minutes. An edit or state transition invalidates prior tokens. Fresh approval and publishing each need a review. Use Admin for second-person approval, history and restoration. A review does not lock future product data. The storefront recomputes eligibility against current commercial evidence. The API and CLI run synchronous reviews. Large Admin comparisons use [background jobs](ReviewJobs.md).

### Publication receipts

Since 1.0.0-rc.2, successful submission means the action was accepted for background verification. The top-level status and version describe the campaign. Decode `document` to obtain the job fields. Keep the receipt private and use the same authenticated identity for subsequent requests. Bypass caching for management routes.

```json
{"job":"bf1c3216d6164ef983304ccfa273f573","operation":"publish","status":"queued","version":7,"result_version":null,"contexts":2,"checked":0,"scanned":0,"workload":4000,"attempts":0,"updated_at":"2026-12-27 10:15:00"}
```

Poll every few seconds with backoff while status is `queued` or `running`. Only `complete` confirms the write. Compare `result_version` to the current live revision and check the schedule before advertising it. A duplicate submission with the same actor, draft version and review token set returns its original receipt during retention. If the receipt is unavailable, inspect the campaign and history before starting a new review. See [worker outcomes](ReviewJobs.md) for recovery.

## Transfer and operations

Exports use schema 1 with a list under `campaigns`. Each item has `external_key` and `data`. Reapplying an identical document skips unchanged drafts. The key must have matching capitalization. A CSV targets existing keys. Assign moves the SKU into the inclusion list, exclude moves it to exclusions, and remove clears both explicit entries. Other rules such as category targeting can still include a removed SKU.

```csv
external_key,sku,operation
winter-2026,PACK-01,assign
winter-2026,PACK-02,exclude
winter-2026,PACK-03,remove
```

Check the dry run before applying. Keep exports and their matching media files outside web-accessible directories. Coverage CSV includes the evaluated SKU, change, decision, reason, winning campaign and price evidence where available. The CLI streams the complete comparison. Admin's download covers the visible, filtered page.

```sh
bin/magento kramkit:labels export --campaign=1 > campaigns.json
bin/magento kramkit:labels import --file=campaigns.json
bin/magento kramkit:labels import --file=campaigns.json --apply
bin/magento kramkit:labels review --campaign=1 --store=1 --group=0 --surface=product --sku=PACK-01
bin/magento kramkit:labels coverage --campaign=1 --store=1 --surface=list > coverage.csv
bin/magento kramkit:labels coverage --campaign=1 --store=1 --surface=list --reason=family > conflicts.csv
bin/magento kramkit:labels audit --store=1
bin/magento kramkit:labels inventory
bin/magento kramkit:labels reindex
```

The storefront contract and a GraphQL example are in [Storefront](Storefront.md). A signed-in operator can request a guest-only product page snapshot from Admin. A single-use 90-second token goes in the URL fragment, which the renderer removes immediately. A private POST redeems the token for that exact product and store. The preview contains presentation data only and skips the standard measurement hooks.
