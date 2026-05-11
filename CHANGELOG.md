# Changelog

All notable changes to the Emporiqa Magento 2 module will be documented in this file.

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
