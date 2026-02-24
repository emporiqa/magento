# Emporiqa Chat Assistant for Magento 2

[Emporiqa](https://emporiqa.com?utm_source=github&utm_medium=readme&utm_campaign=magento_module) chat assistant module for Magento 2 (Open Source and Adobe Commerce). Syncs your product catalog and CMS pages to the Emporiqa platform, embeds the chat widget on your storefront, and provides endpoints for in-chat cart operations and order tracking.

Customers can discover products, ask questions, add items to their cart, and check order status — all within a natural chat conversation in 65+ languages.

> **[Full Documentation](https://emporiqa.com/docs/magento/)** · **[Live Demo](https://demo.emporiqa.com)** · **[Emporiqa Platform](https://emporiqa.com)**

## Setup Video

[![Emporiqa for Magento — Setup Guide](https://img.youtube.com/vi/ZjbHw2k2QKc/maxresdefault.jpg)](https://www.youtube.com/watch?v=ZjbHw2k2QKc)

## Features

- **Chat Widget**: Embeds the Emporiqa chat widget on all enabled store views
- **Product Sync**: Real-time webhook sync of catalog products (simple, configurable, and variations)
- **Page Sync**: Synchronization of CMS pages with per-store-view content
- **In-Chat Cart**: Add, update, and remove cart items via REST API. Proceed to checkout from the chat widget
- **Order Tracking**: Built-in order lookup with HMAC signature verification and email validation
- **Multi-language**: Per-store-view language mapping with consolidated multilingual webhook events
- **Multi-channel**: Automatic channel derivation from Magento website code
- **Conversion Tracking**: Order completion events for chat-attributed revenue reporting
- **Async Queue**: Magento DB message queue for non-blocking webhook delivery
- **Admin Sync UI**: Trigger full sync from admin panel with progress tracking
- **CLI Commands**: Full sync, page sync, product sync, and connection test commands
- **MSI Support**: Salable quantity via Multi-Source Inventory with automatic fallback to legacy stock

## Requirements

- Magento 2.4.4+ (Open Source or Adobe Commerce)
- PHP 8.1+
- An [Emporiqa account](https://emporiqa.com/platform/create-store/) (free sandbox available — 100 products, 20 pages, no credit card required)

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

## Configuration

Navigate to **Stores > Configuration > Emporiqa > Chat Assistant**.

### General Settings

| Setting | Description |
|---------|-------------|
| Enabled | Master toggle for the module |
| Store ID | Your Emporiqa store identifier ([find it here](https://emporiqa.com/platform/store-settings/?tab=integration#integration-overview)) |
| Webhook Secret | HMAC-SHA256 signing key ([find it here](https://emporiqa.com/platform/store-settings/?tab=integration#integration-overview)) |
| Enabled Store Views | Store views to sync and display the widget on |

### Sync Settings

| Setting | Description |
|---------|-------------|
| Sync Products | Enable/disable product sync |
| Sync CMS Pages | Enable/disable page sync |
| Brand Attribute | Product attribute to use as brand (leave empty if unused) |

### Order Tracking

| Setting | Default | Description |
|---------|---------|-------------|
| Enabled | Yes | Allow the assistant to look up order status |
| Require Email | Yes | Verify billing email before returning order data |
| Tracking URL | Auto-generated | Copy this into your [Emporiqa dashboard](https://emporiqa.com/platform/store-settings/?tab=integration#order-tracking) |

### Widget Settings

| Setting | Description |
|---------|-------------|
| Cart Operations | Allow the chat widget to add/update/remove cart items |

### Advanced

| Setting | Default | Description |
|---------|---------|-------------|
| Webhook URL | `https://emporiqa.com/webhooks/sync` | Only change for custom instances |
| Batch Size | 50 | Items per webhook request (max 500) |

## Quick Start

1. Enter your **Store ID** and **Webhook Secret**
2. Select the store views you want to sync
3. Go to **Emporiqa > Sync Dashboard** and click **Test Connection**
4. Run initial sync:

```bash
bin/magento emporiqa:sync:products
bin/magento emporiqa:sync:pages
```

The chat widget appears automatically on all enabled store views.

## Usage

### Automatic Sync

Once configured, the module syncs data in real-time when:

- A product is created, updated, or deleted
- A CMS page is created, updated, or deleted
- An order is completed (conversion tracking)

Events are queued via Magento's DB message queue and processed asynchronously. Run the consumer with:

```bash
bin/magento queue:consumers:start emporiqa.webhook.consumer
```

Or rely on Magento's cron-based consumer processing.

### Admin Sync UI

Navigate to **Emporiqa > Sync Dashboard** for:

- **Sync Products** — full product catalog sync with progress bar
- **Sync Pages** — full CMS page sync with progress bar
- **Test Connection** — verify webhook connectivity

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

1. `sync.start` — opens a session (includes `session_id` and `entity`)
2. Batched events — product/page data with `sync_session_id`
3. `sync.complete` — closes the session (items not in session are marked deleted on the backend)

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
  "images": {"base": ["https://store.com/media/catalog/product/jacket.jpg"]},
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
- **Shared** `{channel: value}`: brands, prices, availability_statuses, stock_quantities, images
- **Flat**: identification_number, sku, channels, is_parent, parent_sku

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

### Request Examples

**Add to cart:**

```json
POST /rest/V1/emporiqa/cart/add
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

The `X-Emporiqa-Signature` header contains an HMAC-SHA256 signature of the request body, signed with your webhook secret. Requests older than 5 minutes are rejected.

### Email Verification

When enabled (default), the customer's email must match the order's billing email before any data is returned. If they don't match, a 404 is returned to avoid leaking order existence.

### Setup in Emporiqa

In your [Emporiqa dashboard](https://emporiqa.com/platform/store-settings/?tab=integration#order-tracking), set the **Order Tracking API URL** to:

```
https://your-store.com/rest/V1/emporiqa/order/tracking
```

## Widget

The chat widget is embedded automatically on all frontend pages for enabled store views. It loads two scripts:

1. **emporiqa-widget-loader.js** — reads the signed user token from Magento's customer-data section (automatically refreshed on login/logout), then injects the embed script
2. **emporiqa-cart.js** — provides `window.EmporiqaCartHandler` for in-chat cart operations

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

1. Verify your Store ID and Webhook Secret in the Emporiqa dashboard
2. Check that your server can make outbound HTTPS requests
3. Review `var/log/system.log` for detailed error messages

### Products Not Syncing

1. Ensure **Sync Products** is enabled in settings
2. Verify products are enabled and visible (not "Not Visible Individually")
3. Run `bin/magento emporiqa:sync:products` to force a full sync
4. Check CLI output for webhook errors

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

## Support

- **Documentation**: [https://emporiqa.com/docs/magento/](https://emporiqa.com/docs/magento/)
- **Email**: support@emporiqa.com

## License

MIT — see [LICENSE](LICENSE.txt) for details.
