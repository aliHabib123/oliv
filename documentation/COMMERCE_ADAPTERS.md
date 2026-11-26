# Commerce adapters

YottoCode talks to every client's store through `App\Services\Commerce\Contracts\CommerceProvider`. Controllers, resources and the mobile app only see the DTOs in `app/Services/Commerce/Data/`. Nothing platform-specific leaves an adapter. This guide covers how to add one: WooCommerce, BigCommerce, Adobe Commerce, OpenCart or anything else.

## Layout

| Path | What |
|---|---|
| `app/Services/Commerce/Contracts/CommerceProvider.php` | The interface |
| `app/Services/Commerce/Data/` | DTOs (`Variant::$quantityAvailable` is null when the store hides stock levels; `Variant::$available` is the store's own sellable flag and must be set on cart lines too, since the app checks it rather than stock): `Product`, `Variant`, `Collection`, `Category`, `Brand`, `Cart`, `CartLine`, `Order`, `OrderLine`, `Shipment`, `Tracking`, `Money`, `Image`, `Page`, `ProductPage`, `Facet`, `ProductQuery`, `CommerceContext`, ... |
| `app/Http/Middleware/ResolveCommerceContext.php` | Reads the shopper's language and country on catalog, cart and checkout routes |
| `app/Services/Commerce/Exceptions/` | `CommerceException` and its subclasses |
| `app/Services/Commerce/CommerceManager.php` | Picks the adapter from `tenants.commerce_platform` (default `shopify`) and wraps it in the cache |
| `app/Services/Commerce/CachingCommerceProvider.php` | Per-client catalog cache |
| `app/Services/Commerce/IdCodec.php` | The one place ids cross the API edge |
| `app/Services/Commerce/Shopify/` | Reference adapter: `ShopifyProvider`, `ShopifyMapper`, `StorefrontQueries` |
| `tests/Feature/Commerce/AdapterTestKit.php` | Contract tests every adapter must pass |
| `tests/Support/Commerce/FakeCommerceProvider.php` | In-memory store for endpoint tests |

## The interface

An adapter instance is already bound to one client (built by `CommerceManager`), so no method takes a `Tenant`. Read the client's credentials in the constructor. Every method returns DTOs, never raw platform arrays.

| Method | Must return |
|---|---|
| `platform()` | Lowercase key stored in `tenants.commerce_platform`, e.g. `woocommerce` |
| `withContext(CommerceContext)` | A copy bound to the shopper's language and country (see [Shopper context](#shopper-context)). Don't change the original instance. |
| `products(ProductQuery)` | `ProductPage`: products in a collection (`collectionId` or `collectionSlug`) or across the store, with filters, `sort`, `first` and an opaque `after` cursor. Throws `NotFoundException` for an unknown collection. Values within one filter are OR-ed; separate filters are AND-ed. Option and facet filters must work without a collection too; only throw `UnsupportedFeatureException` if the platform truly can't. |
| `search(term, ProductQuery)` | `ProductPage` with `facets` when the platform has them. Honour `collectionId`/`collectionSlug` (only products in that collection; `NotFoundException` for an unknown one). Fall back to relevance if the platform can't apply the requested sort to search results. |
| `product(id)` / `productBySlug(slug)` | `Product` with at least one `Variant`, or `null`. Fill `brandId` (what `brand[]` filters take), `url` (the product's web page) and the neutral [attributes](#product-attributes) when the platform has them. |
| `productsByIds(ids)` | Products in the order of `ids`; unknown ids are skipped |
| `collections(first, after)` / `collection(id)` | `Page<Collection>` / `Collection` or `null` |
| `categories()` | The store's navigation tree as `Category[]`, every menu item included. `type` is `collection` (with `collectionId`, passed back to `products()`), `url`, `page`, `product` or `other`; set `url` for the item's web address and `slug` for the linked collection, product or page handle. Don't drop link items. |
| `brands(search, limit)` | Unique `Brand[]`. `Brand::$id` must work in `ProductQuery::$brands`. |
| `createCart` / `cart` / `addCartLines` / `updateCartLines` / `removeCartLines` | `Cart` with lines, quantities and totals. `cart()` returns `null` for an unknown or expired cart; the mutators throw `NotFoundException`. A quantity of 0 in an update removes the line. `createCart()` sets the buyer's country from the context where the platform supports it. |
| `createOrder(CheckoutSession)` | `Order` with at least `id`, `number` and `total`. Read `line_items` (`variant_id`, `quantity`), `customer_email`, `customer_phone`, `shipping_address`, `amount` and `currency` from the session. Create the order unpaid; don't mark it paid here. Store `session_uuid` on the order in a field the platform can search (Shopify: `sourceIdentifier` and the note), so a lost response can be recovered later. |
| `markOrderPaid(orderId, PaymentTransaction)` | Nothing. **Must be safe to repeat**: checkout retries only this step after `createOrder()` succeeded, so an order that is already paid is a success, not an error. |

`CheckoutSessionService::placeOrder()` calls these two under a per-session lock (`checkout:place-order:{session id}`, 300 s) and records the order in `shopify_orders_mapping` right after `createOrder()`. Adapters don't lock or deduplicate themselves.
| `order(id)` | Full `Order` (totals, statuses, address, lines, `shipments` with `tracking` and `items`) or `null`. Should also accept whatever `findOrderId()` returns. |
| `findOrderId(number)` | The order id for a number shoppers see (`"1142"`, with or without `#`), or `null`. The controller only passes `^[A-Za-z0-9-]{1,20}$`, but escape or parameterise the value anyway; never splice it into a search string. |
| `registerWebhooks()` | The platform's event names now subscribed. Subscribe the store to the events YottoCode handles (orders, checkouts), with callback URLs on `app.url`. Called by `RegisterStoreWebhooks` when the client connects or reconnects the store, and by `php artisan commerce:register-webhooks`, so it **must be idempotent**: keep a subscription already at the URL, move one pointing elsewhere, never duplicate. Platforms without webhooks return `[]`. |
| `searchCustomers(term, limit)` | `Customer[]` from the store's whole customer list (not only shoppers who used the app) whose email or name matches `term`, best match or most recently active first, at most `limit`. At least `id` (the same id `customer()` returns for that shopper, which is what devices are linked by) and `email` (`''` if the account has none); `defaultAddress` may be null. An empty term returns `[]`. Only the client's portal calls it (the one-customer push picker), so it uses the store's admin credentials. The term is typed by the client: keep it from adding search operators. Never cached. |

`Order` derives `tracking_status` from `shipments` (unless the adapter sets it): `delivered` once any shipment has `deliveredAt`, `out_for_delivery` once any shipment exists, otherwise `order_placed`. Map the platform's shipments faithfully and the endpoint works unchanged.

## Shopper context

`ResolveCommerceContext` runs on `v1/catalog/*`, `v1/cart*` and `v1/checkout/*` and builds a `CommerceContext`:

- `language`: from `Accept-Language`, the first of `en`/`ar` the shopper accepts (`ar-AE,ar;q=0.9` gives `ar`). Null when the header is missing or names neither, so the store's main language applies. Current app builds send no header; forcing `en` would turn an Arabic-primary store's titles English.
- `country`: from the `country` query param, else the `X-Country` header. ISO 3166-1 alpha-2, case-insensitive, stored uppercase; null when absent. An unknown code is a 422 (`errors.country`).

The `CommerceProvider` binding and `CartService` pass it to `CommerceManager::forTenant($tenant, $context)`, which calls `withContext()` on the provider. Adapters apply it to every catalog and cart call where the platform supports it (translated titles and descriptions, per-country prices) and ignore what they can't use. Calls without a request (queued order creation, webhooks) use the default context: no language, no country. Adapters must leave unset values to the store's defaults, not substitute their own.

Shopify: every Storefront query and cart mutation is written with `StorefrontQueries::CONTEXT` (`$language: LanguageCode, $country: CountryCode` and `@inContext(language: $language, country: $country)`). Before sending, `StorefrontQueries::withContext()` keeps only the variables that are set: with no language and no country the operation has no `@inContext` at all and Shopify uses the store's main language and market. `createCart()` also sets `buyerIdentity.countryCode`, which fixes the cart's currency and prices. Admin API calls (orders) take no context.

Other platforms: WooCommerce and OpenCart need a multilingual plugin or extension for translations (**verify**); BigCommerce has multi-storefront locales and price lists per currency (**verify**); Adobe Commerce selects language and currency by store view, so map the context to a `Store` header (**verify**).

## Product attributes

`Product::$attributes` is a string map. Fill these neutral names whenever the store has the data, however the platform stores it (custom field, attribute, metafield):

| Name | What | Example | Where else |
|---|---|---|---|
| `origin` | Country or region the product comes from | `"Oman"` | |
| `pack_size` | Pack size as a short display string | `"1 kg"`, `"500 g"`, `"1 L"`, `"250 ml"`, `"12 pieces"`, `"6"` | `Variant::$packSize`: the variant's own value, else the product's |

The Grocery product card shows them as "origin • pack size". Values are display strings, not structured data: turn measurements into a number and a short unit (`kg`, `g`, `lb`, `oz`, `L`, `ml`, `cl`, `fl oz`), dropping trailing zeros (`1.0` becomes `1`). Leave a name out when the store has no value or one you can't read; don't send empty strings. Other keys (`material`, `care_instructions`, ...) are store-specific extras. `attributes` and `Variant::$options` always serialise as JSON objects (`{}` when empty), via `mapProperties()` in `SerializesData`.

Shopify reads them from metafields set in `config/commerce.php` (`commerce.shopify.metafields` for products, `commerce.shopify.variant_metafields` for variants; default `custom.origin` and `custom.pack_size`, both levels for `pack_size`). They're requested with `metafields(identifiers: [...])`, so missing ones come back null at no cost. `single_line_text_field`, `number_integer` and `number_decimal` are used as is (a number gets no unit: `"6"`); `weight` and `volume` (`{"value":1.0,"unit":"KILOGRAMS"}`) are formatted; other types (lists, metaobject references, ...) are skipped. **The metafield definitions must have Storefront API access enabled** in the Shopify admin (Settings > Custom data > the definition > Storefront access), or Shopify returns null and the attributes are missing.

## Ids

- Ids are **platform-native and opaque**: Shopify GIDs (`gid://shopify/Product/123`), WooCommerce numeric ids as strings, and so on.
- Only the adapter and `IdCodec` know what an id looks like. Controllers, home-screen sections (`product_ids`, link `value`), the database and the mobile app store ids and pass them back unchanged. They never parse or build them.
- Every id leaving the API goes through `IdCodec::encode()`, and every id coming in goes through `decode()`. Both are the identity today. If the public format ever changes, only that class changes, and `decode()` must keep accepting raw native ids.
- Cursors (`Page::$endCursor`) and facet tokens (`FacetValue::$token`) are opaque too. If a platform pages by number, encode the page number in the cursor string.
- Ids containing `/` (Shopify GIDs) can't be sent as a URL path segment. Path routes such as `/v1/orders/{order_id}/status` use order numbers for that reason.
- Check an id's shape before sending it to the platform. A malformed id is unknown: lookups return `null` and mutations throw `NotFoundException`. Don't let the platform's "invalid id" error become a 502. See `ShopifyProvider::ID_PATTERNS`.
- Ids only mean something on the client's current platform. Switching a client's platform means re-picking products on their home screen.
- Legacy ids are the adapter's job, not `IdCodec`'s. `ShopifyProvider` accepts the bare numeric ids older app builds, share links, wishlists and home layouts hold (`123`) for products, variants (cart lines and order lines), collections and orders, and turns them into GIDs itself. The app never builds `gid://shopify/...`.

## Money

`Money` is an integer amount in **minor units** plus an ISO 4217 code. `Money(1250, 'AED')` is 12.50 AED and `Money(1250, 'KWD')` is 1.250 KWD. Convert platform decimals with `Money::fromDecimal('12.5', 'AED')`. Never go through floats. JSON shape: `{"amount": 1250, "currency": "AED"}`.

## Errors

Throw `CommerceException` subclasses and never let a platform's own exception escape. The message is shown to the shopper, so keep it generic. Log the platform's detail (with `tenant_id`) and chain it as the previous exception. Lookups by id return `null` instead of throwing. If a platform can't do something, throw `UnsupportedFeatureException`; don't return empty data. For API requests, `bootstrap/app.php` renders them as `{"ok": false, "error": "..."}`:

| Exception | HTTP | Use for |
|---|---|---|
| `NotFoundException` | 404 | Unknown collection or cart on a mutating call |
| `UnsupportedFeatureException` | 422 | A filter, sort or feature the platform can't do |
| `RateLimitedException` | 429 | Platform throttling (429, cost limits) |
| `UnavailableException` | 503 | Timeouts, 5xx, maintenance |
| `UnauthorizedException` | 502 | Bad or revoked store credentials. This is the client's setup problem, not the shopper's. |
| `CommerceException` (base) | 502 | Anything else, e.g. validation errors from the platform |

## Caching

`CommerceManager::forTenant()` wraps every adapter in `CachingCommerceProvider`, so adapters don't cache catalog reads themselves. Keys are `commerce:{tenant_id}:v{version}:{method}:{sha1(platform, context, normalised args)}`, so each language and country has its own entries. TTLs: products and search 5 min, collections and categories 15 min, brands 1 h. Cart, order and customer calls (including `searchCustomers()`) are never cached. A missing language or country is part of the key too, so "no language" and `en` are cached separately. `CachingCommerceProvider::forget($tenant)` drops one client's entries by bumping the version; never call `Cache::flush()`. Any other cache an adapter keeps, such as auth tokens, must have `tenant_id` in the key. Option names and other filter values go into the key exactly as the adapter sends them to the store.

`v1/catalog/*` and `v1/orders/*` are rate-limited per app key + IP (`config/commerce.php`), which also caps the calls an adapter receives. `v1/catalog/search` with `collection_id` or `collection_slug` has an extra, tighter limit (`scoped_search`, 60/min by default), because each request can scan several result pages.

## Registering a platform

1. Create `app/Services/Commerce/<Platform>/<Platform>Provider.php` implementing `CommerceProvider`, plus a `<Platform>Mapper`. The mapper is the only code that reads platform field names.
2. Store the platform's credentials on the client record, encrypted. Add a migration if new columns are needed.
3. Register the platform in the `CommerceManager` constructor:

   ```php
   $this->extend('woocommerce', fn (Tenant $tenant, Container $container) => new WooCommerceProvider(
       $tenant,
       $container->make(WooCommerceClient::class),
   ));
   ```

4. Set `tenants.commerce_platform` to the key for the clients on that platform.

No controller, resource or route changes should be needed. If they are, the interface is missing something; extend it and `ShopifyProvider` together.

## Running the adapter test kit

1. Record real API responses (sanitised) under `tests/Fixtures/Commerce/<Platform>/`.
2. Write a fixture router like `tests/Support/Commerce/ShopifyFixtures.php` that answers `Http::fake()` by endpoint and parameters.
3. Add `tests/Feature/Commerce/<Platform>ProviderTest.php`:

   ```php
   class WooCommerceProviderTest extends AdapterTestKit
   {
       protected function setUp(): void
       {
           parent::setUp();
           WooCommerceFixtures::fake();
       }

       protected function tenantAttributes(): array
       {
           return ['name' => 'Kit Store', 'status' => 'active', 'commerce_platform' => 'woocommerce' /* + credentials */];
       }

       protected function provider(): CommerceProvider
       {
           return app(CommerceManager::class)->forTenant($this->tenant);
       }

       protected function knownIds(): array
       {
           return ['product' => '101', 'product_slug' => 'linen-shirt', /* every key in AdapterTestKit::knownIds() */];
       }
   }
   ```

4. Run `php artisan test --filter WooCommerceProviderTest`. The adapter is done when the whole kit passes and a checkout (session, confirm, order) works against faked HTTP. Put platform-specific edge cases (error mapping, odd payloads) in a separate test, like `ShopifyProviderErrorsTest`.

Endpoint tests don't need a real adapter. Register the in-memory fake with `app(CommerceManager::class)->extend('fake', fn () => FakeCommerceProvider::withSampleCatalog())` and give the test client `commerce_platform = 'fake'`.

## Shopify notes

- **Filters without a collection.** The root `products` query only takes a search-syntax string, which can't express option or facet filters. When `ProductQuery` has `options` or `facetTokens` but no collection, `ShopifyProvider` runs `search` for every product (`ShopifyProvider::ALL_PRODUCTS_TERM`, `*`) with `productFilters`. Search sorts by relevance or price only, so other sorts fall back to relevance there. **Verify** on a real store that `*` returns the whole catalog.
- **Search within a collection.** Storefront search can't be scoped to a collection and collection product lists can't take a search term. `search()` with a collection resolves it (404 if unknown), then scans search results with a light query (`SEARCH_SCAN`: cursor, product id and `collections(first: 250)` only, 50 per page) and keeps ids whose collections include it. It stops when the page is full, after 5 pages, or once `SCOPED_SEARCH_BUDGET_SECONDS` (8 s) have passed, then reads the kept products in one `nodes(ids:)` call with the normal product fields. `end_cursor` is the cursor of the last result read, so the next page resumes exactly there. A page can come back short or empty with `has_next_page` true; keep paging. `total_count` is null, and facet counts cover the whole search, not just the collection.
- **Categories.** Menu items keep Shopify's type: `COLLECTION` becomes `collection` (or `other` if the collection isn't published), `HTTP` becomes `url`, `PAGE` `page`, `PRODUCT` `product`, everything else `other`. The tree mirrors the menu: collection items under a link or `other` parent stay nested under it. Before the parity pass they were lifted to the top level and the parent dropped, so an app that only showed top-level collections must now walk into link parents too.
- **Origin and pack size.** From metafields that need Storefront API access; see [Product attributes](#product-attributes). Cart lines don't read them, so `pack_size` is null on cart variants.
- **Webhooks.** `registerWebhooks()` lists the app's subscriptions for `ShopifyProvider::WEBHOOK_TOPICS` (`webhookSubscriptions`), then updates or creates each with `webhookSubscriptionUpdate`/`webhookSubscriptionCreate` (`uri`, JSON). Compliance topics can't be subscribed by API; see [SHOPIFY_COMPLIANCE.md](SHOPIFY_COMPLIANCE.md).
- **Customer search.** `searchCustomers()` uses the Admin API `customers(query:, sortKey: UPDATED_AT, reverse: true)` and needs the **`read_customers`** scope (Protected Customer Data: name and email fields). Each word of the term becomes a prefix term (`sara*`); characters other than letters, digits and `@ . _ + -` are dropped, a leading `-` (negation) and the words `AND`/`OR`/`NOT` too, so the term can't add filters. Email and phone come from `defaultEmailAddress` / `defaultPhoneNumber`. Without the scope Shopify answers `ACCESS_DENIED`, which surfaces as `CommerceException`; the portal then falls back to the shoppers seen in the app (`known_customers`). **Verify** on a real store that prefix terms match partial emails (`sara@exa*`).
- **Product URL and brand.** `url` is `onlineStoreUrl`, or `https://{shop domain}/products/{handle}` when the product isn't on the Online Store channel. `brandId` is the vendor name, the same value as `Brand::$id`.

## Platform notes

Starting points from public API docs, not tested yet. Anything marked **verify** must be checked against the platform's current docs and a real store before building.

| | WooCommerce | BigCommerce | Adobe Commerce (Magento 2) | OpenCart |
|---|---|---|---|---|
| **Auth** | REST API v3 consumer key and secret (Basic auth over HTTPS). Store API (`wc/store/v1`) needs no key for catalog and cart. | Store API account `X-Auth-Token` for REST. Storefront GraphQL token for catalog and cart (**verify** token scopes). | Integration access token for REST/GraphQL admin calls. Bearer use of integration tokens is off by default since 2.4.4 (**verify** per store). Storefront GraphQL works without a token for guests. Store view chosen with the `Store` header. | Core API user and key returning a session `api_token` (**verify** 3.x vs 4.x). Many stores will need a companion extension. |
| **Catalog** | `wc/v3/products`, variations fetched per product. `page`/`per_page` paging, so encode the page in the cursor. Store API exposes attribute counts usable as facets (**verify**). | Catalog API v3 products with variants. GraphQL Storefront has cursor paging and search filters/facets (**verify**). | GraphQL `products` with filters, sort and aggregations (native facets). `pageSize`/`currentPage` paging. Configurable products map to variants. | No full core REST catalog (**verify**); likely needs an extension. No facets. |
| **Menu / categories** | Product categories are hierarchical. The site menu is in `wp/v2/menus` and menu items on WP 5.9+ (**verify**, needs auth). | Category trees API (**verify** multi-storefront). | Category tree with `include_in_menu`. | Categories with the "top" flag are the menu. |
| **Brands** | Brands taxonomy in core since WooCommerce 9.6 (**verify**), otherwise a product attribute or plugin. | Native `catalog/brands`. | None in core. Usually a `manufacturer`/`brand` attribute; map its options (**verify** per store). | Native manufacturers. |
| **Cart** | Native: Store API cart with a `Cart-Token` header (**verify** token lifetime). Fallback: emulate server-side. | Native: Carts API (`/v3/carts`) or GraphQL cart mutations. | Native: quote via GraphQL (`createGuestCart`, `addProductsToCart`) with masked cart ids. | Core `api/cart` is session-bound and meant for the admin (**verify**). Plan to emulate server-side. |
| **Order creation** | `POST wc/v3/orders` with line items and addresses. Mark paid with `set_paid: true` or status `processing`. | `POST /v2/orders` (v2 API, numeric ids). Mark paid via `status_id` (**verify** which status). | Set addresses and an offline payment method on the cart, then `placeOrder`. Mark paid by creating an offline invoice (`POST /V1/order/{id}/invoice`) (**verify**). | `api/order/add` on the session cart (**verify**). Mark paid by adding order history with a paid `order_status_id`. |
| **Known gaps** | No cursor paging. N+1 calls for variations. Shipment tracking needs a plugin (Shipment Tracking), so `shipments` may be empty. | Orders API is v2 with its own money and status formats. Rate limits depend on plan. | Multi-store and store views (currency per view). Tracking comes from shipments (`/V1/shipment`). Pick one API family (GraphQL or REST) per call type. | Big differences between 3.x and 4.x. No core shipment tracking. Probably needs an extension for catalog and cart. |

"Emulate server-side" means the adapter stores cart lines in YottoCode's database (per client, keyed by the cart id it returns), prices them with `productsByIds()` on read, and only sends lines to the store in `createOrder()`. It still returns the same `Cart` DTO, so the API and app don't change.

## Follow-ups

Not done yet. Pick these up when they become relevant:

- **Lookup before create.** If `createOrder()` succeeds but the response is lost, the retry creates a second order. Orders now carry the session uuid (Shopify `sourceIdentifier`). Before `createOrder()`, search for an order with that uuid and adopt it. Needs a provider method, e.g. `findOrderBySession()`.
- **Cache invalidation.** `CachingCommerceProvider::forget()` exists but isn't called yet. Wire it to store webhooks (product, collection, menu updates) and to the "refresh catalog" action in the portal.
- **Id encoding.** `IdCodec` is the identity. Values that look like ids but aren't named `id`/`*_id`/`*_ids` (for example link `value` in home sections) aren't encoded by `encodeArray()`. Mark them explicitly before switching to an encoded format. Encoding would also make GIDs usable in URL paths.
- **Facet tokens.** Shopify facet tokens are its raw filter JSON. They're opaque to clients but tied to Shopify; another adapter needs its own token format, and tokens don't survive a platform switch.
- **Cart country changes.** `createCart()` sets the buyer's country, but an existing cart keeps its country (and currency) when the shopper switches country. Update the cart's buyer identity (`cartBuyerIdentityUpdate` on Shopify) when the context country differs from the cart's.
- **Raw order snapshot.** `shopify_orders_mapping.shopify_order_data` stores the neutral `Order` at creation, not the platform's raw response. Add a raw snapshot column if support needs the original payload.

