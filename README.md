# Emporiqa: AI Chatbot for Magento 2

The [Emporiqa](https://emporiqa.com) AI shop assistant and help desk for Magento 2 (Open Source and Adobe Commerce). It answers your customers from your own catalog, in your shop, by email and in messaging apps, and your team steps in when needed.

**On Magento.** Each store view syncs as a language and each website as a channel. Simple, configurable, bundle, grouped, virtual and downloadable products come with live price and stock, MSI salable quantities included. A signed-in customer sees their own customer-group, tier and catalog-rule prices, as your store calculates them, and is greeted by name. It works on Luma and Hyvä.

**The AI shop assistant.** Shoppers describe what they need or upload a photo, and it finds matching products in your catalog, compares them with your prices and stock, recommends one and adds it to the cart. A shopper who types "waterproof, under $150, in stock in my size" gets only the products that match. Checkout stays on your store. After the purchase, it answers from your CMS pages and shows customers where their order is. It answers in 65 languages, and says so when you don't sell something.

**The help desk.** Every chat, customer email and message is in one Emporiqa dashboard, where everyone sees who has which customer. Anyone on your team can take over a chat and hand it back to the AI. Tickets lists what needs a person, with a reply target for customer emails. The dashboard is in English, German and French, and each person chooses their own language. Customers can write on WhatsApp, Messenger, Instagram and Telegram: connect your shop's own WhatsApp Business number (through Meta's sign-in, with no separate WhatsApp provider), your Telegram bot, and your Facebook Page with its linked Instagram professional account in your Emporiqa dashboard, and the same assistant answers there with product cards and reply buttons ([WhatsApp](https://emporiqa.com/whatsapp-chatbot/), [all messaging apps](https://emporiqa.com/messaging-apps/)). For customer emails, connect your shop's mailbox (Gmail, Google Workspace, Microsoft 365, Outlook.com, IONOS, Strato, OVHcloud or any IMAP mailbox) and Emporiqa drafts each reply from your catalog and pages, in the customer's language. Your team checks the draft and sends it from your own address. On Gmail, Google Workspace and Microsoft, once you switch order lookups on, your team also sees the Magento order an email names, and with module 1.5.0 or later that customer's recent orders. Automatic replies work on the same three, are off until you switch them on, cover only topics your team has already answered many times without changing the draft, and each waits 10 minutes so anyone can stop it. Emporiqa never refunds, cancels or changes an order.

Pay per conversation, with unlimited team members and no seat fees. Emporiqa is built and run by Rosel Group LTD, an EU software company in Sofia, Bulgaria, founded by Rosen Hristov, a former agency CTO, and stores its data in Germany.

The mailbox and the messaging apps are connected in Emporiqa, not in this module. This module syncs your product catalog and CMS pages to Emporiqa, embeds the chat widget on your storefront, and exposes endpoints for in-chat cart operations and order status lookups.

[![Emporiqa chat on the demo store, answering which headphones are better for long flights, the Sony WH-1000XM5 or the Sennheiser Momentum 4: it picks the Sennheiser for its 60-hour ANC battery, offers to add it to the cart, and shows a comparison table of both with photo, price, brand and battery, above a message box with a photo button and a voice button](docs/images/lead-answer.webp)](https://demo.emporiqa.com)

- **Integration overview**: [emporiqa.com/integrations/magento/](https://emporiqa.com/integrations/magento/)
- **Full documentation**: [emporiqa.com/docs/magento/](https://emporiqa.com/docs/magento/) (architecture, webhook payload reference, CLI commands, sync sessions, plugin and DI customization, troubleshooting)
- **Features**: [emporiqa.com/features/](https://emporiqa.com/features/) · **FAQ**: [emporiqa.com/faq/](https://emporiqa.com/faq/) · **Pricing**: [emporiqa.com/pricing/](https://emporiqa.com/pricing/?utm_source=magento&utm_medium=readme)
- **Live demo**: [demo.emporiqa.com](https://demo.emporiqa.com) and the [product tour, with chapters](https://emporiqa.com/tour/?utm_source=magento&utm_medium=readme). That demo sells electronics; on your shop the chat works from your own catalog, so a cosmetics shop's "fragrance-free moisturiser for sensitive skin" finds that shop's creams.
- **Put the chat on your pages**: copy a question link, a chat link or a chat page from the configuration page into your CMS pages, blocks and product descriptions (see [Open the chat from your pages](#open-the-chat-from-your-pages))

## Requirements

- Magento 2.4.4+ (Open Source or Adobe Commerce). This version was tested on Magento Open Source 2.4.4 (PHP 8.1), 2.4.6 and 2.4.7 (PHP 8.2), 2.4.8 (PHP 8.4) and 2.4.9 (PHP 8.5), and on Mage-OS 4.2 (PHP 8.4). It was not tested on Adobe Commerce
- PHP 8.1+
- Magento's MySQL message queue (the default `db` connection) with cron or running queue consumers. The Emporiqa topics must stay on `db` even if other topics use RabbitMQ
- An [Emporiqa account](https://emporiqa.com/platform/create-store/), a paid service (see [Pricing](#pricing)). Every store starts with signup credit, and no card is needed to sign up

## Installation

### Via the Adobe Commerce Marketplace (recommended)

1. Get the module from the [Adobe Commerce Marketplace](https://commercemarketplace.adobe.com/emporiqa-module-chat-assistant.html). The module itself is free; Adobe still puts free extensions through a checkout at no charge so the listing is attached to your account.
2. Make sure your [marketplace access keys](https://experienceleague.adobe.com/docs/commerce-operations/installation-guide/prerequisites/authentication-keys.html) are configured in `auth.json`.
3. Install and enable:

```bash
composer require emporiqa/module-chat-assistant
bin/magento module:enable Emporiqa_ChatAssistant
bin/magento setup:upgrade
bin/magento setup:di:compile            # production mode
bin/magento setup:static-content:deploy # production mode
bin/magento cache:flush
```

In production mode the shop answers with an error until the two production commands have run. On Magento 2.4.9 with the file cache, also empty `var/page_cache` once if the chat is missing on some pages.

### Manual installation

Download from the [Adobe Commerce Marketplace](https://commercemarketplace.adobe.com/emporiqa-module-chat-assistant.html), extract to `app/code/Emporiqa/ChatAssistant/`, then run the same `bin/magento` commands as above.

### Upgrading and uninstalling

After replacing the module's code, run `bin/magento setup:upgrade`, then `bin/magento setup:di:compile` (in production mode, or whenever `generated/metadata` exists) and `bin/magento setup:static-content:deploy` (in production mode), then `bin/magento cache:flush`. Skipping the compile after an upgrade leaves Magento building the module's classes with the old constructor arguments, which breaks the storefront until it runs.

To remove a module installed with Composer and everything it stored (its settings, its three `emporiqa_*` tables, the two order columns and its flags), run `bin/magento module:uninstall --remove-data Emporiqa_ChatAssistant`. Before 1.4.2 Magento never ran that cleanup, because the module had no entry in `setup_module`; `setup:upgrade` on 1.4.2 adds it. A module copied into `app/code` is removed by deleting its folder and running `setup:upgrade`; Magento does not run module cleanup there.

### Connect and sync

1. Click **Emporiqa** in the admin sidebar. The **Sync Dashboard** opens with a Welcome card asking for two settings: **Store views to sync** (the chat shows on the views you pick, each in its own language, once you press Go live) and **Brand attribute** (the product attribute holding the brand or manufacturer, used for "a Bosch dishwasher" style queries; leave on **None** if your catalog has no brand concept).
2. Click **Connect to Emporiqa**. A new tab opens on emporiqa.com. Create an account (no card required, signup credit to start) or sign in if you already have one, then pick the store you want to connect. You land back in Magento with your Store ID and Connection Secret already saved.
3. On the Sync Dashboard, click **Send my catalog**. Products and CMS pages flow through in the background with live progress.
4. When the sync is done, test the chat in your Emporiqa dashboard and press **Go live**. Shoppers see nothing until you do.

**Set it up and run it from Claude or ChatGPT:** connect Claude, ChatGPT (as a custom connector) or any app that supports MCP connectors, and it creates your store, sets up the chat and walks you through the install. Later it tells you how each store is doing, who is waiting for your team and what customers emailed, and changes your settings; nothing on a live store changes before your yes ([Claude and ChatGPT connector](https://emporiqa.com/claude-chatgpt-connector/), [how to connect it](https://emporiqa.com/docs/ai-assistants/)). You install the module and press Go live yourself.

**Prefer to paste credentials yourself?** Open **Stores > Configuration > Emporiqa > Chat Assistant** and expand **Manual credentials (advanced)**. Paste a **Store ID** and **Connection Secret** from your Emporiqa dashboard under **Settings > Integration**. Use this path when the one-click handshake cannot finish (corporate proxy, no outbound HTTPS from the admin, or restoring a backup). Either way, the module ends up with a Store ID and Connection Secret saved. On the command line, set the secret with `bin/magento config:set emporiqa/manual_credentials/webhook_secret`, which stores it encrypted; written to `emporiqa/general/webhook_secret` it stays plain text and Emporiqa refuses the requests.

For "Where is my order?", add the **Order status** rule in Emporiqa (**Settings > Rules**, or **Open in Emporiqa** under **Ready-made rules** on the configuration page). If Emporiqa asks for the address, copy the **Order status address** shown under **Ready-made rules** into the rule. A shopper signed in to your shop gives only the order number. The other ready-made rules in **Settings > Rules** pass returns, cancellations, order changes, quotes and invoice requests to your team by email.

## Configuration

All settings live at **Stores > Configuration > Emporiqa > Chat Assistant**. The Sync Dashboard at **Emporiqa > Dashboard** is for triggering full syncs and testing the connection. **Test Connection** sends one product to Emporiqa's dry run, which checks it and saves nothing; on a shop with no enabled, visible product yet it tests the connection alone and says so.

| Setting | Description | Default |
|---------|-------------|---------|
| Store ID | Your Emporiqa store identifier (filled automatically by one-click connect) | (none) |
| Connection Secret | HMAC-SHA256 signing key, stored encrypted (filled automatically by one-click connect) | (none) |
| Enabled Store Views | Store views to sync and show the widget on | Every active store view |
| Brand Attribute | Product attribute holding the brand or manufacturer. Leave empty only if your catalog has no brand concept | (none) |
| Order status address | Read-only address for the Order status rule in Emporiqa, under **Ready-made rules** (shown once Emporiqa offers rules to the store) | auto-generated |
| Put the chat on your pages | Read-only snippets to paste into your pages, see [Open the chat from your pages](#open-the-chat-from-your-pages) (shown once connected) | (nothing added to your pages) |
| Sync Products | Real-time product sync | On |
| Sync CMS Pages | Real-time CMS page sync | On |
| Catch Changes from Imports | Every 5 minutes, also send products whose `updated_at` changed. Turn on if products change through imports, ERP or PIM integrations, or direct database writes, which skip Magento's save events | Off |
| Batch Size | Events per webhook request (max 500) | 50 |
| Storefront base URL | Per store view, under **Storefront address**. Only for a storefront Magento does not render, see [When Magento does not render your storefront](#when-magento-does-not-render-your-storefront) | (empty: Magento's own address) |

The module is active whenever Store ID and Connection Secret are both set. There is no separate Enabled toggle. To pause it without uninstalling, clear the Store ID or run `bin/magento module:disable Emporiqa_ChatAssistant`. In-chat cart operations are always enabled. No configuration needed.

For a staging Emporiqa environment, set `system/default/emporiqa/advanced/base_url` in `app/etc/env.php`. The admin-facing field was removed in v1.1.1; the env override is still honored. **Webhook URL** accepts only `https://` addresses on emporiqa.com when it is changed in the admin; set any other host as `system/default/emporiqa/advanced/webhook_url` in `app/etc/env.php`. A value saved before 1.6.1 keeps working.

**Who should have access.** The right **Emporiqa Chat Assistant** (System > User Roles, under Stores > Settings > Configuration) allows changing the Store ID and Connection Secret, and **One-Click Connect** allows connecting the shop to an Emporiqa account. Whoever has either can connect the shop to an account of their own and read customers' orders there, without the Sales right. Give them only to people you would let see orders.

**`app:config:dump`** leaves the Connection Secret, Store ID and addresses out of `app/etc/config.php`, the file often kept in git, and writes them to `app/etc/env.php`. Magento then ignores what the admin saves for them, so **Connect** stops with a message until you remove `store_id` and `webhook_secret` under `emporiqa` > `general` from the file. Versions before 1.6.1 wrote them to `config.php`: remove them there too. A server that got them only from `config.php` then needs them in its own `env.php` or a new connection.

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

Each channel gets the salable quantity of the stock its website sells from (Stores > Inventory > Stocks). A bundle or grouped product has no stock of its own: its status is what the storefront shows (`available` when Magento can sell it, which depends on its children's stock and, for a bundle, its required options) and its quantity is `null`. When a child's stock changes, its bundle and grouped products are queued on `emporiqa.stock.sync` and re-sent once Magento has updated their stock status. When a child is saved or imported, they are sent again in full after it, once for all children whose changes are waiting together, so their price follows too.

It uses the same channel keys and status values as the full product event, so it overwrites exactly those fields and nothing else, skipping the cost of reformatting names, descriptions, prices, categories, and images on every stock tick. A full content edit still sends the complete `product.updated` event, and when a product is saved fully in the same request its redundant availability event is suppressed.

## Keeping your catalog in sync

Product and page saves put the changed IDs on the `emporiqa.sync.live` queue; the queue consumer loads, formats and sends them, so a save or a bulk import is not slowed down by formatting. A live save sends the same products a full sync would: a product that is Not Visible Individually is not sent on its own (a configurable product's variations go out under their parent), so setting a product to Not Visible Individually removes it from Emporiqa and making it visible again sends it again. Creating a configurable product sends the parent with its variations once, not once more per new variation. Deletions, stock-only updates and order events go through `emporiqa.webhook.send`; a product deleted while a sync was sending it is deleted once more right after, so it does not come back. All of this needs Magento cron with `cron_consumers_runner` enabled (the default). If `cron_consumers_runner/consumers` in `app/etc/env.php` lists consumers explicitly (common on Adobe Commerce Cloud), add `emporiqa.sync.full.consumer`, `emporiqa.sync.live.consumer`, `emporiqa.webhook.consumer` and `emporiqa.stock.sync.consumer`. If the queues stop moving, the Sync Dashboard shows a yellow banner.

A special price or a catalog price rule that starts or ends on a date needs no save: once a day, on each store view's own calendar day, the module queues the products whose special price or guest rule price changed since the day before. It sends them once more a few hours later, when Magento's nightly jobs have updated the price index that a configurable product's "from" price is read from.

A consumer that dies while it processes a message (killed, out of memory, a deploy) leaves that message "in progress" in `queue_message_status`. Magento's own cleanup (`mysqlmq_clean_messages`, twice a day) retries such a message only after **Retry Messages In Progress After** (Stores > Configuration > Advanced > System > MySQL Message Queue Cleanup, 1440 minutes by default). For the `emporiqa.sync.live` and `emporiqa.stock.sync` queues, which hold IDs and send current data when processed, the module's 5-minute cron (`emporiqa_sync_watchdog`) queues a fresh copy after 30 minutes instead, once per stuck message; one that stops its consumer six times is given up and logged. Full-sync chunks are re-queued the same way by their finish message. `emporiqa.webhook.send` messages hold events built earlier, so they are left to Magento's retry: lower that setting if you want them sooner.

Nothing is dropped when Emporiqa is briefly unavailable. When Emporiqa asks the store to slow down (HTTP 429, or 503 with `Retry-After`), the consumer waits as long as it is asked and then continues. Server and network errors are retried with growing back-off, up to 6 attempts. While a full sync's chunks are retried, the Sync Dashboard shows the error and that nothing is removed from Emporiqa until every chunk is delivered. Only permanent failures (bad credentials, an unknown store, an event Emporiqa rejects as invalid) are given up on. Those stay in `queue_message_status` as errors, the Sync Dashboard counts them, and the reason is logged in `var/log/system.log`.

**Turn on Catch Changes from Imports** (Stores > Configuration > Emporiqa > Chat Assistant > Advanced) if products change through native import, ERP or PIM connectors, or anything else that writes to the database directly. Turn it on too if you use catalog price rules: Magento works out the new rule price only after a product is saved, and the second sending brings it to the chat.

**Re-run a full sync when:**

- You **add a store view** in a new language or currency. Existing products will not carry the new translations or price entries until they are re-sent
- You **rename, move, delete, or switch a category on or off**. Category paths ride along in every assigned product's payload, and category-level events do not re-emit the affected products
- You **change tax rates or tax rules** that affect displayed prices. The `price_incl_tax` and `price_excl_tax` fields need refreshing on existing products
- You **add or modify catalog price rules** that change `current_price` across a range of products
- You **change the brand attribute mapping** under Stores > Configuration > Emporiqa > Chat Assistant
- You **change an attribute's label or whether it is visible on the storefront**. Attribute changes do not re-emit the products that use it
- The Sync Dashboard reports **failed messages**

As a safety net, run a full sync once a week to catch any drift.

## Full sync

A full sync lists every enabled, visible product (or active CMS page), opens a sync session with Emporiqa, and queues the IDs on `emporiqa.sync.full` in chunks of 50 products (25 pages), followed by one finish message. Queue consumers format and send the chunks. When every chunk has been delivered, the finish message closes the session and Emporiqa removes the items it did not see.

CMS pages that are not content are not sent: the 404 page and the "Enable Cookies" page set for each store view (Stores > Configuration > General > Web > Default Pages), and pages without any text (empty, or only images or empty blocks). A full page sync removes ones an earlier version sent, and saving such a page removes it from Emporiqa. If any chunk failed, the session is **not** closed and nothing is removed.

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

A catalog of a few hundred thousand products takes several hours to ingest, more with each extra language. On our side, Emporiqa processes about 100,000 product updates an hour, so 40,000 products in one store view are usually indexed in about half an hour; each extra language or website adds its own copy, and your shop's own export speed comes on top. To keep the store side from being the bottleneck, run more than one full-sync consumer. In `app/etc/env.php`:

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

Progress is read from the MySQL queue tables (`queue_message`, `queue_message_status`). Keep `emporiqa.sync.full` on the `db` connection. If it is overridden to another broker in `env.php`, the sync refuses to start, so it never finalizes a session it cannot verify.

## Product payload fields

Beyond the fields shown in the [webhook payload reference](https://emporiqa.com/docs/magento/), the full product and variation payload carries these merchandising and pricing fields (none of them present on the lightweight `product.availability` event):

| Field | Type | Description |
|-------|------|-------------|
| `max_order_quantities` | `{channel: int\|null}` | Per-channel maximum quantity the assistant will add to the cart. Read from the stock item's native **Maximum Qty Allowed in Shopping Cart** (`max_sale_qty`). `null` means no limit |
| `available_for_order` | boolean | `true` when the product is enabled **and** visible at the default scope (visibility is not "Not Visible Individually"). A product that is Not Visible Individually is not sent at all, and a store view that hides it is left out of its payload; a variation is `true` whenever it is enabled |
| `condition` | string \| null | `"new"`, `"used"`, or `"refurbished"`, read from an optional `condition` product attribute if the merchant has one. Magento has no core condition concept, so this is `null` when the attribute is absent |
| `is_virtual` | boolean | `true` for virtual and downloadable product types (digital goods with no shipping) |

A variation (`variation-{id}`, with `parent_sku` set) carries only its own data: names, links, attributes, prices, stock, images and the fields above. It has no `descriptions`, `categories`, `brands`, `variation_attributes` or `is_parent`; Emporiqa takes those from the parent.

### Which specs are sent

`attributes` carries what the product page lists under "More Information": every product attribute with **Visible on Catalog Pages on Storefront** set to Yes (Stores > Attributes > Product, **Storefront Properties**) and a value, under the store view's own label. A variation carries its parent's specs plus its own options.

| Attribute | What is sent |
|-----------|--------------|
| Dropdown, multiselect, swatch, yes/no | The option labels, separated by commas |
| Text, text area, text editor, Page Builder | Plain text. A link keeps its address: `Manual (https://www.example.com/media/manual.pdf)`. With a Storefront base URL, links to Magento's pages take it and links to files stay on Magento; a link to your admin keeps only its text. A text over 2,000 characters is cut at a word and ends with `…` |
| Date | In the store view's format, as on the product page |
| Decimal | Without the zeros the database adds: `12.5`, not `12.500000` |

Not sent as specs:

- An attribute that is not visible on the storefront, or has no value for the product
- Price and image attributes. A price attribute would show a price in a store that hides prices from guests (see below)
- The short description (it is sent in front of the description), the weight and the brand attribute (the brand has its own field)

If two attributes have the same label, one of them is sent, an attribute with options before a text one. Give them different labels to send both.

### B2B pricing and public-catalog scope

The chat assistant talks to public shoppers (the guest customer group), so sync exposes **only public catalog data**, formatted the way each store view's product page shows it: store views where the product is disabled are left out (status is website-scoped), and descriptions go through the same rendering as the product page, so `{{widget}}`, `{{block}}` and `{{media}}` directives and Page Builder content arrive rendered. CMS pages are rendered the same way as the storefront renders them, blocks and widgets included.

- **Base prices** (`current_price`, `regular_price`) are what a guest sees on the product page of the emulated store view: the NOT LOGGED IN group's group price and catalog price rules, a special price on its dates, and the store view's tax display. Prices of other customer groups and Adobe Commerce B2B customer-specific pricing stay behind login (Emporiqa can ask for a signed-in shopper's own prices, see [Customer prices action](#customer-prices-action)).
- **Tier prices** are filtered on two dimensions before they leave Magento. First, **customer group**: only tiers for all customer groups (Magento's `CUST_GROUP_ALL = 32000`) and for NOT LOGGED IN (what a guest pays) are included, so wholesale, VIP, and any other group-bound tier is dropped. Second, **website scope**: only tiers scoped to the emulated store's website (or marked "All Websites", `website_id = 0`) are included, so tiers belonging to another website in a multi-website install are dropped.
- **Fixed product taxes** (Magento's FPT, such as an eco fee) are not part of the synced prices or of the Customer prices action, so for such a product the chat names the price without the fee. The chat's cart includes it, as your cart page does.
- **Bundles** are sent with the lowest price a shopper can pay for all required options. When the cheapest product of a required option is sold out and the bundle can still be bought with another one, the sync still counts the cheapest, so the chat can name a lower price than the product page until that product is back in stock.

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

All endpoints use same-origin session cookies for identity. No API tokens needed. One request can add at most 50 items; send more in several requests.

The POST (mutation) endpoints are CSRF-protected with a double-submit token: send `Content-Type: application/json` and an `X-Emporiqa-Form-Key` header whose value matches the request's `form_key` cookie. The widget's cart handler does this for you, and because only same-origin code can read the cookie, cross-origin pages cannot forge cart mutations.

```json
POST /rest/V1/emporiqa/cart/add
Content-Type: application/json
X-Emporiqa-Form-Key: <value of the form_key cookie>

{"items": [{"variation_id": "42", "quantity": 2}]}
```

`update` takes `{"product_id": "40", "variation_id": "42", "quantity": 3}` and `remove` takes `{"product_id": "40", "variation_id": "42"}`: send both IDs as the cart's item gives them. `variation_id` finds the line; `product_id` only decides when several lines fit, such as a variation chosen on its configurable product and the same variation added on its own. When no line fits, or more than one is left (the same product twice with different options), nothing changes and the answer is `Item not found in cart`. Every endpoint answers with `success`, a `cart` object holding `items`, `item_count`, `total` and `currency`, and a `checkoutUrl`. Each item carries `product_id`, `variation_id`, `name` (with the chosen options, such as "Jacket - Blue / XL"), `quantity`, `unit_price`, `image_url`, and `product_url`. `unit_price` is the price the cart page shows, in the cart's currency: with tax when the store view shows cart prices including tax, or both prices (Stores > Configuration > Sales > Tax > Shopping Cart Display Settings). A fixed product tax (FPT) is included as on the cart page, so not when the store shows cart prices without it.

**Products that need a choice** (a bundle, or a product with required custom options) can't be added from the chat: the shopper picks the options on the product page. Once in the cart, they can be changed and removed from the chat.

## Order status rule

`POST /rest/V1/emporiqa/action/orderstatus` (and `/rest/V1/emporiqa/action/verify` for the address check), on Magento's REST API, so it answers where Magento's storefront is switched off too. The base, `rest/V1/emporiqa/action/` on the default store view's secure link address (without a store code), is the **Order status address** on the configuration page and is sent to Emporiqa at connect. The module answers these routes itself, so the signed body and its signature header reach Emporiqa exactly as signed. The storefront routes of 1.4.0 (`/emporiqa/action/orderstatus`, `/verify`, `/customerprices`, `/customerinfo` since 1.4.2 and `/ordersbyemail` since 1.5.0) still answer, for stores whose rule was set up with them; reconnecting moves the store to the REST address. Requests are signed with per-purpose keys derived from the connection secret (`X-Emporiqa-Action-Signature`, valid for 5 minutes, either secret accepted while you change it) and every answer is signed back (`X-Emporiqa-Response-Signature`, with the module version in `X-Emporiqa-Plugin-Version`). Only orders of the enabled store views are found; a guest gives the order's email, a signed-in customer only the order number. An unknown order and a wrong email get the same `not_found`. Lookups are limited per order number and per email (10 per 10 minutes) and per store (300), and a repeated `request_id` gets the same answer for 10 minutes.

A found order answers with its status (`status_code`, `status_label`, `placed_at`, `tracking`) and its contents: `order_number`, `customer_name`, `currency`, `items` (up to 50: `name`, `sku`, `quantity`, `unit_price`, `total_price`, `variant` such as "Blue / XL"), `totals` (`subtotal`, `shipping`, `tax`, `discount` as a positive amount taken off, `total`), `payment_method`, `payment_status` (read from the paid and refunded amounts: paid, partially paid, pending, refunded, partially refunded), `shipping_method`, `shipping_address` and `billing_address` (`name`, `company`, `address1`, `address2`, `postcode`, `city`, `region`, `country` as an ISO code, `phone`). Amounts are numbers in the order's currency, with or without tax as the store view's sales display shows them (Stores > Configuration > Sales > Tax > Orders, Invoices, Credit Memos Display Settings); `tax` is informational and already in `total` when prices include tax. Keys the order has no value for are left out (a virtual order has no shipping keys). The customer's email and any customer or internal id are never sent back. Magento has no order fees, delivery time or expected delivery date of its own, so `fees`, `delivery_time` and `estimated_delivery` are not sent.

The `emporiqa_order_status_data` event (with `order` and `transport`) runs after all of this is filled, so an observer can change any key. Put your own fields under `extra` (string keys; strings, numbers, booleans, or nested objects and lists up to 3 levels; Emporiqa keeps 30 keys and 500 characters per string):

```php
public function execute(\Magento\Framework\Event\Observer $observer): void
{
    $transport = $observer->getData('transport');
    $data = $transport->getData('data');
    $data['extra']['gift_message'] = (bool) $observer->getData('order')->getGiftMessageId();
    $transport->setData('data', $data);
}
```

## Customer prices action

`POST /rest/V1/emporiqa/action/customerprices` (the 1.4.0 storefront route `/emporiqa/action/customerprices` still answers), signed and answered like the Order status rule, for Emporiqa to quote a signed-in shopper their own prices. The request names the customer (from the signed-in customer token Emporiqa verified), up to 20 synced product ids (`product-123`, `variation-456`), and the channel, language, currency and country. Magento computes the prices as that customer in the matching store view: group prices, tier prices and catalog price rules of their customer group, special prices on their dates, and tax for their group's tax class and default address, shown with or without tax as the store view shows them. Products they cannot open there are left out (`found` with an empty `products` when none is left), and an unknown customer gets `not_found`. The answer holds prices only (`current_price`, `regular_price`, `price_incl_tax`, `price_excl_tax`, `tier_prices`, `prices_include_tax` per product and variation, and `variations` for a configurable product), product-level only: cart price rules and coupons are not included. Limited per customer (30 per 10 minutes) and per store (600). Nothing is saved and no cart is touched.

## Customer info action

`POST /rest/V1/emporiqa/action/customerinfo` (also `/emporiqa/action/customerinfo` on the storefront), signed, replayed and limited like customer prices: per customer (30 per 10 minutes) and per store (600), counted apart from customer prices. Emporiqa asks it who a signed-in shopper is, so "Where is my order?" is answered with their newest order without asking for a number, and their email is filled in for your rules. The request names only the customer, from the signed-in customer token Emporiqa verified (`customer.id`); without one it is `rejected` (`missing_field`), and an unknown customer, or one of a website with no enabled store view when accounts are per website, gets `not_found`.

A found customer answers with `customer` (`name`, `first_name`, `last_name`, `email`, from the customer account, never from an order; empty ones left out) and `orders`: up to 10 of the account's own orders in the enabled store views, newest first, each with `order_number` (the increment ID), `placed_at` (ISO 8601), `status_code` (the same codes as Order status), `status_label` (your store's wording), `total` (the grand total) and `currency` (the order currency). Guest orders placed with the same email are not included, nor are carts. Nothing else is sent: no address, phone, customer group or internal ID.

The `emporiqa_customer_info_data` event (with `customer`, `orders` and `transport`) runs after this is built, so an observer can change or remove any key, or add its own under `extra` (the same limits as Order status):

```php
public function execute(\Magento\Framework\Event\Observer $observer): void
{
    $transport = $observer->getData('transport');
    $data = $transport->getData('data');
    unset($data['customer']['email']);
    $data['extra']['loyalty_tier'] = $observer->getData('customer')->getCustomAttribute('loyalty_tier')?->getValue();
    $transport->setData('data', $data);
}
```

## Orders by email action

`POST /rest/V1/emporiqa/action/ordersbyemail` (also `/emporiqa/action/ordersbyemail` on the storefront), signed and replayed like customer info, so your team sees a customer's orders next to their email in Emporiqa. Emporiqa calls it only when the store's owner has switched it on there. The request names one email address (`email`), the earliest date (`placed_after`, `YYYY-MM-DD`; anything more than two years back counts as two years) and how many orders (`limit`, 1 to 10, 10 when absent); without an email or a date it is `rejected` (`missing_field`), and a malformed one is `rejected` (`invalid_field`).

It answers `orders`: up to 10 orders placed with that address in the enabled store views since that date, newest first, guest and account orders alike, each with `order_number`, `placed_at`, `status_code`, `status_label`, `total` and `currency` as in customer info; `not_found` when there are none. These are exactly the orders Order status opens with that email: the order's email must equal the address, case aside, never a partial match, and `%` or `_` in it are plain characters. Nothing else is sent: no name, address, customer ID or the email itself, and there is no event to add fields. Limited per email (10 per 10 minutes) and per store (300), counted apart from Order status.

### An index for shops with many orders

Magento 2.4.9 and earlier have no index on the order's email, so each lookup reads the orders of the last two years one by one. With a few thousand orders that takes milliseconds. Once those two years run into the hundreds of thousands of orders, or the lookup shows up in your slow query log, add the index yourself. The module does not add it: `sales_order` is your busiest table, and when and how it changes is for you or your agency to decide.

In a module of your own, declare it in `etc/db_schema.xml` and run `bin/magento setup:upgrade`:

```xml
<table name="sales_order" resource="sales">
    <index referenceId="SALES_ORDER_CUSTOMER_EMAIL_CUSTOMER_IS_GUEST_STORE_ID" indexType="btree">
        <column name="customer_email"/>
        <column name="customer_is_guest"/>
        <column name="store_id"/>
    </index>
</table>
```

Add the same name under `sales_order` > `index` in that module's `etc/db_schema_whitelist.json` (or generate it with `bin/magento setup:db-declaration:generate-whitelist --module-name=Vendor_Module`). Without a module, run the plain SQL (with your table prefix, if you use one); `setup:upgrade` leaves an index it did not declare alone:

```sql
ALTER TABLE sales_order ADD INDEX SALES_ORDER_CUSTOMER_EMAIL_CUSTOMER_IS_GUEST_STORE_ID (customer_email, customer_is_guest, store_id);
```

MySQL 5.6 and later and MariaDB build it while orders keep coming in, but on a large table it takes a while: run it at a quiet hour. Uninstalling this module leaves the index in place.

## Widget

The widget is embedded automatically on all frontend pages for enabled store views. It loads three plain scripts: `emporiqa-widget-loader.js`, which injects the embed script, `emporiqa-cart.js`, which provides `window.EmporiqaCartHandler`, and `emporiqa-customer-token.js`, which hands a signed-in customer's token to the chat when it opens. The token is never in the page or the widget URL: it comes from the uncached `POST /emporiqa/token`, so a full-page cache or a server log never holds it. The page gets no inline JavaScript; the configuration travels in a `data-emporiqa-config` attribute, which keeps the widget compatible with a strict Content Security Policy.

**Themes:** works on Luma-based themes and on **Hyvä**. On Luma the token script reads the `emporiqa` customer section (signed in or not) through RequireJS (`Magento_Customer/js/customer-data`); on Hyvä, which has no RequireJS, it reads the same section from the `private-content-loaded` event, and the cart handler refreshes the mini cart after an in-chat cart change by dispatching `reload-customer-section-data`. No Hyvä compatibility module is needed.

Parameters are set for you:

| Parameter | Source |
|-----------|--------|
| `store_id` | Configuration |
| `language` | Current store view language mapping |
| `currency` | Current store currency |
| `channel` | Magento website code (always sent) |

### Open the chat from your pages

Once the module is connected, **Put the chat on your pages** on the configuration page (**Stores > Configuration > Emporiqa > Chat Assistant**) gives you three snippets to paste into your content, each with a Copy button:

```html
<a href="#emporiqa=Is it waterproof?" class="emporiqa-ask">Is it waterproof?</a>
<a href="#emporiqa" class="emporiqa-ask">Chat with us</a>
<div class="emporiqa-inline"></div>
```

The first opens the chat with its question, the second opens the chat, and the third shows the chat inside the page instead of in the corner (give the div a height, or it is at least 560px tall). A Page Builder **HTML Code** element keeps all three, in a CMS page, a CMS block or a product description; without Page Builder, click **Show / Hide Editor** and paste into the HTML. To show one on every product page, put it in a CMS block and add the block under **Content > Widgets** (type **CMS Static Block**, displayed on **All Product Types**). A question is sent straight away once your store is listed under Site lock in Emporiqa (**Settings > Security**); otherwise it is filled in for the shopper to send. The snippets need no inline JavaScript, so they work under Magento's Content Security Policy and on Hyvä. The module adds nothing to your storefront by itself. More options: [Open the chat from your page](https://emporiqa.com/docs/widget-embedding/#open-from-page).

## When Magento does not render your storefront

Some stores keep Magento for the catalog and orders but show shoppers a separate frontend on another address, with Magento's own storefront switched off. Connect and sync work as on any store: they run in the admin, from cron and from the message queue. Magento's pages do not add the chat for you there, so your frontend developer sets up the rest, in this order.

**1. Storefront base URL.** Under Stores > Configuration > Emporiqa > Chat Assistant > Storefront address, per store view, enter your frontend's address. Product and CMS page links in the chat, and the cart's product links, then take it instead of Magento's, with Magento's path kept as it is (URL key, URL suffix, category path, so a product `https://m2.example.com/blue-chair` becomes `https://www.example.com/blue-chair`). Your frontend must open products and pages at those same paths. A product without a URL rewrite gets no link at all, since `catalog/product/view/id/…` only exists on Magento's storefront. Links to Magento's pages inside descriptions, specs and CMS page texts take the new address too. Images and links to files (`media/`, `static/`, downloads, a `.pdf`) stay on Magento. If your frontend does not show Magento's CMS pages, turn off **Sync CMS Pages**. Then run Sync Products and Sync Pages.

**2. Embed code.** Add the [embed code](https://emporiqa.com/docs/widget-embedding/) to every page of your frontend. `language` must be the store view's full locale in lowercase with a hyphen: `en-us` for `en_US`, `de-de` for `de_DE`. A short code such as `en` loads the chat, but it finds no products. Use the store view's currency as `currency` and its Magento website code as `channel`. `bin/magento emporiqa:test-connection` prints the exact languages and channels your shop sends, for one of your products. If **Site lock** in Emporiqa (**Settings > Security**) lists domains, add your frontend's.

```html
<script async crossorigin="anonymous" src="https://emporiqa.com/chat/embed/?store_id=YOUR_STORE_ID&language=en-us&currency=EUR&channel=base"></script>
```

On product pages, a schema.org `Product` block (JSON-LD, with at least `name` and `sku`) lets the chat know which product the shopper is looking at.

**3. Token address.** The chat learns who is signed in from a signed customer token. Without it every shopper is a guest: Order status asks for the order's email, and the chat quotes public prices. `POST /rest/V1/emporiqa/token` on Magento answers `{"token": "..."}` for the customer whose Magento customer token (the one your frontend gets at sign-in, over REST or GraphQL) is in the `Authorization` header. A guest or an expired customer token gets a 401, and admin and integration tokens get no customer token.

Magento sends no CORS headers, so a browser on your frontend's domain cannot read that answer. Call it from your frontend's server and serve the result on your own domain, for example with Express:

```js
app.post('/api/emporiqa-token', async (req, res) => {
  const customerToken = req.session.magentoCustomerToken; // wherever you keep it
  let token = '';
  if (customerToken) {
    try {
      const answer = await fetch('https://m2.example.com/rest/default/V1/emporiqa/token', {
        method: 'POST',
        headers: { Authorization: `Bearer ${customerToken}`, Accept: 'application/json' },
        signal: AbortSignal.timeout(5000),
      });
      if (answer.ok) {
        token = (await answer.json()).token;
      }
    } catch (error) {
      // Magento is slow or unreachable: the chat carries on as for a guest.
    }
  }
  res.set('Cache-Control', 'no-store, private').json({ token });
});
```

`default` is the store view code; use the shopper's, since a customer of another website is refused when accounts are per website. Never cache or log the token. The connection secret stays in Magento: your frontend never needs it.

**4. Token script.** Copy `view/frontend/web/js/emporiqa-customer-token.js` from this module to your frontend and load it before the embed code. It needs one setting and nothing else from Magento (no RequireJS, no Hyvä). Copy it again when you update the module.

```html
<script>window.emporiqaConfig = { tokenUrl: '/api/emporiqa-token' };</script>
<script src="/js/emporiqa-customer-token.js"></script>
```

It asks your address when the chat opens and keeps the answer for at most five minutes. A signed-in shopper then gives only the order number for Order status and sees their own prices.

If your frontend sends a Content Security Policy, allow `https://emporiqa.com` in `script-src`, `connect-src` and `frame-src`, `'unsafe-inline'` in `style-src` (the chat adds its layout in a `<style>` tag) and `blob:` in `media-src` (its notification sound). Put the `window.emporiqaConfig` line in a file of its own, or give its `<script>` your nonce.

**5. Sign-in and sign-out.** When a shopper signs in, signs out or changes account without a page load, dispatch this event once your server knows the new state:

```js
window.dispatchEvent(new Event('emporiqa:customer-changed'));
```

Dispatch it only when the customer really changed: it clears a signed-in customer's conversation from the chat. The script takes the previous customer's token from the chat at once, asks your address again and hands the chat the new token, or an empty one for a guest. An answer to an earlier request is ignored, so it cannot bring the previous customer back. Without the event the chat can go on showing the previous customer's prices after a sign-out. Other open tabs do not hear it: dispatch it there too if your frontend shares sign-outs between tabs.

**6. Order status rule.** Add it in Emporiqa as on any store (see [Connect and sync](#connect-and-sync)). Emporiqa calls it, and the customer prices, on Magento's REST API (`/rest/V1/emporiqa/action/`), so `/rest/` must be reachable from the internet.

**7. Test Connection.** Run it on the Sync Dashboard or with `bin/magento emporiqa:test-connection`. It opens one product link per enabled store view (at most three) and the module's Order status address (`/rest/V1/emporiqa/action/verify`), and warns when they answer 404. The Sync Dashboard shows the same warning, from a check cached for a day (changing a Storefront base URL or flushing the configuration cache clears it). The check runs from the admin only, never on a shopper's request. It does not test your token address: sign in on your frontend, open the chat and ask for a product's price or for your last order.

**8. Sales from the chat.** The chat keeps its conversation ID in the `emporiqa_sid` cookie on your frontend's domain, and the module reads it from the request that places the order. When your server places orders on Magento, send that cookie along. Without it the order still reaches Emporiqa, but it is not counted as a sale from the chat. For example, with GraphQL:

```js
const sid = (req.headers.cookie || '').match(/(?:^|; )emporiqa_sid=([\w.-]+)/)?.[1];
await fetch('https://m2.example.com/graphql', {
  method: 'POST',
  headers: {
    'Content-Type': 'application/json',
    ...(sid && { Cookie: `emporiqa_sid=${sid}` }),
  },
  body: JSON.stringify({ query: placeOrderMutation, variables: { cartId } }),
});
```

**The cart in the chat.** This module's cart script needs Magento's own pages. One-click Connect switches **Let the chat add to cart** on in Emporiqa (**Settings > Integration**), so switch it off, or every add to cart in the chat ends in an error. To offer it, write your own `EmporiqaCartHandler`: [Cart Handler](https://emporiqa.com/docs/widget-embedding/#cart-handler).

## Pricing

The module is free. Emporiqa is a paid service, billed per conversation with no monthly fee: every store starts with signup credit, and no card is needed to sign up. The help desk is included, with every team member and no seat fees. Pricing: [emporiqa.com/pricing/](https://emporiqa.com/pricing/?utm_source=magento&utm_medium=readme)

Emporiqa also works with WooCommerce, PrestaShop, Drupal Commerce, Sylius, and Shopware 6, and with any store through the webhook API. One account and dashboard runs across all of them.

## Support

Email support@emporiqa.com, or start from the [Magento documentation](https://emporiqa.com/docs/magento/). Emporiqa is built and run by Rosel Group LTD, an EU software company in Sofia, Bulgaria, founded by Rosen Hristov, a former agency CTO. We work with every store ourselves, before and after the sale.

## License

MIT. See [LICENSE](LICENSE.txt) for details.
