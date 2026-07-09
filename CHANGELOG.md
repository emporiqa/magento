# Changelog

All notable changes to the Emporiqa Magento 2 module will be documented in this file.

## [1.2.1] - 2026-07-09

### Security

- **Full syncs can no longer delete valid remote items after a partial failure.** `sync.complete` marks items unseen in the session as deleted on the Emporiqa side, but it was sent whenever a session ID was present — so one failed batch (a transient 5xx/429, a network drop, or a 400 on one malformed product) silently wiped the remaining, still-existing items from the Emporiqa index. The admin Sync dashboard now tracks failed batches and skips session completion when any batch errored (or when nothing synced), telling the merchant to re-run the sync; the guard is also enforced **server-side** in the `emporiqa/sync/run` controller via per-session error/synced counters in the cache, so a bypassed or buggy client cannot finalize a broken session. The `emporiqa:sync:products` and `emporiqa:sync:pages` CLI commands apply the same guard (`emporiqa:sync:all` inherits it). Mirrors the Drupal module's 1.0.31 fix.
- **Guest carts are now CSRF-protected.** All `/V1/emporiqa/cart/*` mutation routes are `anonymous` webapi resources that identify the customer purely by session cookie, so a cross-origin page could tamper with any visitor's cart via CORS-simple form POSTs (`clearCart` needed no body at all, and `addItems` decoded JSON regardless of Content-Type). The endpoints now require the `X-Emporiqa-Form-Key` header to match the same-origin `form_key` cookie (double-submit token; the widget JS mints the cookie exactly like Magento's own form-key-provider when a fully-cached page hasn't set it), and reject non-JSON content types as defense in depth. Read-only GET routes are unchanged.

### Fixed

- **Decimal order/cart quantities are no longer truncated.** Magento stores quantities as `decimal(12,4)`, but the `order.completed` webhook (both observers), the order-tracking response, and every cart operation cast them to `(int)` — an item sold by weight as 1.5 kg was reported (and re-added to carts) as quantity 1, and 0.5 became 0. Whole quantities remain integers; fractional ones keep their decimals.
- **The chat widget now appears without a manual cache flush after connecting.** One-click Connect and the welcome form cleaned only the `config` cache, so storefront pages cached before the connection (with an empty widget block baked into both the full-page and block_html caches) kept serving without the widget. Both flows now clean the `full_page` and `block_html` caches too.
- **A webhook payload that can't be JSON-encoded (e.g. invalid UTF-8 in product data) no longer throws out of `sendBatchEvents()`/`dryRun()`.** The `JsonException` escaped to sync/CLI/queue callers that expect a boolean; it is now caught and surfaced as a normal failed send with a friendly `getLastError()` reason.

## [1.2.0] - 2026-06-05

### Added

- **Four new product content fields on every full product event** (`product.created` / `product.updated`), present on the parent payload and on each variation/child payload (not on the lightweight `product.availability` event):
  - `max_order_quantities`: per-channel dict `{channel_key: int|null}`, sourced from the stock item's `max_sale_qty` via the stock registry. `null` means no limit (mirrors the existing `min_order_quantities` shape).
  - `available_for_order`: bool — true when the product is enabled **and** its visibility is not "not visible individually". A product hidden from catalog and search has no public buy path, so the chat assistant won't offer it.
  - `condition`: string|null — optional product condition read from a custom/EAV attribute named `condition` (option label preferred), `null` when absent. Magento core has no condition concept.
  - `is_virtual`: bool — true for `virtual` and `downloadable` product types (non-shippable).
