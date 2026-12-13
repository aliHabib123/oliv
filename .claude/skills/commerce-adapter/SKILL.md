---
name: commerce-adapter
description: Build or extend a YottoCode commerce platform adapter behind the CommerceProvider interface: Shopify now; WooCommerce, BigCommerce, Adobe Commerce, OpenCart later. Covers the interface, DTO mapping, per-client credentials, caching and the shared adapter test kit. Use for card 2.1 and any future platform card.
---

# commerce-adapter

The mobile app and controllers only know YottoCode's platform-neutral contract. Each store platform is an adapter.

## Layout (backend)
- `app/Services/Commerce/Contracts/CommerceProvider.php`: interface
- `app/Services/Commerce/Data/`: DTOs: `Product`, `Variant`, `Collection`, `Category`, `Brand`, `Cart`, `CartLine`, `Order`, `Customer`, `Money` (amount in minor units + currency), `Image`, `Paginated<T>` (cursor-based)
- `app/Services/Commerce/<Platform>/`: adapter + mappers; reuse existing clients (for Shopify: `ShopifyStorefrontService`, `ShopifyAdminService`, `ShopifyAdminTokenService`)
- `app/Services/Commerce/CommerceManager.php`: resolves the adapter from the client's platform (`tenants.commerce_platform`, default `shopify`)
- `tests/Feature/Commerce/AdapterTestKit.php`: shared tests every adapter runs against faked HTTP responses

## Interface (minimum)
Catalog: `products(filter, cursor)`, `product(id|handle)`, `search(query, cursor)`, `collections()`, `categories()` (from the store's menu), `brands()`.
Cart: `createCart`, `getCart`, `addLines`, `updateLines`, `removeLines`.
Orders: `createOrder(CheckoutSession)`, `markPaid(order, transaction)`, `order(id)`, `ordersForCustomer`.
Each method returns DTOs, never raw platform arrays.

## Rules
- IDs leave the API as opaque strings (`base64("<platform>:<id>")`), so the app never parses platform IDs.
- Platform credentials stay on the tenant (encrypted), resolved by the adapter. Nothing platform-specific goes in controllers, resources or the mobile app.
- Cache per client and endpoint (`commerce:{tenant_id}:{method}:{hash}`), short TTLs for stock and price.
- Map platform errors to `CommerceException` subclasses (`NotFound`, `RateLimited`, `Unauthorized`, `Unavailable`).
- A new adapter is done when it passes the whole test kit and checkout → order works with faked HTTP. Document unsupported features (e.g. brands on OpenCart) with an explicit `UnsupportedFeature` rather than empty data.
