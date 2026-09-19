# Emporiqa: AI Chatbot for Magento 2

The [Emporiqa](https://emporiqa.com) AI chatbot for Magento 2 (Open Source and Adobe Commerce) reads the question your search bar cannot: say a shopper types something like "waterproof, under $150, in stock in my size", and your search returns 200 results with none of them matching. Emporiqa is an online salesperson that closes sales in your store: shoppers describe what they need or upload a photo of something they like, it finds matching products from your catalog, handles objections like "too expensive" with alternatives instead of a discount, answers questions from your CMS pages, and walks shoppers to cart and checkout in 65+ languages. This module syncs your product catalog and CMS pages to Emporiqa, embeds the chat widget on your storefront, and exposes endpoints for in-chat cart operations and order tracking.

[![Emporiqa chat widget recommending wireless headphones from the store's catalog, with a product card showing price, stock, and an add-to-cart button](docs/images/product-search.jpg)](https://demo.emporiqa.com)

- **Integration overview**: [emporiqa.com/integrations/magento/](https://emporiqa.com/integrations/magento/)
- **Full documentation**: [emporiqa.com/docs/magento/](https://emporiqa.com/docs/magento/) (architecture, webhook payload reference, CLI commands, sync sessions, plugin and DI customization, troubleshooting)
- **Features**: [emporiqa.com/features/](https://emporiqa.com/features/) · **FAQ**: [emporiqa.com/faq/](https://emporiqa.com/faq/) · **Pricing**: [emporiqa.com/pricing/](https://emporiqa.com/pricing/)
- **Live demo**: [demo.emporiqa.com](https://demo.emporiqa.com) and unedited conversations, refusals left in, at [emporiqa.com/proof/](https://emporiqa.com/proof/). That demo sells electronics, and the behavior is the same on any catalog.

## Requirements

- Magento 2.4.4+ (Open Source or Adobe Commerce)
- PHP 8.1+
- Magento's MySQL message queue (the default `db` connection) with cron or running queue consumers. The Emporiqa topics must stay on `db` even if other topics use RabbitMQ
- An [Emporiqa account](https://emporiqa.com/platform/create-store/). Sign up with no card; $25 of signup credit (~100 free conversations) auto-applied

## Installation

### Via the Adobe Commerce Marketplace (recommended)

1. Get the module from the [Adobe Commerce Marketplace](https://commercemarketplace.adobe.com/emporiqa-module-chat-assistant.html). The module itself is free; Adobe still puts free extensions through a $0.00 checkout so the listing is attached to your account.
2. Make sure your [marketplace access keys](https://experienceleague.adobe.com/docs/commerce-operations/installation-guide/prerequisites/authentication-keys.html) are configured in `auth.json`.
3. Install and enable:

```bash
composer require emporiqa/module-chat-assistant
bin/magento module:enable Emporiqa_ChatAssistant
bin/magento setup:upgrade
bin/magento cache:flush
```

### Manual installation

Download from the [Adobe Commerce Marketplace](https://commercemarketplace.adobe.com/emporiqa-module-chat-assistant.html), extract to `app/code/Emporiqa/ChatAssistant/`, then run the same three `bin/magento` commands above.

### Connect and sync

1. Click **Emporiqa** in the admin sidebar. The **Sync Dashboard** opens with a Welcome card asking for two settings: **Store views to sync** (the widget appears on the views you pick, each in its own language) and **Brand attribute** (the product attribute holding the brand or manufacturer, used for "a Bosch dishwasher" style queries; leave on **None** if your catalog has no brand concept).
2. Click **Connect to Emporiqa**. A new tab opens on emporiqa.com. Create a free account (no card required, $25 of signup credit) or sign in if you already have one, then pick the store you want to connect. You land back in Magento with your Store ID and Connection Secret already saved.
3. On the Sync Dashboard, click **Send my catalog**. Products and CMS pages flow through in the background with live progress; the widget appears on your enabled store views when the first product arrives.

**Prefer to paste credentials yourself?** Open **Stores > Configuration > Emporiqa > Chat Assistant** and expand **Manual credentials (advanced)**. Paste a **Store ID** and **Connection Secret** from your Emporiqa dashboard under **Settings > Integration > Integration overview**. Use this path when the one-click handshake cannot finish (corporate proxy, no outbound HTTPS from the admin, or restoring a backup). Both flows reach the same place.

For order tracking, copy the **Order Tracking URL** shown on the configuration page and paste it into your Emporiqa dashboard under **Settings > Integration > Order tracking** (the URL is also auto-derived by one-click connect on most setups).

## Configuration

All settings live at **Stores > Configuration > Emporiqa > Chat Assistant**. The Sync Dashboard at **Emporiqa > Sync Dashboard** is for triggering full syncs and testing the connection.

| Setting | Description | Default |
|---------|-------------|---------|
| Store ID | Your Emporiqa store identifier (filled automatically by one-click connect) | (none) |
| Connection Secret | HMAC-SHA256 signing key, stored encrypted (filled automatically by one-click connect) | (none) |
| Enabled Store Views | Store views to sync and show the widget on | Every active store view |
| Brand Attribute | Product attribute holding the brand or manufacturer. Leave empty only if your catalog has no brand concept | (none) |
| Order Tracking URL | Read-only endpoint to paste into your Emporiqa dashboard | auto-generated |
| Sync Products | Real-time product sync | On |
| Sync CMS Pages | Real-time CMS page sync | On |
| Catch Changes from Imports | Every 5 minutes, also send products whose `updated_at` changed. Turn on if products change through imports, ERP or PIM integrations, or direct database writes, which skip Magento's save events | Off |
| Batch Size | Events per webhook request (max 500) | 50 |

The module is active whenever Store ID and Connection Secret are both set. There is no separate Enabled toggle. To pause it without uninstalling, clear the Store ID or run `bin/magento module:disable Emporiqa_ChatAssistant`. Order tracking and in-chat cart operations are always enabled, and order tracking always verifies the customer's billing email. No configuration needed.

For a staging Emporiqa environment, set `system/default/emporiqa/advanced/base_url` in `app/etc/env.php`. The admin-facing field was removed in v1.1.1; the env override is still honored.

## AI disclosure

The chat's default greeting tells the shopper it is the store's AI assistant, in every language the chat speaks. A custom greeting must keep that disclosure; one that drops it is refused when you save it. Section 8.6 of the [Emporiqa Terms](https://emporiqa.com/terms-of-service/) treats removing the disclosure, including through custom CSS or custom code, as a breach.

## Lightweight availability events

When **only** a product's stock quantity or in-stock status changes (admin inventory grid, REST or MSI source-item save, CSV import, credit-memo "return to stock", or an order checkout, cancel, or shipment), the module emits a compact `product.availability` event instead of rebuilding the whole product:

```json
{
  "identification_number": "product-123",
  "sku": "PROD-123",
  "availability_statuses": {"base": "out_of_stock"},
  "stock_quantities": {"base": 0}
}
```

It uses the same channel keys and status values as the full product event, so it overwrites exactly those fields and nothing else, skipping the cost of reformatting names, descriptions, prices, categories, and images on every stock tick. A full content edit still sends the complete `product.updated` event, and when a product is saved fully in the same request its redundant availability event is suppressed.

## Keeping your catalog in sync

Product and page saves put the changed IDs on the `emporiqa.sync.live` queue; the queue consumer loads, formats and sends them, so a save or a bulk import is not slowed down by formatting. Deletions, stock-only updates and order events go through `emporiqa.webhook.send`. All of this needs Magento cron with `cron_consumers_runner` enabled (the default). If `cron_consumers_runner/consumers` in `app/etc/env.php` lists consumers explicitly (common on Adobe Commerce Cloud), add `emporiqa.sync.full.consumer`, `emporiqa.sync.live.consumer`, `emporiqa.webhook.consumer` and `emporiqa.stock.sync.consumer`. If the queues stop moving, the Sync Dashboard shows a yellow banner.

Nothing is dropped when Emporiqa is briefly unavailable. When Emporiqa asks the store to slow down (HTTP 429, or 503 with `Retry-After`), the consumer waits as long as it is asked and then continues. Server and network errors are retried with growing back-off, up to 6 attempts. Only permanent failures (bad credentials, an unknown store, an event Emporiqa rejects as invalid) are given up on. Those stay in `queue_message_status` as errors, the Sync Dashboard counts them, and the reason is logged in `var/log/system.log`.

**Turn on Catch Changes from Imports** (Stores > Configuration > Emporiqa > Chat Assistant > Advanced) if products change through native import, ERP or PIM connectors, or anything else that writes to the database directly.

**Re-run a full sync when:**

- You **add a store view** in a new language or currency. Existing products will not carry the new translations or price entries until they are re-sent
- You **rename, move, or delete a category**. Category paths ride along in every assigned product's payload, and category-level events do not re-emit the affected products
- You **change tax rates or tax rules** that affect displayed prices. The `price_incl_tax` and `price_excl_tax` fields need refreshing on existing products
- You **add or modify catalog price rules** that change `current_price` across a range of products
- You **change the brand attribute mapping** under Stores > Configuration > Emporiqa > Chat Assistant
- The Sync Dashboard reports **failed messages**

As a safety net, run a full sync once a week to catch any drift.

## Full sync

A full sync lists every enabled, visible product (or active CMS page), opens a sync session with Emporiqa, and queues the IDs on `emporiqa.sync.full` in chunks of 50 products (25 pages), followed by one finish message. Queue consumers format and send the chunks. When every chunk has been delivered, the finish message closes the session and Emporiqa removes the items it did not see. If any chunk failed, the session is **not** closed and nothing is removed.

- **Sync Dashboard**: click **Sync Products** or **Sync Pages**. Progress survives a page reload, and **Cancel** stops the run. While the page is open it also sends chunks itself, so a sync moves even where the consumers are not running.
- **CLI**: `bin/magento emporiqa:sync:products` queues the sync and then sends chunks from the same process until it ends. Running consumers help in parallel, and Ctrl+C only stops watching. Other options:
  - `--async` queues the sync and exits, leaving the work to the consumers
  - `--status` shows the progress of the current or last run
  - `--cancel` cancels a running sync
  - `--dry-run` formats everything without sending

  `emporiqa:sync:pages` takes the same options, and `emporiqa:sync:all` runs both.
- **One sync per entity at a time.** After a cancelled or failed run, Emporiqa accepts a new sync once the old session has been idle for an hour.
- **Time limit.** A run must finish within 23 hours (Emporiqa drops sessions after 24). A chunk whose consumer died is re-queued after 30 minutes, and a cron watchdog restarts a stalled finish step.

### Large catalogs

A catalog of a few hundred thousand products takes several hours to ingest, more with each extra language. To keep the store side from being the bottleneck, run more than one full-sync consumer. In `app/etc/env.php`:

```php
'cron_consumers_runner' => [
    'cron_run' => true,
    'max_messages' => 10000,
    'multiple_processes' => [
        'emporiqa.sync.full.consumer' => 4,
        'emporiqa.sync.live.consumer' => 2,
    ],
],
```

Progress is read from the MySQL queue tables (`queue_message`, `queue_message_status`). Keep `emporiqa.sync.full` on the `db` connection. If it is overridden to another broker in `env.php`, the sync refuses to start rather than finalize a session it cannot verify.

## Product payload fields

Beyond the fields shown in the [webhook payload reference](https://emporiqa.com/docs/magento/), the full product and variation payload carries these merchandising and pricing fields (none of them present on the lightweight `product.availability` event):

| Field | Type | Description |
|-------|------|-------------|
| `max_order_quantities` | `{channel: int\|null}` | Per-channel maximum quantity the assistant will add to the cart. Read from the stock item's native **Maximum Qty Allowed in Shopping Cart** (`max_sale_qty`). `null` means no limit |
| `available_for_order` | boolean | `true` when the product is enabled **and** visible (visibility is not "Not Visible Individually"). A product hidden from catalog and search is flagged not-orderable, so the chat can describe it but will not add it to the cart |
| `condition` | string \| null | `"new"`, `"used"`, or `"refurbished"`, read from an optional `condition` product attribute if the merchant has one. Magento has no core condition concept, so this is `null` when the attribute is absent |
| `is_virtual` | boolean | `true` for virtual and downloadable product types (digital goods with no shipping) |

### B2B pricing and public-catalog scope

The chat assistant talks to public shoppers (the guest customer group), so sync exposes **only public catalog data**, formatted the way each store view's product page shows it: store views where the product is disabled are left out (status is website-scoped), and descriptions go through the same rendering as the product page, so `{{widget}}`, `{{block}}` and `{{media}}` directives and Page Builder content arrive rendered. CMS pages are rendered the same way as the storefront renders them, blocks and widgets included.

- **Base prices** (`current_price`, `regular_price`) are the storefront guest prices for the emulated store view. Adobe Commerce B2B customer-specific pricing stays behind login.
- **Tier prices** are filtered on two dimensions before they leave Magento. First, **customer group**: only tiers configured for all customer groups (Magento's `CUST_GROUP_ALL = 32000`, the public tier) are included, so wholesale, VIP, and any other group-bound tier is dropped. Second, **website scope**: only tiers scoped to the emulated store's website (or marked "All Websites", `website_id = 0`) are included, so tiers belonging to another website in a multi-website install are dropped.

**Prices shown only after login.** If the store hides prices from guests (a "hide price" or "call for price" extension, Adobe Commerce category permissions, or prices that only exist in an ERP), Magento still has a guest price for most of those products, and the sync sends it. Remove it with a plugin on `ProductFormatter::format()` in your own module (declared in the global `etc/di.xml`, because the sync runs from cron and the CLI). `format()` returns a list of events that includes a configurable product's `variation-{id}` events:

```php
public function afterFormat(\Emporiqa\ChatAssistant\Model\ProductFormatter $subject, array $events): array
{
    foreach ($events as &$event) {
        if ($this->isPriceHidden($event['data']['identification_number'])) {
            foreach (array_keys($event['data']['prices'] ?? []) as $channel) {
                $event['data']['prices'][$channel] = [];
            }
        }
    }
    unset($event);

    return $events;
}
```

Shared Catalogs are not auto-detected. If you use Adobe Commerce B2B Shared Catalogs to gate product visibility per customer group, the sync collection still uses the default catalog. Products that should stay out of the public catalog must be set to **Not Visible Individually** (or unassigned from the public website) so the visibility filter skips them (`'visibility' => ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]`).

## Cart operations API

The chat widget's `EmporiqaCartHandler` calls these REST endpoints automatically. They are also available to custom frontend code.

| Route | Method | Description |
|-------|--------|-------------|
| `/rest/V1/emporiqa/cart` | GET | Get current cart |
| `/rest/V1/emporiqa/cart/add` | POST | Add items to cart |
| `/rest/V1/emporiqa/cart/update` | POST | Update item quantity |
| `/rest/V1/emporiqa/cart/remove` | POST | Remove item from cart |
| `/rest/V1/emporiqa/cart/clear` | POST | Clear cart |
| `/rest/V1/emporiqa/cart/checkout-url` | GET | Get checkout URL |

All endpoints use same-origin session cookies for identity. No API tokens needed.

The POST (mutation) endpoints are CSRF-protected with a double-submit token: send `Content-Type: application/json` and an `X-Emporiqa-Form-Key` header whose value matches the request's `form_key` cookie. The widget's cart handler does this for you, and because only same-origin code can read the cookie, cross-origin pages cannot forge cart mutations.

```json
POST /rest/V1/emporiqa/cart/add
Content-Type: application/json
X-Emporiqa-Form-Key: <value of the form_key cookie>

{"items": [{"variation_id": "42", "quantity": 2}]}
```

`update` takes `{"variation_id": "42", "quantity": 3}` and `remove` takes `{"variation_id": "42"}`. Every endpoint answers with `success`, a `cart` object holding `items`, `item_count`, `total` and `currency`, and a `checkoutUrl`. Each item carries `product_id`, `variation_id`, `name`, `quantity`, `unit_price`, `image_url`, and `product_url`.

## Order tracking API

`POST /rest/V1/emporiqa/order/tracking`. Emporiqa signs the request body with HMAC-SHA256 using your connection secret and sends it in the `X-Emporiqa-Signature` header. Requests older than 5 minutes are rejected. Email verification is always required: the customer's email must match the order's billing email, and a mismatch returns 404 so the endpoint never leaks whether an order exists.

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `order_identifier` | string | Yes | The order ID or increment ID |
| `timestamp` | integer | Yes | Unix timestamp of the request |
| `user_id` | string | No | Customer ID, when the shopper is identified |
| `verification_fields` | object | No | For example `{"email": "john@example.com"}` |

## Widget

The widget is embedded automatically on all frontend pages for enabled store views. It loads two plain scripts: `emporiqa-widget-loader.js`, which reads the signed user token from the customer-data section (refreshed on login and logout) and injects the embed script, and `emporiqa-cart.js`, which provides `window.EmporiqaCartHandler`. The page gets no inline JavaScript; the configuration travels in a `data-emporiqa-config` attribute, which keeps the widget compatible with a strict Content Security Policy.

**Themes:** works on Luma-based themes and on **Hyvä**. On Luma it reads the customer section through RequireJS (`Magento_Customer/js/customer-data`); on Hyvä, which has no RequireJS, it reads the same section from the `private-content-loaded` event, and refreshes the mini cart after an in-chat cart change by dispatching `reload-customer-section-data`. No Hyvä compatibility module is needed.

Parameters are set for you:

| Parameter | Source |
|-----------|--------|
| `store_id` | Configuration |
| `language` | Current store view language mapping |
| `currency` | Current store currency |
| `channel` | Magento website code (always sent) |
| `user_id` | Signed token for logged-in customers, via the customer-data section |

## Pricing

The module is free. Emporiqa is pay-as-you-go: $0/month base + $0.25/conversation. New accounts get $25 of signup credit (about 100 conversations on us), no card required at signup. After the credit, the monthly cap defaults to $59 and is customer-adjustable from the billing dashboard. Enterprise option for catalogs over 100,000 products. Full pricing at [emporiqa.com/pricing/](https://emporiqa.com/pricing/).

Emporiqa also works with WooCommerce, PrestaShop, Drupal Commerce, Sylius, and Shopware 6, and with any store through the webhook API. One account and dashboard runs across all of them.

## Support

Email support@emporiqa.com, or start from the [Magento documentation](https://emporiqa.com/docs/magento/).

## License

MIT. See [LICENSE](LICENSE.txt) for details.