- **Lightweight `product.availability` event for stock-only changes.** When only stock quantity / in-stock status changes (admin inventory grid, REST/MSI source item save, CSV import, credit-memo return-to-stock, order checkout/cancel/shipment), the module now emits a tiny `product.availability` event instead of rebuilding the entire product. The payload carries only `identification_number`, `sku`, per-channel `availability_statuses`, and per-channel `stock_quantities` — same channel keys and status mapping as the full product event, so it overwrites exactly those fields. This saves the merchant's server the cost of reformatting names, descriptions, prices, categories, images, and attributes on every stock tick. Both legacy CatalogInventory (`cataloginventory_stock_item_save_after`) and MSI (`SourceItemsSaveInterface`) paths are covered, as is the deferred order-driven stock queue. Content changes still send the full `product.updated` event. A per-request `ProductSyncRegistry` (marked on `catalog_product_save_before`) guarantees mutual exclusivity: a product already going out with a full update this request never also emits a stock event.

### Fixed

- **Ordering one variation re-synced the parent and every sibling variation.** `OrderStockSyncObserver` collected both the configurable parent item and its child, and `formatAvailability()` on the parent fans out to a parent event plus every child (`formatAvailabilityConfigurable`). So buying a single variant emitted 8 availability events (parent + 6 siblings + the bought variant) when only one variant's stock moved. The observer now collects **only the ordered child variation(s)** for configurable/bundle items; Emporiqa derives the parent's aggregate from its variations at read time, so a single `variation-{id}` event is sufficient and minimal.
- **MSI salable quantity was not being sent — the webhook reported the source/legacy qty instead.** The `GetSalableQuantityDataBySku` proxy was injected via a `mixed` constructor argument bound by name in `di.xml`; once another constructor parameter was added ahead of it, Magento silently stopped applying that named argument and the formatter fell back to the legacy stock quantity. So an order created an MSI reservation (salable 8→7) but the webhook still sent 8 — Emporiqa never saw the decrement until shipment. The proxy is now injected **by type** (`?SalableQtyProxy`), independent of argument order, so availability and full-product events carry the true salable quantity (reservation-aware).
- **Saving a configurable variation directly leaked a phantom standalone `product-{id}` into Emporiqa.** `format()` only special-cased products that are *themselves* configurable; a simple product that is a configurable **child** fell through to the standalone path and was emitted as a top-level `product-{childId}` record (flagged `available_for_order: false`, since variations are "Not Visible Individually"). This happened on any direct child save — e.g. editing a variation's stock in Advanced Inventory — producing a duplicate of the real `variation-{childId}` and a not-orderable phantom in search. `format()` now detects a configurable child (via `getParentIdsByChild()`) and re-syncs the **parent** instead, so the child only ever appears as `variation-{childId}` under `product-{parentId}`; the lightweight `product.availability` path likewise emits `variation-{childId}` rather than `product-{childId}`. Full catalog sync was never affected (it filters out Not-Visible products).
- **Every configurable variation was flagged `available_for_order: false`, hiding the product from chat.** `available_for_order` ran each child variation through the same visibility check used for standalone products, but a configurable's children are always "Not Visible Individually" in Magento (shoppers buy them through the parent) — so every variation came out not-orderable. Emporiqa then treated the configurable as having no purchasable buy-path (`cart_tools` returns `not_available_for_order`) and dropped it from results. A variation is now `available_for_order` whenever it is enabled, ignoring its (always-hidden) individual visibility; the parent keeps the full visibility-aware check. Matches the WooCommerce and Sylius reference integrations, which flag variations orderable.
- **Availability could be reported wrong right after a stock change (legacy CatalogInventory path).** `ProductFormatter::getStockInfo()` gated availability on the denormalized `is_in_stock` flag, which Magento can update separately from (and a beat after) the quantity — so at the moment the stock-change observer fires, a just-sold-out product could still read in-stock (reported `available`) and a just-restocked one still out-of-stock (reported `out_of_stock` with quantity > 0). For managed stock, availability is now derived from the live quantity + backorders; the `is_in_stock` flag is only used for unmanaged stock (which has no quantity). The MSI path was already quantity-based and unaffected. Mirrors the same fix in the WooCommerce plugin.
- **Configurable parent with only backorder-able children was reported `available` instead of `backorder`.** Both the full product event (`formatConfigurable()`) and the lightweight `product.availability` event (`formatAvailabilityConfigurable()`) collapsed a child's `backorder` status up to `available` when aggregating the parent. A configurable product whose children are all out of stock but backorder-enabled is still sellable, but labelling it `available` overstates immediate availability. The parent now aggregates with a three-state ladder — a plainly `available` child wins outright; otherwise a `backorder` child surfaces the parent as `backorder`; only when every child is out of stock does the parent fall to `out_of_stock`. This matches the PrestaShop and WooCommerce reference aggregation, so all integrations label a backorder-only configurable/variable product identically, and the full event and the lightweight event now agree for every product shape.

