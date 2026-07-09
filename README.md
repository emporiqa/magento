# Emporiqa Chat Assistant for Magento 2

A shopper types "warm jacket under 100, waterproof" into your store. Your search returns 200 jackets sorted by relevance. None of them match what the shopper asked for.

The [Emporiqa](https://emporiqa.com?utm_source=github&utm_medium=readme&utm_campaign=magento_module) AI chatbot for Magento 2 (Open Source and Adobe Commerce) is an online salesperson that closes sales in your Magento store. The module syncs your product catalog and CMS pages to Emporiqa, embeds the chat widget on your storefront, and exposes endpoints for in-chat cart operations and order tracking.

The chatbot acts like an online salesperson. Shoppers describe what they need (or upload a photo of something they like), it finds matching products from your catalog, handles objections (suggests alternatives instead of a discount when something is too expensive), answers questions from your CMS pages, compares items, and walks them to cart and checkout in 65+ languages.

**Setup is one click.** Install the module, click **Connect to Emporiqa** under Stores > Configuration > Emporiqa, sign in (or sign up free), and your Store ID and Connection Secret are saved for you. Then open the Dashboard and send your catalog.

[![Emporiqa chat widget recommending wireless headphones from the store's catalog, with a product card showing price, stock, and an add-to-cart button](docs/images/product-search.jpg)](https://demo.emporiqa.com)

> **[Integration overview](https://emporiqa.com/integrations/magento/)** · **[Full Documentation](https://emporiqa.com/docs/magento/)** · **[Live Demo](https://demo.emporiqa.com)** · **[Pricing](https://emporiqa.com/pricing/)**

## Features

- **Closes Sales**: Handles objections like "too expensive" by suggesting alternatives from your catalog, instead of giving up
- **Visual Search**: Shoppers upload a photo in the widget; the chatbot matches it against your synced Magento catalog (no extra config required)
- **Brand-Safe Answers**: Every reply comes from your synced products and CMS pages, never from training data. Low-confidence questions hand off to your team
- **Chat Widget**: Embeds the Emporiqa chat widget on all enabled store views
- **Product Sync**: Real-time webhook sync of catalog products (simple, configurable plus variations, grouped, bundle, virtual, downloadable)
- **Page Sync**: Synchronization of CMS pages with per-store-view content
- **In-Chat Cart**: Add, update, and remove cart items via REST API. Proceed to checkout from the chat widget
- **Order Tracking**: Built-in order lookup with HMAC signature verification and email validation
- **Multi-language**: Per-store-view language mapping with consolidated multilingual webhook events
- **Multi-channel**: Automatic channel derivation from Magento website code
- **Conversion Tracking**: Order completion events for chat-attributed revenue reporting
- **Bounded background delivery**: Product, page, stock, and order events are pushed to Magento's MessageQueue from observers, then sent to Emporiqa by a background consumer. Merchant requests (save product, place order) never wait on outbound HTTP
- **Admin Sync UI**: Trigger full sync from admin panel with progress tracking
- **CLI Commands**: Full sync, page sync, product sync, and connection test commands
- **MSI Support**: Salable quantity via Multi-Source Inventory with automatic fallback to legacy stock

## Requirements

- Magento 2.4.4+ (Open Source or Adobe Commerce)
- PHP 8.1+
- An [Emporiqa account](https://emporiqa.com/platform/create-store/) (no card required at signup; $25 of signup credit, around 100 free conversations)

## Installation

### Via Adobe Commerce Marketplace (recommended)

1. Purchase or get the module from the [Adobe Commerce Marketplace](https://commercemarketplace.adobe.com/emporiqa-module-chat-assistant.html)
2. Make sure your [marketplace access keys](https://experienceleague.adobe.com/docs/commerce-operations/installation-guide/prerequisites/authentication-keys.html) are configured in `auth.json`
3. Install and enable:

```bash
composer require emporiqa/module-chat-assistant
bin/magento module:enable Emporiqa_ChatAssistant
bin/magento setup:upgrade
bin/magento cache:flush
```

### Manual Installation

1. Download from the [Adobe Commerce Marketplace](https://commercemarketplace.adobe.com/emporiqa-module-chat-assistant.html) and extract to `app/code/Emporiqa/ChatAssistant/`
2. Enable and install:

```bash
bin/magento module:enable Emporiqa_ChatAssistant
bin/magento setup:upgrade
bin/magento cache:flush
```

## Quick Start

Three steps. Most stores are live in a few minutes.

### 1. Connect

Click **Emporiqa** in the admin sidebar. The **Dashboard** opens with a Welcome card that asks for two settings:

- **Store views to sync**: the chat widget will appear on the views you pick, each in its own language.
- **Brand attribute**: the product attribute that holds the brand or manufacturer (used for "a Bosch dishwasher" style queries). Leave on **None** if your catalog has no brand concept.

Pick them and click **Connect to Emporiqa**. You will be redirected to emporiqa.com, asked to sign in (or sign up free), and prompted to pick which Emporiqa store to link. Then you land back in Magento with your Store ID and Connection Secret already saved, the module enabled, and your two settings persisted.

Already have credentials? Open **Stores > Configuration > Emporiqa > Chat Assistant** and use the **Manual credentials (advanced)** section.

### 2. Send your catalog

Once the handshake completes, the Welcome card on the Dashboard flips to **Connected. Ready to send your catalog.** Click **Send my catalog** to push products and CMS pages in the background. Progress is shown live.

CLI is also available for large catalogs:

```bash
bin/magento emporiqa:sync:products
bin/magento emporiqa:sync:pages
```

### 3. Verify

The chat widget appears automatically on your enabled store views. Open the storefront, click the chat bubble, and ask "what wireless headphones do you have under 200?" (replace with something from your catalog). The chatbot recommends real products from your store.

## Configuration

Navigate to **Stores > Configuration > Emporiqa > Chat Assistant**.

### General Settings

| Setting | Description |
|---------|-------------|
| Connect to Emporiqa | Primary one-click setup. Mints a state nonce, sends you to emporiqa.com to sign in and pick a store, and writes the credentials back |
| Enabled Store Views | Store views to sync and display the widget on. Defaults to every active store view on install |
| Brand Attribute | **Important.** Product attribute that holds the brand or manufacturer. Used by the chat assistant for queries like "a Bosch dishwasher with steam". Leave empty only if your catalog has no brand concept |
| Order Tracking URL | Auto-generated, read-only. Appears after you connect. Copy this into your [Emporiqa dashboard](https://emporiqa.com/platform/store-settings/?tab=integration#order-tracking) |

The module is active whenever Store ID and Connection Secret are both set. There is no separate Enabled toggle. To pause the module without uninstalling, clear the Store ID or run `bin/magento module:disable Emporiqa_ChatAssistant`. Order tracking is always enabled and always verifies the customer's billing email. No toggles required.

### Manual credentials (advanced)

Collapsed by default. Use this only if the one-click connect did not finish, or if you are pasting credentials from your Emporiqa dashboard:

| Setting | Description |
|---------|-------------|
| Store ID | Your Emporiqa store identifier ([find it here](https://emporiqa.com/platform/store-settings/?tab=integration#integration-overview)) |
| Connection Secret | HMAC-SHA256 signing key ([find it here](https://emporiqa.com/platform/store-settings/?tab=integration#integration-overview)) |

### Advanced

| Setting | Default | Description |
|---------|---------|-------------|
| Sync Products | Yes | Product sync toggle. Leave on unless you specifically want to stop propagating product changes |
| Sync CMS Pages | Yes | CMS page sync toggle. Leave on unless you specifically want to stop propagating page changes |
| Webhook URL | `https://emporiqa.com/webhooks/sync` | Only change for custom instances |
| Batch Size | 50 | Items per webhook request (max 500) |

For a staging Emporiqa environment, set the `system/default/emporiqa/advanced/base_url` value in `app/etc/env.php` (the admin-facing field was removed in v1.1.1; the env override is still honored).

## Usage

### Automatic Sync

Once configured, the module syncs data in real-time when:

- A product is created, updated, or deleted
- A product's **stock or availability changes only** (no other edit), emits a lightweight `product.availability` event instead of rebuilding the whole product (see below)
- A CMS page is created, updated, or deleted
- An order is completed (conversion tracking)

Each observer pushes a small task to Magento's DB message queue and returns. A background consumer reads the queue and POSTs to Emporiqa. Merchant requests (save product, place order) never block on the outbound HTTP. Run the consumer with:

```bash
bin/magento queue:consumers:start emporiqa.webhook.consumer
```

Or rely on Magento's cron-based consumer processing.

### Lightweight availability events

When **only** a product's stock quantity or in-stock status changes (admin inventory grid, REST/MSI source-item save, CSV import, credit-memo "return to stock", or an order checkout/cancel/shipment), the module emits a compact `product.availability` event instead of rebuilding the entire product. The payload carries just the fields that changed:

```json
{
  "identification_number": "product-123",
  "sku": "PROD-123",
  "availability_statuses": {"base": "out_of_stock"},
  "stock_quantities": {"base": 0}
}
```

It uses the same channel keys and status values as the full product event, so it overwrites exactly those fields and nothing else, avoiding the cost of reformatting names, descriptions, prices, categories, and images on every stock tick. A full content edit still sends the complete `product.updated` event, and when a product is saved fully in the same request, its redundant availability event is suppressed.

### Keeping your catalog in sync

The module pushes per-product changes (price, stock, description, images, status, deletion) and per-page changes to Emporiqa automatically via Magento observers and the queue consumer. As long as Magento cron is running and the `cron_consumers_runner` job is enabled, these flow through in real time.

**Verify cron is running.** Required for the queue consumer to drain. If it isn't, the Dashboard will show a yellow "Webhook consumer may not be running" banner with the stuck message count. Check with:

```bash
bin/magento cron:status
```

If something looks wrong, start the consumer directly while you investigate:

```bash
bin/magento queue:consumers:start emporiqa.webhook.consumer
```

**Re-run a full sync from the Dashboard when:**

- You **add a new store view** in a new language or currency. Existing products won't carry the new translations or price entries until they're re-sent.
- You **rename, move, or delete a category**. Category paths are part of every assigned product's payload, and category-level events don't auto re-emit affected products.
- You **change tax rates or tax rules** that affect displayed prices. The `price_incl_tax` and `price_excl_tax` fields need refreshing on existing products.
- You **add or modify catalog price rules** that change `current_price` across a range of products.
- You **change the brand attribute mapping** under Stores > Configuration > Emporiqa > Chat Assistant > General Settings.
- You **import products in bulk** from a CSV, REST API, or migration script (some bulk paths bypass the standard product save observer).
- A **custom script or another module writes catalog data directly to the database**.
- **Emporiqa was unreachable for an extended period** (network outage, planned maintenance, expired credentials). The queue retries for a while, but messages eventually time out.

As a safety net, run a full sync once a week to catch any drift that may have built up from background failures.

### Admin Sync UI

Navigate to **Emporiqa > Dashboard** for:

- **Sync Products**: full product catalog sync with progress bar
- **Sync Pages**: full CMS page sync with progress bar
- **Test Connection**: verify webhook connectivity

### CLI Commands

```bash
# Sync all products
bin/magento emporiqa:sync:products

# Sync all CMS pages
bin/magento emporiqa:sync:pages

# Sync products and pages
bin/magento emporiqa:sync:all

# Test webhook connection
bin/magento emporiqa:test-connection

# Adjust batch size
bin/magento emporiqa:sync:products --batch-size=25

# Dry run (no webhooks sent)
bin/magento emporiqa:sync:products --dry-run
```

### Sync Sessions

Each sync operation creates a session that tracks what was sent:

1. `sync.start`: opens a session (includes `session_id` and `entity`)
2. Batched events: product/page data with `sync_session_id`
3. `sync.complete`: closes the session (items not in session are marked deleted on the backend)

Sessions expire after 24 hours. For large catalogs, adjust `--batch-size` to ensure completion within this window.

## Data Structure

### Products (Consolidated Format)

Each product is sent as a single event containing all language translations:

```json
{
  "identification_number": "product-123",
  "sku": "PROD-123",
  "channels": ["base"],
  "names": {"base": {"en-us": "Summer Jacket", "de-de": "Sommerjacke"}},
  "descriptions": {"base": {"en-us": "Lightweight jacket...", "de-de": "Leichte Jacke..."}},
  "links": {"base": {"en-us": "https://store.com/summer-jacket", "de-de": "https://store.com/de/sommerjacke"}},
  "attributes": {"base": {"en-us": {"Material": "Cotton"}, "de-de": {"Material": "Baumwolle"}}},
  "categories": {"base": {"en-us": ["Jackets", "Summer"], "de-de": ["Jacken", "Sommer"]}},
  "brands": {"base": "TrailPeak"},
  "prices": {"base": [{"currency": "EUR", "current_price": 79.99, "regular_price": 99.99}]},
  "availability_statuses": {"base": "available"},
  "stock_quantities": {"base": 42},
  "min_order_quantities": {"base": 1},
  "max_order_quantities": {"base": 10},
  "images": {"base": ["https://store.com/media/catalog/product/jacket.jpg"]},
  "available_for_order": true,
  "condition": "new",
  "is_virtual": false,
  "is_parent": false,
  "parent_sku": null,
  "variation_attributes": {}
}
```

For configurable products:
- The parent is synced with `is_parent: true` and `variation_attributes: {"base": {"en-us": ["Color", "Size"], "de-de": ["Farbe", "Größe"]}}`
- Each child variation is synced with `parent_sku` referencing the parent's SKU

### Pages (Consolidated Format)

```json
{
  "identification_number": "page-45",
  "channels": ["base"],
  "titles": {"base": {"en-us": "Shipping Policy"}},
  "contents": {"base": {"en-us": "Free shipping on orders over..."}},
  "links": {"base": {"en-us": "https://store.com/shipping-policy"}}
}
```

Magento CMS pages don't have per-store-view attributes. Translations are handled by creating separate page entities assigned to different store views. Each page is exported only for the store views it belongs to.

### Field Structure

- **Translatable** `{channel: {lang: value}}`: names, descriptions, links, attributes, categories, variation_attributes, titles, contents
- **Shared** `{channel: value}`: brands, prices, availability_statuses, stock_quantities, min_order_quantities, max_order_quantities, images
- **Flat**: identification_number, sku, channels, available_for_order, condition, is_virtual, is_parent, parent_sku

The full product and variation payload also carries these ordering and classification fields (not present on the lightweight `product.availability` event):

| Field | Type | Description |
|-------|------|-------------|
| `max_order_quantities` | `{channel: int\|null}` | Per-channel maximum quantity the assistant will add to the cart. Sourced from the stock item's native **Maximum Qty Allowed in Shopping Cart** (`max_sale_qty`). `null` means no limit |
| `available_for_order` | boolean | `true` when the product is enabled **and** visible (visibility is not "Not Visible Individually"). A product hidden from catalog and search is flagged not-orderable, so the chat can describe it but won't add it to the cart |
| `condition` | string \| null | `"new"`, `"used"`, or `"refurbished"`, read from an optional `condition` product attribute if the merchant has one. Magento has no core condition concept, so this is `null` when the attribute is absent |
| `is_virtual` | boolean | `true` for virtual and downloadable product types (digital goods with no shipping) |

### B2B Pricing & Public-Catalog Scope

The chat assistant talks to public shoppers (the guest customer group). Sync therefore exposes **only public catalog data**:

- **Base prices** (`current_price`, `regular_price`) are the storefront/guest prices for the emulated store view. Adobe Commerce B2B customer-specific pricing stays behind login.
- **Tier prices** are filtered on two dimensions before they leave Magento:
  1. **Customer group**: only tiers configured for **all customer groups** (Magento's `CUST_GROUP_ALL = 32000`, the public tier) are included. Wholesale, VIP, or any other group-bound tier is dropped.
  2. **Website scope**: only tiers scoped to the emulated store's website (or marked "All Websites" / `website_id = 0`) are included. Tiers configured for another website in a multi-website install are dropped.

Shared Catalogs are not currently auto-detected. If you use Adobe Commerce B2B Shared Catalogs to gate product visibility per customer group, the sync collection still uses the default catalog. Products that should be hidden from the public catalog must be set to **Not Visible Individually** (or unassigned from the public website) so they're skipped by the visibility filter (`'visibility' => ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]`).

## Cart Operations API

The module provides REST endpoints for in-chat cart operations. The chat widget's `EmporiqaCartHandler` calls these automatically.

### Endpoints

| Route | Method | Description |
|-------|--------|-------------|
| `/rest/V1/emporiqa/cart` | GET | Get current cart |
| `/rest/V1/emporiqa/cart/add` | POST | Add items to cart |
| `/rest/V1/emporiqa/cart/update` | POST | Update item quantity |
| `/rest/V1/emporiqa/cart/remove` | POST | Remove item from cart |
| `/rest/V1/emporiqa/cart/clear` | POST | Clear cart |
| `/rest/V1/emporiqa/cart/checkout-url` | GET | Get checkout URL |

All endpoints use same-origin session cookies for identity. No API tokens needed.

The POST (mutation) endpoints are CSRF-protected with a double-submit token: send `Content-Type: application/json` and an `X-Emporiqa-Form-Key` header whose value matches the request's `form_key` cookie. The chat widget's cart handler does this automatically; only same-origin code can read the cookie, so cross-origin pages cannot forge cart mutations.

### Request Examples

**Add to cart:**

```json
POST /rest/V1/emporiqa/cart/add
Content-Type: application/json
X-Emporiqa-Form-Key: <value of the form_key cookie>

{
  "items": [
    {"variation_id": "42", "quantity": 2}
  ]
}
```

**Update quantity:**

```json
POST /rest/V1/emporiqa/cart/update
{
  "variation_id": "42",
  "quantity": 3
}
```

**Remove item:**

```json
POST /rest/V1/emporiqa/cart/remove
{
  "variation_id": "42"
}
```

### Response Format

All cart endpoints return:

```json
{
  "success": true,
  "cart": {
    "items": [
      {
        "product_id": "10",
        "variation_id": 42,
        "name": "Summer Jacket - Blue / M",
        "quantity": 2,
        "unit_price": 79.99,
        "image_url": "https://store.com/media/catalog/product/jacket.jpg",
        "product_url": "https://store.com/summer-jacket"
      }
    ],
    "item_count": 2,
    "total": 159.98,
    "currency": "EUR"
  },
  "checkoutUrl": "/checkout"
}
```

## Order Tracking API

The assistant can look up order status during chat conversations. When a customer asks about their order, Emporiqa sends an HMAC-signed POST request to your Magento instance.

### Endpoint

`POST /rest/V1/emporiqa/order/tracking`

### Request

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `order_identifier` | string | Yes | The order ID or increment ID |
| `timestamp` | integer | Yes | Unix timestamp of the request |
| `user_id` | string | No | Customer ID (if identified) |
| `verification_fields` | object | No | e.g. `{"email": "john@example.com"}` |

The `X-Emporiqa-Signature` header contains an HMAC-SHA256 signature of the request body, signed with your connection secret. Requests older than 5 minutes are rejected.

### Email Verification

Email verification is always required. The customer's email must match the order's billing email before any data is returned. If they don't match, a 404 is returned to avoid leaking order existence.

### Setup in Emporiqa

In your [Emporiqa dashboard](https://emporiqa.com/platform/store-settings/?tab=integration#order-tracking), set the **Order Tracking API URL** to:

```
https://your-store.com/rest/V1/emporiqa/order/tracking
```

## Widget

The chat widget is embedded automatically on all frontend pages for enabled store views. It loads two scripts:

1. **emporiqa-widget-loader.js**: reads the signed user token from Magento's customer-data section (automatically refreshed on login/logout), then injects the embed script
2. **emporiqa-cart.js**: provides `window.EmporiqaCartHandler` for in-chat cart operations

Widget parameters (set automatically):

| Parameter | Source |
|-----------|--------|
| `store_id` | Configuration |
| `language` | Current store view language mapping |
| `currency` | Current store currency |
| `channel` | Magento website code (always sent) |
| `user_id` | Signed token for logged-in customers (via customer-data section) |

## Multi-language Setup

Magento uses store views for multi-language support. The module maps each store view to a language code:

1. Go to **Stores > Configuration > Emporiqa**
2. Select your store views under **Enabled Store Views**
3. The language code for each store view is derived from the Magento locale (e.g. `en_US` → `en-us`, `de_DE` → `de-de`)

All webhook events use the consolidated format: one event per entity with translations nested by channel and language. The module handles this automatically.

## Troubleshooting

### Connection Test Fails

1. Verify your Store ID and Connection Secret in the Emporiqa dashboard
2. Check that your server can make outbound HTTPS requests
3. Review `var/log/system.log` for detailed error messages

### Products Not Syncing

1. Ensure **Sync Products** is enabled in settings
2. Verify products are enabled and visible (not "Not Visible Individually")
3. Run `bin/magento emporiqa:sync:products` to force a full sync
4. Check CLI output for webhook errors

### Visual Search Not Returning Matches

1. Confirm the uploaded image is JPEG, PNG, WebP, or GIF. Other formats are rejected at upload
2. Max upload size is 5 MB; larger files are rejected
3. Check the browser console for upload errors (CORS, network)
4. If matches are weak, verify your products sync with images. The chatbot describes the photo and searches by that description, so catalog image coverage and descriptive product names matter

### Widget Not Appearing

1. Confirm the module is enabled and Store ID is configured
2. Check that the current store view is in the **Enabled Store Views** list
3. Look for JavaScript errors in browser console
4. Verify the scripts are in page source (View Source, search for "emporiqaConfig")

### Queue Not Processing

Webhook events use Magento's DB message queue. If events aren't reaching Emporiqa:

1. Check the consumer is running: `bin/magento queue:consumers:start emporiqa.webhook.consumer`
2. Or ensure Magento cron is active: `crontab -l | grep magento`
3. Check `var/log/system.log` for queue processing errors

### Cache Issues After Configuration Changes

```bash
bin/magento cache:flush
```

For constructor or DI changes (e.g. after module updates):

```bash
rm -rf generated/code/*
bin/magento cache:flush
```

## Pricing

The module is free. Emporiqa is Pay-as-you-go: $0/month base + $0.25/conversation. New accounts get $25 of signup credit (about 100 conversations on us), no card required at signup. After the credit, the monthly cap defaults to $59 and is customer-adjustable from the billing dashboard. Enterprise option for catalogs over 30,000 products. Full pricing at [emporiqa.com/pricing/](https://emporiqa.com/pricing/).

Emporiqa also works with WooCommerce, PrestaShop, Drupal Commerce, Sylius, Shopware, and any store via webhook API. One Emporiqa account and dashboard runs across all of them.

## Support

- **Integration overview**: [https://emporiqa.com/integrations/magento/](https://emporiqa.com/integrations/magento/)
- **Documentation**: [https://emporiqa.com/docs/magento/](https://emporiqa.com/docs/magento/)
- **Email**: support@emporiqa.com

## License

MIT. See [LICENSE](LICENSE.txt) for details.
