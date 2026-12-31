# Changelog

All notable changes to the Emporiqa Magento 2 module will be documented in this file.

## [1.6.1] - 2026-12-31

The chat now follows mass actions in the product grid, sizes added to or taken off a configurable product or a website, stock set through Magento's API, stock and a new configurable product's price that Magento's scheduled indexes work out after a save, options named "0", catalog price rules that start or end on a date, price changes of the parts of a bundle or grouped product, and a second price change under a catalog price rule on the same day. It knows the short description, each website's own stock, only the store's active categories, a configurable product's price with its tax where catalog prices include it, and a fixed-price bundle's price with its required options, and its cart names the chosen size or colour, includes fixed product taxes, and keeps the old amount when a shopper asks for more than the shop allows. Orders placed with the PayPal buttons of Adobe Payment Services count too, the admin accepts only emporiqa.com as Webhook URL, and `app:config:dump` leaves the Connection Secret out of `config.php`. Run a full product sync after the update so the short descriptions reach the chat.

## [1.6.0] - 2026-12-30

### Added
- **The chat can know who is signed in on a storefront Magento does not render.** `POST /rest/V1/emporiqa/token` gives your frontend's server the signed customer token of the customer whose Magento customer token it sends, so signed-in shoppers there see their own prices and give only the order number for Order status. A guest, an expired customer token, and an admin or integration token get no customer token; a customer ID in the request is ignored, and the answer is never cacheable. The README section "When Magento does not render your storefront" is now a setup checklist for your frontend developer: the embed code with the exact `language` to use, a token address that answers even when Magento does not, and what a Content Security Policy must allow.
- **`emporiqa-customer-token.js` works on pages outside Magento** with only `window.emporiqaConfig.tokenUrl` set. When a shopper signs in, signs out or changes account without a page load, dispatch `emporiqa:customer-changed` on `window`: the open chat drops the previous customer at once, then gets the new token, and a late answer about the previous customer is ignored. Luma and Hyvä storefronts, and `/emporiqa/token`, work as before.

### Fixed
- **Specs typed as text never reached the chat, so it said it did not know them.** Only attributes with options (dropdown, multiselect, yes/no) were sent. Text, text area, date and decimal attributes set to "Visible on Catalog Pages on Storefront" are now sent too, as the product page lists them under "More Information". HTML arrives as plain text, a Page Builder HTML Code element included, and a link's address is kept (a link to the admin keeps only its text); dates are in the store view's format, and decimals lose the zeros the database adds (`12.500000` is sent as `12.5`). A text over 2,000 characters is cut at a word and ends with "…". Attributes with options send the same values as before. Hidden attributes, price attributes and images are never sent as specs (README, "Which specs are sent").
- **Spec names could arrive in another store view's language.** Magento keeps an attribute's label from the store view it loaded first, so in one sync the next store views were sent that label; the names of variation options ("Color") always came in the admin's language. Each store view now sends its own, as its product page shows them.
- **A deleted variation stayed in Emporiqa as available.** Deleting one variation of a configurable product removed nothing in Emporiqa, and deleting variations together with their product removed only the product, so until the next full sync the chat could still offer the variations. A variation is now removed with the delete, and its configurable product is synced again, so the list of variations and the price range are right too.
- **A product deleted while a sync was sending it could come back.** The delete could reach Emporiqa before the sync's older copy of the product, for example when many variations are deleted at once. After each sending, the module now checks that the products still exist and removes those that do not.
- A spec whose name is only a number, such as "230", lost its name on variations.
- **The chat could change or remove the wrong product in the cart.** With a bundle in the cart and one of its products added on its own, changing or removing that product in the chat changed or removed the bundle. The chat now changes the line the shopper means: a bundle is never found by its parts, and a variation chosen on a configurable product's page is told from the same variation added on its own. When a request fits several lines, such as two bundles with different options, nothing changes.
- **The price per piece in the chat's cart was not the one on the cart page.** It was always in the shop's base currency and without tax: $92.27 instead of $100.00 in a shop that shows cart prices with tax, and €100.00 instead of €70.67 after a switch to euros. It now follows the cart page: the currency the shopper chose, and with tax when the cart shows prices including tax or both prices. The cart's total was right before too.
- **Links inside descriptions and CMS page texts ignored the Storefront base URL.** With one set, links to Magento's pages in product descriptions and CMS pages now take that address, as product links do, and so do links in specs. Links to files stay on Magento: `media/`, `static/`, downloads, and any file such as a `.pdf`. Without a Storefront base URL, nothing changes.
- **A brand kept in a text attribute never reached the chat.** The Brand attribute was read only when it was a dropdown. A text attribute's value is now sent as the brand too.
- **After an uninstall with `--remove-data` and a new install, orders from the chat were not reported.** Magento still counted the module's setup steps as done, so the two order columns were not added again. The uninstall now clears that record. If you removed an older version this way, delete the rows of `patch_list` whose `patch_name` starts with `Emporiqa`, then run `bin/magento setup:upgrade`.
- README: the versions this release was tested on, the two commands production mode needs after an install, how a storefront Magento does not render passes the conversation on when it places an order, so the order counts as a sale from the chat, and which products can't be added from the chat.

### Upgrade notes
- Run `bin/magento setup:upgrade`, then `bin/magento setup:di:compile` (production mode, or wherever `generated/metadata` exists: three classes take new constructor arguments) and `setup:static-content:deploy` in production mode, then `bin/magento cache:flush`. Nothing is migrated.
- **Run a full product sync** (Emporiqa > Dashboard > Sync Products). It also removes variations deleted before this version. With a Storefront base URL, run Sync Pages too. Without the product sync, a product gets its new specs only the next time it is saved. Emporiqa processes every product whose specs or spec names changed again, which can be most of the catalog on a technical shop, so this sync takes longer than usual. Unchanged products are skipped.
- Everything your product pages list under "More Information", except price and image attributes, can now be quoted by the chat. To keep a spec out, set its "Visible on Catalog Pages on Storefront" to No before the sync.

## [1.5.0] - 2026-12-11