## [1.1.1] - 2026-05-26

### Added

- `min_order_quantities` per-channel dict is now sent on every product and variation payload, sourced from the stock item's `min_sale_qty` (clamped to >=1). Matches PrestaShop v1.1.2. The chat assistant respects per-product minimum order quantities when adding items to the cart.
- Friendly error reasons surface in every operator-triggered flow. `WebhookClient` now exposes `getLastError()` + `buildFriendlyError()`, extracting `error` / `detail` / `message` / `errors[0]` / `hint` from the Django response body (with `"HTTP <code>: <snippet>"` fallback for non-JSON 5xx responses). The CLI sync commands print the actual reason per failed batch instead of just an error count; the admin Sync Products / Sync Pages buttons show the reason inline in the dashboard log; the queue consumer's RuntimeException now includes the reason so it lands in `queue_message_status.exception`.
- Sync Dashboard banner: when messages have been stuck in `queue_message_status` for more than 5 minutes (status NEW / IN_PROGRESS / ERROR / RETRY_REQUIRED), a yellow banner shows the count, age, and the exact CLI commands to fix it. Catches the "Magento cron is broken" or "consumer isn't in `env.php` allowlist" failure modes at the place the merchant will actually look.
- "Send my catalog" on the post-connect welcome card now syncs **both** products and CMS pages (was products-only). Skips either step if the corresponding sync toggle is disabled in Configuration.
- Page Builder CSS noise (`<style>` / `<script>` / `<noscript>` blocks, HTML comments) is stripped from product and CMS page descriptions before they're sent. Without this, Magento Page Builder's inline `<style>` rules ended up concatenated with the visible copy in the synced description ("#html-body [data-pb-style=…]{…}Product copy here"). The structural HTML (paragraphs, headings, lists) is preserved so Emporiqa's downstream chunker can use it.
- README: new "Keeping your catalog in sync" section documenting the cron requirement and when to trigger a manual full resync (new store view / language / currency, category rename, tax rule change, catalog price rule change, brand attribute change, bulk imports).

### Fixed

- **One-click Connect produced credentials that always failed HMAC verification on the server.** `ConnectService::persistCredentials()` wrote the webhook secret to `core_config_data` via `configWriter->save()`, which bypasses the `Magento\Config\Model\Config\Backend\Encrypted::_beforeSave()` encryption step. But every read through `scopeConfig` still ran `_afterLoad`, decrypting the plaintext into ~48 bytes of binary garbage, so every signed webhook hit Django's verifier with the wrong key and got "Invalid connection secret" / HTTP 401. Fix: encrypt the secret via `EncryptorInterface->encrypt()` before saving, so the auto-decrypt on read returns the original plaintext. Same pattern as Magento's system config form. Merchants who connected on a 1.1.0 build need to reconnect, or the operator can encrypt the existing stored value in place via `EncryptorInterface->encrypt()`.
- **Fatal error on the Connect / Connect Callback admin routes.** Both controllers declared `private ManagerInterface $messageManager` via PHP 8 constructor promotion, which narrowed the visibility of the parent `Magento\Backend\App\Action::$messageManager` (already `protected`). PHP refused to load the class with `Access level to ... must be protected or weaker`. Removed the redeclaration; `$this->messageManager` is inherited from the parent Action via Context.
- Admin Sync init no longer reports success when the `sync.start` round-trip to Emporiqa fails. Previously the merchant got a green "Started" toast even when the session never opened on the Emporiqa side; now the init step aborts with the friendly reason.

