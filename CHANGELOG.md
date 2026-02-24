# Changelog

All notable changes to the Emporiqa Magento 2 module will be documented in this file.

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