### Added
- **`orders_by_email` action**, `POST /rest/V1/emporiqa/action/ordersbyemail` (and `/emporiqa/action/ordersbyemail` on the storefront), signed, replayed and answered like customer info, so your team sees a customer's orders next to their email in Emporiqa without typing an order number. It answers up to 10 orders placed with that exact email address in the enabled store views, newest first and at most two years back, guest and account orders alike: order number, date, status (the Order status codes and your store's wording), total and currency. These are exactly the orders Order status opens with that email. The address must be equal, case aside: never a partial match, and `%` or `_` in an address are plain characters. Nothing else is sent: no name, address, customer ID or the email itself. Limited per email (10 per 10 minutes) and per store (300), apart from Order status (README, "Orders by email action").
- **Every signed action answer names the module version** (`X-Emporiqa-Plugin-Version`, as on sync webhooks), the connection check (`verify`) included, so Emporiqa knows which actions your shop answers without waiting for a sync.

### Changed
- Clearer wording on the Emporiqa dashboard page and the one-click Connect steps in the admin. The Test Connection description can now be translated.
- README: the product tour link, how your team works with the chat and customer emails from the Emporiqa dashboard, and a link to the pricing page in place of the listed rates.

### Fixed
- **A failed action could write a shopper's email or order number to Magento's log**: the database error it logged quotes its query. It now logs the error's type and where it happened, nothing from the request.
- A lookup limited on a value ending in "store" (an email address on the `.store` domain, for one) was reported to Emporiqa as the store-wide limit rather than that value's.
- **The chat's cart lost its product pictures.** Only the item just added had one; every item already in the cart came without a picture, because Magento loads a cart's products without their base image. Those items now show the product's small image, or its thumbnail when it has none.
- Order status compared emails with Unicode case folding, which made a few non-ASCII characters (the Kelvin sign) equal to ASCII letters. Emails now match on ASCII case only, as Emporiqa sends them.

### Upgrade notes
- Run `bin/magento setup:upgrade`, then `bin/magento setup:di:compile` (production mode, or wherever `generated/metadata` exists: a class takes a new constructor argument) and `setup:static-content:deploy` in production mode, then `bin/magento cache:flush`. Nothing is migrated.
- Emporiqa calls `orders_by_email` only from a module that reports 1.5.0 or later, and only for stores whose owner switched it on in Emporiqa. If a firewall only lets certain `/rest/` paths through, `/rest/V1/emporiqa/action/` already covers it.
- The module adds no index for `orders_by_email`. On a shop with hundreds of thousands of orders in two years, add the one on `sales_order.customer_email` that the README describes ("An index for shops with many orders").

## [1.4.4] - 2026-11-09

### Added
- **Put the chat on your pages**, a group on the configuration page (Stores > Configuration > Emporiqa > Chat Assistant), shown once the store is connected: a question link, a link that opens the chat and a chat page, where the chat shows inside your page instead of in the corner, each with a Copy button. A click on a question link opens your AI shop assistant and sends the question; until your store is listed under Site lock in Emporiqa (Settings > Security), the question is filled in for the shopper to send. Paste them into a Page Builder HTML Code element in a CMS page, a CMS block or a product description; to show one on every product page, add a CMS block with it under Content > Widgets. The module adds nothing to your storefront by itself. Needs the Emporiqa release of November 2026 or later.

### Fixed
- **On Hyvä, the mini cart could show the wrong count after the chat changed the cart.** Only the first change reached the header; later updates, removals and clears left the old count, even after a page reload, while the cart itself was correct. Each change in the chat now reloads the mini cart from the shop.
- **The chat's cart showed a total of $0.00.** A guest's new cart had no total yet, so the cart card in the chat showed 0 while the item prices and the order at checkout were correct. The cart total now follows the same steps as Magento's own cart.

### Upgrade notes
- Run `bin/magento setup:upgrade` and `bin/magento cache:flush` (`setup:di:compile` and `setup:static-content:deploy` in production mode). Nothing is migrated.

## [1.4.3] - 2026-10-21

### Fixed
- **The chat widget could fail to load on HTTPS pages, and its cart could fail on HTTP pages.** The widget was cached once for both schemes, so an HTTPS page could get the copy rendered for HTTP, with `http://` script links the browser blocks as mixed content. The cart and signed-in customer token addresses were absolute, so on a shop whose pages and secure base URL differ in scheme or host their calls became cross-origin: the browser sent no session cookie and Magento answers without CORS headers, so they failed. HTTP and HTTPS pages now get their own cached widget, the widget scripts load over HTTPS when the store allows it, and the cart and token addresses are paths on the page's own address (a shop in a subdirectory keeps its path).
- **Opening the chat logged a Content Security Policy violation** (`media-src`, `blob:`): the notification sound is generated in the browser and played from a `blob:` address, which Magento's default policy does not list. The module now allows `blob:` for `media-src`. Where the policy is enforced (Magento enforces it on checkout pages) the sound was silent.

### Upgrade notes
- Run `bin/magento setup:upgrade` and `bin/magento cache:flush` (`setup:di:compile` and `setup:static-content:deploy` in production mode).

## [1.4.2] - 2026-10-07