### Changed

- **Single Dashboard URL adapts to the merchant's state.** When not connected, the dashboard renders a Welcome hero with a 3-step expectation preview ("click Connect, sign in or sign up free, pick the store to link, credentials saved automatically") and the primary Connect CTA. When connected, it renders the existing sync UI. The OAuth callback lands on the same URL with the green "Connected" card primed on success, or inline error on failure. No new admin route, no menu changes beyond the label.
- **Menu item renamed** from "Sync Dashboard" to just "Dashboard" — accurate for both the welcome and the sync states.
- **Brand Attribute promoted out of Advanced.** It now lives under General Settings next to the other crucial setup fields. The label comment was strengthened to flag it as important (vs. the previous "optional" framing). Existing `emporiqa/sync/brand_attribute` config path preserved via `<config_path>`, so saved values carry over.
- **Order Tracking URL field is hidden until the merchant is connected.** The URL needs an Emporiqa dashboard to be pasted into — showing it pre-connection was confusing noise. Reappears automatically once Store ID and Connection Secret are saved.
- **Configuration page Connect block tightened.** Replaced the misleading "Before you connect (optional)" field-state list with the same 3-step preview used on the Welcome page. The block now reads as a clear primary action instead of a description with a buried button.
- **Test Connection result is a single line** (`✓ Connected` on success, `Connection failed: HTTP <code>: <reason>` on failure), matching the PrestaShop and WooCommerce admin UX. Removed the verbose per-field dry-run validation table from the admin panel; the CLI `bin/magento emporiqa:test-connection` still prints the full detailed dry-run for developers. The dry-run endpoint also runs the response body through `buildFriendlyError()` now, so 401 / 404 / 429 / 5xx surface the actual server reason instead of a bare status code.
- **Welcome card asks for two pre-flight choices before Connect.** "Store views to sync" (multiselect) and "Brand attribute" (dropdown) sit above the Connect button, so the merchant commits the catalog-shape decisions before the OAuth round-trip rather than discovering them later in Configuration. Form posts to a small `emporiqa/welcome/save` controller that persists and flushes config cache before handing off to `emporiqa/connect/initiate`.
- `ConnectService::persistCredentials` now explicitly invalidates the config cache and reinits `scopeConfig` after writing the new credentials. Without this, the immediate post-OAuth-redirect dashboard load could still read stale (unset) values from cache and render the welcome hero for one request even though credentials were persisted.

### Removed

- The "Enabled" Yes/No toggle under Stores > Configuration > Emporiqa > General Settings. The module is now considered active when both Store ID and Connection Secret are set, matching PrestaShop and WooCommerce. Merchants who previously set Enabled=No will be re-enabled silently on upgrade; to pause the module without uninstalling, either clear the Store ID or disable via `bin/magento module:disable Emporiqa_ChatAssistant`.
- The "Emporiqa base URL" admin field under Advanced. The base URL now resolves from `env.php` (`system/default/emporiqa/advanced/base_url`) if set, otherwise the production default `https://emporiqa.com`. Staging or self-hosted overrides should use the env variable; the admin field was a dev-leak that the typical merchant never needed to touch. The previously saved value remains in `core_config_data` (still read by `ConnectService::baseUrl()`) until manually cleared.
- Obsolete `XML_PATH_ENABLED` constant and the post-handshake `configWriter->save(XML_PATH_ENABLED, '1')` line in `ConnectService` — both became dead code once the explicit toggle was removed.

## [1.0.3] - 2026-05-11

### Fixed