### Added
- **`customer_info` action**, `POST /rest/V1/emporiqa/action/customerinfo` (and `/emporiqa/action/customerinfo` on the storefront), signed, replayed and answered like customer prices, so Emporiqa can answer a signed-in shopper's "Where is my order?" with their newest order and hand a conversation to your team with their name and email. It answers the customer account's name and email (never an order's) and up to 10 of the account's own orders in the enabled store views, newest first: order number, date, status (the Order status codes and your store's wording), total and currency. Guest orders placed with the same email are never included. Limited per customer (30 per 10 minutes) and per store (600), apart from customer prices. A new `emporiqa_customer_info_data` event can change or remove any key and add `extra` (README, "Customer info action").

### Fixed
- **Bundle and grouped products were sent as out of stock with stock 0** while the storefront showed them in stock and sold them. Magento keeps no quantity of their own (MSI has no salable quantity for them, and their stock item holds 0 with managed stock). Their availability now follows what the storefront sells (`isSalable()`, which reads their children's stock and a bundle's required options), with stock `null`. A child's stock change (admin, REST, MSI source items, orders) now also re-sends its bundle and grouped products, once Magento has updated their stock status. Run a full product sync after upgrading to replace what was sent.
- **The 404 and "Enable Cookies" CMS pages, and pages without text, were synced**, so the chat could quote "404 Not Found" or the cookie notice. The pages set as each store view's 404 and "Enable Cookies" page (Stores > Configuration > General > Web > Default Pages) and pages with no text are no longer sent. A full page sync removes ones already in Emporiqa; saving such a page removes it too.
- **A product or page change could reach Emporiqa a day late** when the queue consumer processing it died (killed, out of memory, a deploy): Magento leaves such a message "in progress" and retries it only after 24 hours by default. The 5-minute watchdog cron now queues a fresh copy of a stuck `emporiqa.sync.live` or `emporiqa.stock.sync` message after 30 minutes, once per message, and gives up on one that stops its consumer six times. The pre-built events of `emporiqa.webhook.send` are still left to Magento's own retry (README, "Keeping your catalog in sync").
- **`bin/magento module:uninstall --remove-data` never removed the module's data**: Magento only runs a module's cleanup when the module has an entry in `setup_module`, which it never had. `etc/module.xml` now declares `setup_version` (a fixed 1.0.0, not the module version, so a downgrade cannot fail on it), and the cleanup also drops the module's three tables.
- **Test Connection on a shop without products said "No enabled, visible products found to test with."**, which read like a failed connection. It now tests the connection anyway (a dry run Emporiqa only validates) and, when it works, shows Connected with a note that the product data is checked once a product exists.

### Upgrade notes
- Run `bin/magento setup:upgrade`, then `bin/magento setup:di:compile` (production mode, or wherever `generated/metadata` exists: several classes take new constructor arguments, and an uncompiled upgrade breaks the storefront until the compile runs), then `bin/magento cache:flush`.
- Run a full product sync (Emporiqa > Dashboard > Sync Products) for bundle and grouped stock, and a full page sync to remove the 404 and cookie pages.
- Emporiqa calls `customer_info` only from a module that reports 1.4.2 or later; nothing to set up.

## [1.4.1] - 2026-10-06

### Added
- **Storefront base URL**, per store view (Stores > Configuration > Emporiqa > Chat Assistant > Storefront address), for a storefront Magento does not render (a separate frontend on another address). Product and CMS page links in the chat, and the cart's product links, take this address instead of Magento's, with Magento's path kept (URL key, suffix, category path); image links stay on Magento. A product without a URL rewrite gets no link there, since `catalog/product/view/id/…` exists only on Magento's own storefront. Empty by default, which changes nothing.
- **Storefront check.** Test Connection (Sync Dashboard and `bin/magento emporiqa:test-connection`) opens one product link per enabled store view (at most three) and the module's `/rest/V1/emporiqa/action/verify`, and warns when they answer 404: product links that would not open (pointing to the Storefront base URL and the widget embed code), or an Order status rule Emporiqa cannot reach. The Sync Dashboard shows the same warning after it has loaded, from a check cached for a day and cleared by changing a Storefront base URL. Nothing is checked on a shopper's request.
- **Order status, customer prices and verify answer on Magento's REST API**: `POST /rest/V1/emporiqa/action/{orderstatus,customerprices,verify}`, with the same signed requests and answers as the storefront routes. They work where Magento's storefront is switched off (a headless shop), as long as `/rest/` is public. The module answers them itself, so the body and `X-Emporiqa-Response-Signature` leave exactly as signed (Magento's REST output would re-encode them). The **Order status address** on the configuration page, and the address sent at connect, is now `<secure link address>/rest/V1/emporiqa/action/` (no store code). The storefront routes keep answering for stores whose rule uses them; reconnect to move to the REST address.
- **Order status answers with the whole order**: order number, customer name, currency, items (name, SKU, quantity, unit and row price, chosen options), totals (subtotal, shipping, tax, discount, total), payment method and status, shipping method, and the shipping and billing address, as numbers in the order's currency with or without tax as the store view's sales display shows them. Never the email or an internal id. The `emporiqa_order_status_data` event now runs after these are filled; put your own fields under `extra` (README, "Order status rule").

### Removed
- **The older order tracking endpoint** (`POST /rest/V1/emporiqa/order/tracking`) and its Order Tracking URL field. Use the ready-made **Order status** rule (Ready-made rules on the configuration page). `setup:upgrade` deletes the old setting.

### Fixed
- The cart's product links are built like the synced product links, so they can no longer be an admin URL (the same fix 1.4.0 made for synced links).

### Upgrade notes
- Run `bin/magento setup:upgrade` (and `setup:di:compile` in production mode). If Emporiqa still has the old Order tracking API URL saved, remove it under Settings > Integration > For your developer; the address no longer answers. Clicking Connect again does both: it moves the Order status rule to the REST address and removes the old URL.
- If a firewall or proxy only lets certain `/rest/` paths through, allow `/rest/V1/emporiqa/action/`.

### Known issues
- On a storefront Magento does not render, every shopper is a guest to the chat: the signed-in customer token comes from this module's script on Magento's pages, so Order status asks for the order's email there and customer prices are not used.

## [1.4.0] - 2026-10-05

### In short
- Order tracking works as before. Emporiqa's ready-made **Order status** rule replaces it, and the configuration page shows it under **Ready-made rules**.
- A signed-in shopper's identity is no longer in the page or the widget URL, so a full-page cache or a server log can never hand it to someone else.
- Prices in the chat match the product page: its tax display, catalog price rules, group prices for guests, and bundle, grouped and configurable prices in every currency.
- Emporiqa can ask what a signed-in shopper pays (`customer_prices`), computed by Magento as that customer.
- Product links never point into the admin.

### Added
- **Order status rule endpoint**, a storefront controller at `/emporiqa/action/orderstatus` (frontend controllers, not `webapi.xml`, so the exact body is signed both ways). Read-only, signed with per-purpose HKDF keys (scheme 2) and accepted under either secret while the store changes it, refused outside 5 minutes, every answer signed with `X-Emporiqa-Response-Signature`, and a repeated `request_id` gets the same answer for 10 minutes. Missing or malformed fields are rejected before the lookup, and an unknown order and a wrong email get the same `not_found`. Only orders of the enabled store views are found. A signed-in customer gives only the order number; a guest order needs its email, including when a signed-in shopper looks up a guest order they placed. Lookups are limited per order number and per email (10 per 10 minutes) and per store (300), answered with a signed 429 `rate_limited` whose `data.scope` says which (`value` or `store`) and a `Retry-After`; the limiter fails closed. The answer carries status, the store's status label, the order date and each shipment's carrier, number and Magento tracking page. A new `emporiqa_order_status_data` event can adjust it. Any error answers `internal` without details.
- `/emporiqa/action/verify` answers the connect origin proof (only for an exchange this store started) and the signed endpoint challenge Emporiqa uses to confirm the Order status address.
- **Ready-made rules** on the configuration page, once Emporiqa says the store has them: the Order status address with a Copy button, whether the rule is On or Not added, and an Open in Emporiqa link. Connect and Test Connection keep what Emporiqa answers (`rules_available`, `live_rules`), so a connected store learns it on its next Test Connection without reconnecting. Until then nothing changes on the page.
- Sync webhooks carry the scheme-2 `X-Emporiqa-Webhook-Signature` beside the old `X-Webhook-Signature`, plus `X-Emporiqa-Plugin-Version: magento/1.4.0`. Both are built per request, so every queue retry is signed with a fresh timestamp.
- Connect sends the actions base URL (https, or connect stops and says what to set), keeps the PKCE verifier until `/connect/exchange` returns so Emporiqa can prove the store's address meanwhile, and shows the text of a 409 (an owner must confirm a move to another store).
- Test Connection (dashboard and `bin/magento emporiqa:test-connection`) warns when this server's clock is more than 2 minutes off Emporiqa's, which refuses signatures more than 5 minutes off.
- **`customer_prices` action** at `/emporiqa/action/customerprices`, for Emporiqa to quote a signed-in shopper their own prices (Emporiqa will use it in a later release). It is signed, replayed and answered like Order status, and computed by Magento's own price engine as that customer, in their store view: their group's group prices, tier prices and catalog price rules, special prices on their dates, configurable, bundle and grouped prices, and tax for their group's tax class and default address (the requested country if they have none), shown with or without tax as the store view shows it, in the requested currency when the store view offers it. Up to 20 products per call; a configurable product lists its variations, and every entry says whether its prices include tax. Cart price rules and coupons are not included. Products the customer cannot open there (other website, disabled, not visible) are left out (`found` with an empty `products` when none is left), an unknown customer, or one of another website when accounts are per website, gets `not_found`, and the answer holds prices only. Limited per customer (30 per 10 minutes) and per store (600). Nothing is saved: the store view and the customer group are set for the computation and always restored.
- An hourly cron (`emporiqa_special_price_dates`) queues, once per store day, the products whose special price starts today or ended yesterday. A scheduled special price changes what the storefront charges without any save, so the chat kept quoting the old price.

### Changed
- The customer token is no longer written into the widget URL (`?user_id=`, which reached server logs and Referer headers) or the customer-data section (which sits in localStorage). `emporiqa-customer-token.js` asks the uncached `POST /emporiqa/token` (`Cache-Control: no-store, private`) when the chat opens and hands the token to embed.js on its `MessageChannel` port only. The token now carries `aud`, the Emporiqa store id. A shopper the `emporiqa` section knows as a guest is answered without a request; a page view that never opens the chat makes none; a signed-in shopper's token is reused for at most 5 minutes, and a failed answer never.
- The widget loads at once, without waiting up to 3 seconds for the customer section.
- A variation's webhook payload no longer carries `descriptions`, `categories`, `brands`, `variation_attributes` or `is_parent`: Emporiqa takes the first three from the parent and resets the others, so they were built for every variation in every store view and thrown away. The parent and simple products are unchanged.
- The legacy Order Tracking URL is labelled as replaced by the Order status rule where Emporiqa offers rules, with where to remove it in Emporiqa. It keeps working exactly as before for stores that use it (same request, same answers).

### Fixed
- Legacy order tracking only finds orders of the enabled store views, refuses a malformed order number before the lookup, is rate limited like Order status, and an error of any kind (not only an exception) answers "Order lookup failed" instead of reaching Magento's error output.
- One-click connect waits up to 20 seconds for `/connect/exchange` (was 10), past the 4 seconds Emporiqa gives its origin proof, so a slow store no longer keeps its old secret after Emporiqa issued a new one.
- Prices in the chat match the product page's tax display. A store that enters prices without tax but shows them with tax (Stores > Configuration > Sales > Tax > Price Display Settings: Including or Both) had every price, regular price and tier quoted without tax, below the product page. They now follow the display setting, and `price_incl_tax` / `price_excl_tax` still carry both.
- A configurable product's price had tax added twice when the store shows prices with tax: `price_incl_tax` was taxed twice, and `price_excl_tax` held the price with tax. The parent now uses its cheapest child's catalog price, like its variations.
- Dynamic bundle prices were taken with the storefront's tax adjustment and in the display currency, then converted again. They now go through the same tax and currency handling as other products.
- **Product links could be admin URLs.** A sync run from the admin or the CLI built product links with the backend URL model, so a store view without URL rewrites sent `<base>/<admin path>/catalog/product/view/id/…/key/<secret>/` as the product link, which shoppers then got in the chat. Links are now built with the storefront URL model whatever area runs the sync, and any product, image or CMS page link pointing into the admin is dropped (and logged) instead of sent. Run a full product sync after upgrading to replace links already sent.
- **Catalog price rules were missing from full syncs** run from the Sync Dashboard or `bin/magento emporiqa:sync:*`. In the admin area Magento applies a catalog rule only to a product that names its customer group, and the sync named none, so a rule's discount reached the chat only through live updates. Every price is now computed for the NOT LOGGED IN group, whoever runs the sync.
- **A group price for guests (a NOT LOGGED IN tier at quantity 1) was sent as a tier**, not as the price, so the chat quoted the full price the product page does not show. The price is now asked for one unit, as the product page and the cart charge it.
- **A dynamic bundle's price was in the wrong currency** in a store view whose currency differs from the base currency (the pricing framework's amount comes converted in one area and not in another). It now comes from the bundle price model, in base currency, and is converted once.
- **A configurable product's regular price** is sent again when a child is on sale, as the product page shows it ("was 50, now 45").
- **A grouped product's price got no tax** in a store view that shows prices with tax: a grouped product has no tax class, so it is now taxed as the child its price comes from.
- Prices are converted to the currency first and taxed after, as the storefront does, so a converted price with tax no longer differs by a cent from the product page.
- Tier prices for the NOT LOGGED IN group, which is what a guest pays, are now sent alongside all-groups tiers. Two tiers at one quantity give the lower price, as Magento charges. A fractional break (2.5) starts at the next whole unit, and tiers are sorted by quantity. Tiers for other customer groups are still never sent.

- **A signed-in shopper could not change their cart from the chat.** Magento's REST API treats the session cookie as the signed-in customer only on an AJAX request, and the cart script sent none, so every add, update, remove and clear for a signed-in shopper ran as a guest and Magento refused to save the customer's cart ("Invalid state change requested"); the chat showed "Something went wrong with your cart". Guests were not affected. The cart calls now send `X-Requested-With: XMLHttpRequest`. If a CDN caches your static files, purge `Emporiqa_ChatAssistant/js/emporiqa-cart.js` after upgrading (production mode's `setup:static-content:deploy` gives the files a new URL anyway).
- **A full sync that could not reach Emporiqa looked stuck.** While its chunks were retried after a server or network error, the Sync Dashboard showed 0% and nothing else. It now says that Emporiqa could not be reached, with the error, that the chunks are retried and nothing is removed from Emporiqa meanwhile, and says so again when Emporiqa answers.
- **A product set to Not Visible Individually came and went in Emporiqa.** A live save sent it, the next full sync (which lists only visible products) removed it, and the next save added it back. A live save now sends what a full sync sends: a product that is Not Visible Individually is not sent on its own, changing a product to it removes the product from Emporiqa, and making it visible again sends it again. Visibility is read per store view, like status, so a store view that hides a product is left out of its payload. A configurable product's variations, Not Visible Individually by design, are still sent under their parent, and a configurable parent that is itself Not Visible Individually is not sent.
- **Creating a configurable product sent the parent and all its variations once per new variation, plus once for the parent.** Magento saves each new variation before the parent, and each variation's update re-sent the whole family. A variation's update is now left to its parent when the parent's own update comes in the same queue message or is still waiting in the queue, so the family goes out once. Editing one variation still sends its family right away.

### Security
- A signed action call's body is parsed only after its signature is checked; the unsigned origin proof is the one exception, and is capped at 4 KB.
- Remembered Order status answers (which hold tracking numbers) and expired rate counters are purged by the 5-minute cron, so none outlives its 10-minute window when lookups stop.
- "1042" and "000001042", the same order, now count against one rate limit.
- Emporiqa's server calls and the token request no longer save a `customer_visitor` row each.
- `magento/module-shipping` is declared in `composer.json` (the tracking links use its helper).
- `composer.json` requires `magento/framework` 103.0.4 or later (Magento 2.4.4), the oldest version the README lists; it allowed 2.4.0 to 2.4.3, which were never tested.
- The chat's add to cart only adds what a shopper of the cart's store view could add from the storefront: a product assigned to that store view's website, enabled, and visible on its own or, for a variation, through a configurable parent that is on that website and visible. It used to add any product by id, and took a variation's first parent even when that parent belonged to another website.
- Legacy order tracking refuses every request while no webhook secret is saved, instead of accepting a signature made with an empty secret.

### Upgrade notes
- Run `bin/magento setup:upgrade` (two new tables, `emporiqa_action_request` and `emporiqa_action_rate`, and a column on `emporiqa_connect_nonce`). If you use Varnish or a CDN that caches HTML, purge it after upgrading: cached pages still carry the old widget URL.
- Run a full product sync after upgrading (Emporiqa > Dashboard > Sync Products), so prices and links already in Emporiqa are replaced.
- Ready-made rules show after your next Test Connection or connect.
- **Downgrading to 1.3.x needs a reconnect.** Once 1.4.0 has synced, Emporiqa refuses the old signature for this store, so a 1.3.x rollback cannot sync until you click Connect again.

### Known issues
- The Magento maintenance mode answers 503 before any module code runs, so Order status and legacy order tracking do not answer while the store is in maintenance (allow Emporiqa's IP with `maintenance:allow-ips` if you need them).
- A guest whose browser has not loaded Magento's customer sections yet costs one small uncached request when the chat opens; the answer is an empty token.
- On and Not added under Ready-made rules are as fresh as the last connect or Test Connection.
- Emporiqa keeps one price per website and currency, taken from the website's first enabled store view. Two store views of one website that show tax differently (a store-view-level Price Display setting) both get that store view's display.
- Tier prices scoped to one website (Catalog Price Scope = Website) are filtered per website by the code but were not exercised on a live store for this release; the demo store runs a global price scope.
- Catalog price rules that start or end on a date, and prices written through `/V1/products/base-prices`, `special-price` or `tier-prices`, still reach Emporiqa only with the next product save or full sync.

## [1.3.0] - 2026-09-21

### Changed

- **Full syncs run through the message queue and no longer lose data on large catalogs.** The admin dashboard and the `emporiqa:sync:*` commands used to send the whole catalog from one request loop: thousands of browser requests from the dashboard, or one long CLI process, with nothing to resume from and no handling of Emporiqa's back-off answers. A full sync now opens the session, lists the item IDs and queues them on the new `emporiqa.sync.full` topic in chunks of 50 products (25 pages), followed by one finish message. Queue consumers format and send the chunks; several can run in parallel (`cron_consumers_runner/multiple_processes`). The finish message sends `sync.complete` only after every chunk was delivered. Progress is read from Magento's own queue tables, so there is no separate bookkeeping to drift.
- **Items are listed by ID, not by offset.** Both sync paths paged the catalog with `LIMIT/OFFSET` and no `ORDER BY`, so products added, disabled or deleted during a long sync shifted the pages, skipped products, and `sync.complete` then removed the skipped products from Emporiqa.
- **Product and page saves queue IDs only.** The save observers used to format the product in the save request (a full repository load per store view) and queue the finished payload. They now queue the ID on `emporiqa.sync.live`, and the consumer formats the current data when it sends. Admin saves and REST or bulk imports are no longer slowed down by formatting, and a message retried later always sends current data.
- **The Sync Dashboard** queues the sync and shows chunk progress, can **Cancel** a run, resumes showing a running sync after a reload, and sends chunks itself while it is open, so it still works where the queue consumers aren't running.
- **CLI:** `emporiqa:sync:products` / `:pages` / `:all` queue the sync and then send chunks from the same process until it ends, alongside any running consumers. New options: `--async` (queue and exit), `--status`, `--cancel`. `--dry-run` still formats everything without sending. `--batch-size` is accepted but ignored; use the Batch Size setting.
- **The storefront widget loads as two plain scripts** with its configuration in a `data-emporiqa-config` attribute, instead of an inline script plus a RequireJS component. No inline JavaScript is left on the page, which suits a strict Content Security Policy.

### Added

- **Catch Changes from Imports** setting (Advanced, off by default). Every 5 minutes it queues products whose `updated_at` changed, for stores fed by native import, ERP or PIM connectors or direct database writes, which never fire Magento's product save events.
- A cron watchdog (`emporiqa_sync_watchdog`, every 5 minutes) that expires runs older than 23 hours (Emporiqa drops sessions after 24) and restarts a finish step whose consumer died. A chunk whose consumer died is re-queued after 30 minutes. It can't simply be re-delivered: the dead consumer's message lock would make the next consumer acknowledge it without processing it.
- The sync refuses to start if the `emporiqa.sync.full` topic was moved off the MySQL (`db`) queue connection in `env.php`, because progress couldn't be verified and a session could be finalized too early. It also refuses when Magento's MySQL queue cleanup is set to retire waiting messages sooner than a day (New Messages Lifetime) or to retry in-progress ones sooner than an hour, since either could make an unsent chunk look done.
- **Hyvä theme support.** The widget loader reads the customer section from Hyvä's `private-content-loaded` event when RequireJS isn't there, and the cart handler refreshes Hyvä's mini cart with `reload-customer-section-data`. Before, the widget never loaded on a Hyvä storefront.

### Fixed

- **A temporary Emporiqa error no longer loses queued changes.** Magento never retries a message whose consumer throws; it marks it as an error for good. The webhook consumer threw on every failed delivery, so a single 429 or 5xx permanently dropped that product update, deletion or order event. Consumers now wait as long as Emporiqa asks on 429 (and on 503 with `Retry-After`), retry server and network errors with growing back-off up to 6 attempts by re-queuing the work, and only give up on permanent failures.
- **CMS pages with a widget reached Emporiqa empty.** Page content was rendered in the admin or CLI area, where widget templates don't exist. The widget failed, and Magento's template filter then replaced the page's whole content with an error message (developer mode) or "We're sorry, an error has occurred while generating this content." (production). Pages are now rendered in the frontend area, like the storefront, and a rendering error fails the page instead of being sent as its content.
- **Product descriptions are sent as the product page shows them.** They went out as raw HTML, so `{{widget}}`, `{{block}}`, `{{media}}` and `{{store}}` directives arrived unrendered. They now go through Magento's catalog output helper in the frontend area, like the product page.
- **Store-view status is respected.** Status is website-scoped, but the formatter only looked at the default value. A product disabled on one website was still sent for it, and saving a product disabled at the default level deleted it everywhere, even where a store view keeps it enabled. Store views where the product (or variation) is disabled are now left out; a product visible in no enabled store view is deleted; a variation no parent shows any more is removed as `variation-{id}`; and `channels` lists only channels that carry data. Full syncs list every product enabled and visible in at least one enabled store view (store values, not just defaults) on a website with an enabled store view.
- **A product that failed to format in every store view was silently left out**, and a full sync then deleted it from Emporiqa as unseen. Such a product now fails its chunk, so the sync isn't finalized.
- **One invalid product no longer fails the other events in its request.** On a 400 that names the rejected events, only those are dropped and the rest are resent; on a 400 without details or a 413, the batch is split until the bad event is isolated. The rejected items are reported, and a full sync with rejected items is not finalized.
- **Stale data from long-running consumers.** Consumers now clear Magento's in-process product repository and stock caches (including MSI's) before each message. Before, a product saved twice while one consumer process was alive could be sent with the data from the first save.
- **Products created during a full sync were deleted when it finished.** Live updates sent while a full sync runs are now tagged with its session, so Emporiqa counts them as seen.
- **Disabling a configurable variation deleted the wrong record.** It sent `product.deleted` for `product-{id}`, but the variation lives in Emporiqa as `variation-{id}`. It now deletes `variation-{id}` and refreshes the parent.
- **Products deleted outside Magento's delete event** (imports, direct SQL) are now removed from Emporiqa when their ID comes through a live update or the import catch-up.
- **The admin sync forgot failed batches after an hour.** Its error counter lived in the cache with a one-hour lifetime, so on a longer run a failure early on expired and `sync.complete` went out anyway, deleting that batch's products from Emporiqa. The counter is gone along with the browser-driven loop.
- **The "consumer may not be running" banner fired during every large sync.** It flagged any message waiting longer than 5 minutes, which is normal while a big backlog is being worked through, and counted permanently failed messages as "stuck". It now warns only when messages are waiting and no consumer has touched any Emporiqa queue for 5 minutes, and reports failed messages separately.

## [1.2.1] - 2026-07-09

### Security

- **Full syncs can no longer delete valid remote items after a partial failure.** `sync.complete` marks items unseen in the session as deleted on the Emporiqa side, but it was sent whenever a session ID was present, so one failed batch (a transient 5xx/429, a network drop, or a 400 on one malformed product) silently wiped the remaining, still-existing items from the Emporiqa index. The admin Sync dashboard now tracks failed batches and skips session completion when any batch errored (or when nothing synced), telling the merchant to re-run the sync; the guard is also enforced **server-side** in the `emporiqa/sync/run` controller via per-session error/synced counters in the cache, so a bypassed or buggy client cannot finalize a broken session. The `emporiqa:sync:products` and `emporiqa:sync:pages` CLI commands apply the same guard (`emporiqa:sync:all` inherits it). Mirrors the Drupal module's 1.0.31 fix.
- **Guest carts are now CSRF-protected.** All `/V1/emporiqa/cart/*` mutation routes are `anonymous` webapi resources that identify the customer purely by session cookie, so a cross-origin page could tamper with any visitor's cart via CORS-simple form POSTs (`clearCart` needed no body at all, and `addItems` decoded JSON regardless of Content-Type). The endpoints now require the `X-Emporiqa-Form-Key` header to match the same-origin `form_key` cookie (double-submit token; the widget JS mints the cookie exactly like Magento's own form-key-provider when a fully-cached page hasn't set it), and reject non-JSON content types as defense in depth. Read-only GET routes are unchanged.

### Fixed

- **Decimal order/cart quantities are no longer truncated.** Magento stores quantities as `decimal(12,4)`, but the `order.completed` webhook (both observers), the order-tracking response, and every cart operation cast them to `(int)`: an item sold by weight as 1.5 kg was reported (and re-added to carts) as quantity 1, and 0.5 became 0. Whole quantities remain integers; fractional ones keep their decimals.
- **The chat widget now appears without a manual cache flush after connecting.** One-click Connect and the welcome form cleaned only the `config` cache, so storefront pages cached before the connection (with an empty widget block baked into both the full-page and block_html caches) kept serving without the widget. Both flows now clean the `full_page` and `block_html` caches too.
- **A webhook payload that can't be JSON-encoded (e.g. invalid UTF-8 in product data) no longer throws out of `sendBatchEvents()`/`dryRun()`.** The `JsonException` escaped to sync/CLI/queue callers that expect a boolean; it is now caught and surfaced as a normal failed send with a friendly `getLastError()` reason.

## [1.2.0] - 2026-06-05

### Added

- **Four new product content fields on every full product event** (`product.created` / `product.updated`), present on the parent payload and on each variation/child payload (not on the lightweight `product.availability` event):
  - `max_order_quantities`: per-channel dict `{channel_key: int|null}`, sourced from the stock item's `max_sale_qty` via the stock registry. `null` means no limit (mirrors the existing `min_order_quantities` shape).
  - `available_for_order`: bool, true when the product is enabled **and** its visibility is not "not visible individually". A product hidden from catalog and search has no public buy path, so the chat assistant won't offer it.
  - `condition`: string|null, optional product condition read from a custom/EAV attribute named `condition` (option label preferred), `null` when absent. Magento core has no condition concept.
  - `is_virtual`: bool, true for `virtual` and `downloadable` product types (non-shippable).
- **Lightweight `product.availability` event for stock-only changes.** When only stock quantity / in-stock status changes (admin inventory grid, REST/MSI source item save, CSV import, credit-memo return-to-stock, order checkout/cancel/shipment), the module now emits a tiny `product.availability` event instead of rebuilding the entire product. The payload carries only `identification_number`, `sku`, per-channel `availability_statuses`, and per-channel `stock_quantities`, same channel keys and status mapping as the full product event, so it overwrites exactly those fields. This saves the merchant's server the cost of reformatting names, descriptions, prices, categories, images, and attributes on every stock tick. Both legacy CatalogInventory (`cataloginventory_stock_item_save_after`) and MSI (`SourceItemsSaveInterface`) paths are covered, as is the deferred order-driven stock queue. Content changes still send the full `product.updated` event. A per-request `ProductSyncRegistry` (marked on `catalog_product_save_before`) guarantees mutual exclusivity: a product already going out with a full update this request never also emits a stock event.

### Fixed

- **Ordering one variation re-synced the parent and every sibling variation.** `OrderStockSyncObserver` collected both the configurable parent item and its child, and `formatAvailability()` on the parent fans out to a parent event plus every child (`formatAvailabilityConfigurable`). So buying a single variant emitted 8 availability events (parent + 6 siblings + the bought variant) when only one variant's stock moved. The observer now collects **only the ordered child variation(s)** for configurable/bundle items; Emporiqa derives the parent's aggregate from its variations at read time, so a single `variation-{id}` event is sufficient and minimal.
- **MSI salable quantity was not being sent: the webhook reported the source/legacy qty instead.** The `GetSalableQuantityDataBySku` proxy was injected via a `mixed` constructor argument bound by name in `di.xml`; once another constructor parameter was added ahead of it, Magento silently stopped applying that named argument and the formatter fell back to the legacy stock quantity. So an order created an MSI reservation (salable 8→7) but the webhook still sent 8. Emporiqa never saw the decrement until shipment. The proxy is now injected **by type** (`?SalableQtyProxy`), independent of argument order, so availability and full-product events carry the true salable quantity (reservation-aware).
- **Saving a configurable variation directly leaked a phantom standalone `product-{id}` into Emporiqa.** `format()` only special-cased products that are *themselves* configurable; a simple product that is a configurable **child** fell through to the standalone path and was emitted as a top-level `product-{childId}` record (flagged `available_for_order: false`, since variations are "Not Visible Individually"). This happened on any direct child save, e.g. editing a variation's stock in Advanced Inventory, producing a duplicate of the real `variation-{childId}` and a not-orderable phantom in search. `format()` now detects a configurable child (via `getParentIdsByChild()`) and re-syncs the **parent** instead, so the child only ever appears as `variation-{childId}` under `product-{parentId}`; the lightweight `product.availability` path likewise emits `variation-{childId}` rather than `product-{childId}`. Full catalog sync was never affected (it filters out Not-Visible products).
- **Every configurable variation was flagged `available_for_order: false`, hiding the product from chat.** `available_for_order` ran each child variation through the same visibility check used for standalone products, but a configurable's children are always "Not Visible Individually" in Magento (shoppers buy them through the parent), so every variation came out not-orderable. Emporiqa then treated the configurable as having no purchasable buy-path (`cart_tools` returns `not_available_for_order`) and dropped it from results. A variation is now `available_for_order` whenever it is enabled, ignoring its (always-hidden) individual visibility; the parent keeps the full visibility-aware check. Matches the WooCommerce and Sylius reference integrations, which flag variations orderable.
- **Availability could be reported wrong right after a stock change (legacy CatalogInventory path).** `ProductFormatter::getStockInfo()` gated availability on the denormalized `is_in_stock` flag, which Magento can update separately from (and a beat after) the quantity, so at the moment the stock-change observer fires, a just-sold-out product could still read in-stock (reported `available`) and a just-restocked one still out-of-stock (reported `out_of_stock` with quantity > 0). For managed stock, availability is now derived from the live quantity + backorders; the `is_in_stock` flag is only used for unmanaged stock (which has no quantity). The MSI path was already quantity-based and unaffected. Mirrors the same fix in the WooCommerce plugin.
- **Configurable parent with only backorder-able children was reported `available` instead of `backorder`.** Both the full product event (`formatConfigurable()`) and the lightweight `product.availability` event (`formatAvailabilityConfigurable()`) collapsed a child's `backorder` status up to `available` when aggregating the parent. A configurable product whose children are all out of stock but backorder-enabled is still sellable, but labelling it `available` overstates immediate availability. The parent now aggregates with a three-state ladder: a plainly `available` child wins outright; otherwise a `backorder` child surfaces the parent as `backorder`; only when every child is out of stock does the parent fall to `out_of_stock`. This matches the PrestaShop and WooCommerce reference aggregation, so all integrations label a backorder-only configurable/variable product identically, and the full event and the lightweight event now agree for every product shape.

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
- **Menu item renamed** from "Sync Dashboard" to just "Dashboard", accurate for both the welcome and the sync states.
- **Brand Attribute promoted out of Advanced.** It now lives under General Settings next to the other crucial setup fields. The label comment was strengthened to flag it as important (vs. the previous "optional" framing). Existing `emporiqa/sync/brand_attribute` config path preserved via `<config_path>`, so saved values carry over.
- **Order Tracking URL field is hidden until the merchant is connected.** The URL needs an Emporiqa dashboard to be pasted into, so showing it pre-connection was confusing noise. Reappears automatically once Store ID and Connection Secret are saved.
- **Configuration page Connect block tightened.** Replaced the misleading "Before you connect (optional)" field-state list with the same 3-step preview used on the Welcome page. The block now reads as a clear primary action instead of a description with a buried button.
- **Test Connection result is a single line** (`✓ Connected` on success, `Connection failed: HTTP <code>: <reason>` on failure), matching the PrestaShop and WooCommerce admin UX. Removed the verbose per-field dry-run validation table from the admin panel; the CLI `bin/magento emporiqa:test-connection` still prints the full detailed dry-run for developers. The dry-run endpoint also runs the response body through `buildFriendlyError()` now, so 401 / 404 / 429 / 5xx surface the actual server reason instead of a bare status code.
- **Welcome card asks for two pre-flight choices before Connect.** "Store views to sync" (multiselect) and "Brand attribute" (dropdown) sit above the Connect button, so the merchant commits the catalog-shape decisions before the OAuth round-trip rather than discovering them later in Configuration. Form posts to a small `emporiqa/welcome/save` controller that persists and flushes config cache before handing off to `emporiqa/connect/initiate`.
- `ConnectService::persistCredentials` now explicitly invalidates the config cache and reinits `scopeConfig` after writing the new credentials. Without this, the immediate post-OAuth-redirect dashboard load could still read stale (unset) values from cache and render the welcome hero for one request even though credentials were persisted.

### Removed

- The "Enabled" Yes/No toggle under Stores > Configuration > Emporiqa > General Settings. The module is now considered active when both Store ID and Connection Secret are set, matching PrestaShop and WooCommerce. Merchants who previously set Enabled=No will be re-enabled silently on upgrade; to pause the module without uninstalling, either clear the Store ID or disable via `bin/magento module:disable Emporiqa_ChatAssistant`.
- The "Emporiqa base URL" admin field under Advanced. The base URL now resolves from `env.php` (`system/default/emporiqa/advanced/base_url`) if set, otherwise the production default `https://emporiqa.com`. Staging or self-hosted overrides should use the env variable; the admin field was a dev-leak that the typical merchant never needed to touch. The previously saved value remains in `core_config_data` (still read by `ConnectService::baseUrl()`) until manually cleared.
- Obsolete `XML_PATH_ENABLED` constant and the post-handshake `configWriter->save(XML_PATH_ENABLED, '1')` line in `ConnectService`, both became dead code once the explicit toggle was removed.

## [1.0.3] - 2026-05-11

### Fixed

- Tier prices in the product sync webhook are now filtered to the public catalog. Tiers bound to a specific Adobe Commerce B2B customer group are dropped: only the all-customer-groups tier (`CUST_GROUP_ALL`) is exposed. Tiers scoped to a different website in a multi-website install are also dropped; the emulated store's website and global ("All Websites") tiers are kept.
- Configurable parent prices are no longer double-converted on store views whose display currency differs from the base currency. Magento's `Configurable\Price::getFinalPrice()` returns the value already converted to the display currency, so the formatter now reverses that to the base currency before applying its own per-currency rate, producing correct USD/EUR entries for the same parent.
- Configurable variations are re-fetched per emulated store view when formatting the variation event. Previously the child product was loaded once globally via `getUsedProducts()`, so its tier prices and store-scoped attributes were stale across channels with different websites or currencies: under website-scoped pricing this caused all tier prices to disappear from non-default channels.

## [1.0.2] - 2026-04-15

### Changed

- Renamed "Webhook Secret" to "Connection Secret" in the admin UI for clarity. The config key (`emporiqa/general/webhook_secret`) is unchanged, so existing installations keep working without reconfiguration.
- Order tracking is always enabled and always verifies the billing email. Removed the "Order Tracking Enabled" and "Require Email Verification" admin toggles.
- Cart operations are always enabled. Removed the "Cart Operations Enabled" admin toggle (and the now-empty Widget Settings section).
- Moved the read-only "Order Tracking URL" field into the General Settings group and removed the now-empty Order Tracking section.
- Merged "Sync Settings" into "Advanced". Sync Products, Sync CMS Pages, and Brand Attribute now live under Advanced alongside Webhook URL and Batch Size. Product and page sync remain enabled by default. Storage paths for these fields (`emporiqa/sync/*`) are preserved via `<config_path>`, so existing stored values carry over without migration.
- Removed the LLM provider setup banner from the Sync Dashboard and the General Settings comment, because no LLM provider configuration is needed anymore.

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