- Tier prices in the product sync webhook are now filtered to the public catalog. Tiers bound to a specific Adobe Commerce B2B customer group are dropped — only the all-customer-groups tier (`CUST_GROUP_ALL`) is exposed. Tiers scoped to a different website in a multi-website install are also dropped; the emulated store's website and global ("All Websites") tiers are kept.
- Configurable parent prices are no longer double-converted on store views whose display currency differs from the base currency. Magento's `Configurable\Price::getFinalPrice()` returns the value already converted to the display currency, so the formatter now reverses that to the base currency before applying its own per-currency rate, producing correct USD/EUR entries for the same parent.
- Configurable variations are re-fetched per emulated store view when formatting the variation event. Previously the child product was loaded once globally via `getUsedProducts()`, so its tier prices and store-scoped attributes were stale across channels with different websites or currencies — under website-scoped pricing this caused all tier prices to disappear from non-default channels.

## [1.0.2] - 2026-04-15

### Changed

- Renamed "Webhook Secret" to "Connection Secret" in the admin UI for clarity. The config key (`emporiqa/general/webhook_secret`) is unchanged, so existing installations keep working without reconfiguration.
- Order tracking is always enabled and always verifies the billing email. Removed the "Order Tracking Enabled" and "Require Email Verification" admin toggles.
- Cart operations are always enabled. Removed the "Cart Operations Enabled" admin toggle (and the now-empty Widget Settings section).
- Moved the read-only "Order Tracking URL" field into the General Settings group and removed the now-empty Order Tracking section.
- Merged "Sync Settings" into "Advanced". Sync Products, Sync CMS Pages, and Brand Attribute now live under Advanced alongside Webhook URL and Batch Size. Product and page sync remain enabled by default. Storage paths for these fields (`emporiqa/sync/*`) are preserved via `<config_path>`, so existing stored values carry over without migration.
- Removed the LLM provider setup banner from the Sync Dashboard and the General Settings comment — no LLM provider configuration is needed anymore.

### Fixed

- Browsers no longer autofill the admin user's saved credentials into the Store ID and Connection Secret fields (`autocomplete="new-password"` applied via a frontend model).

## [1.0.1] - 2026-03-28

### Fixed

- Queue consumer JSON round-trip: empty objects `{}` were decoded as arrays `[]` and rejected by the backend. Changed `json_decode` to preserve object types.
- Products without a brand no longer send `brands: null`. The field is omitted when no brand is set.
- Products without a description now send an empty string instead of `null`.
- Copy button on Order Tracking URL config field: moved from inline `onclick` to a `<script>` block to avoid conflicts with Magento's admin analytics JS.

### Changed

- Updated installation docs to reference the Adobe Commerce Marketplace.
- Added `Product` type hint to `CartManagement::getProductImageUrl()`.
- Added `mixed` type to `ProductFormatter::$salableQty` constructor parameter.

## [1.0.0] - 2026-02-26

### Added

- Chat widget embedding on all enabled store views with automatic language/currency/channel detection
- Product sync via webhooks (simple, configurable, and variations) with consolidated multilingual format
- CMS page sync via webhooks with per-store-view content
- In-chat cart operations (add, update, remove, clear, view, checkout) via REST API
- Order tracking API with HMAC signature verification and optional email validation
- User token generation (HMAC-signed) for authenticated customer identification
- Conversion tracking via `sales_order_save_after` observer
- Async webhook delivery via Magento DB message queue (`emporiqa.webhook.send`)
- Admin sync dashboard with progress tracking (Emporiqa > Sync Dashboard)
- CLI commands: `emporiqa:sync:products`, `emporiqa:sync:pages`, `emporiqa:sync:all`, `emporiqa:test-connection`
- Sync session management (start/complete) with stale entity cleanup
- Multi-Source Inventory (MSI) support with automatic fallback to legacy CatalogInventory
- Configurable brand attribute mapping
- Automatic sales channel derivation from Magento website structure
- CSP whitelist for Emporiqa domains
- i18n translation support (en_US)
- ACL resources for admin access control
- Unit tests for Config, PageFormatter, ProductFormatter, WebhookClient, and ProductSaveObserver
