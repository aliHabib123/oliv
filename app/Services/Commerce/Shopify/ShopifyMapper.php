<?php

namespace App\Services\Commerce\Shopify;

use App\Services\Commerce\Data\Address;
use App\Services\Commerce\Data\Cart;
use App\Services\Commerce\Data\CartLine;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\CategoryType;
use App\Services\Commerce\Data\Collection;
use App\Services\Commerce\Data\Customer;
use App\Services\Commerce\Data\CustomerAddress;
use App\Services\Commerce\Data\Facet;
use App\Services\Commerce\Data\FacetType;
use App\Services\Commerce\Data\FacetValue;
use App\Services\Commerce\Data\FulfillmentStatus;
use App\Services\Commerce\Data\Image;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Order;
use App\Services\Commerce\Data\OrderLine;
use App\Services\Commerce\Data\PaymentStatus;
use App\Services\Commerce\Data\Product;
use App\Services\Commerce\Data\ProductOption;
use App\Services\Commerce\Data\Shipment;
use App\Services\Commerce\Data\ShipmentItem;
use App\Services\Commerce\Data\StoreBranding;
use App\Services\Commerce\Data\StoreCountry;
use App\Services\Commerce\Data\StoreLanguage;
use App\Services\Commerce\Data\StoreMarkets;
use App\Services\Commerce\Data\StoreSettings;
use App\Services\Commerce\Data\Tracking;
use App\Services\Commerce\Data\TrackingStatus;
use App\Services\Commerce\Data\Variant;
use Illuminate\Support\Arr;

/**
 * Maps Shopify Storefront/Admin payloads to neutral DTOs. The only place Shopify
 * field names are read.
 */
final class ShopifyMapper
{
    private const WEIGHT_UNITS = [
        'g' => 'g', 'grams' => 'g',
        'kg' => 'kg', 'kilograms' => 'kg',
        'oz' => 'oz', 'ounces' => 'oz',
        'lb' => 'lb', 'pounds' => 'lb',
    ];

    private const VOLUME_UNITS = [
        'ml' => 'ml', 'milliliters' => 'ml',
        'cl' => 'cl', 'centiliters' => 'cl',
        'l' => 'L', 'liters' => 'L',
        'm3' => 'm³', 'cubic_meters' => 'm³',
        'us_fl_oz' => 'fl oz', 'fluid_ounces' => 'fl oz',
        'us_pt' => 'pt', 'pints' => 'pt',
        'us_qt' => 'qt', 'quarts' => 'qt',
        'us_gal' => 'gal', 'gallons' => 'gal',
        'imp_fl_oz' => 'imp fl oz', 'imperial_fluid_ounces' => 'imp fl oz',
        'imp_pt' => 'imp pt', 'imperial_pints' => 'imp pt',
        'imp_qt' => 'imp qt', 'imperial_quarts' => 'imp qt',
        'imp_gal' => 'imp gal', 'imperial_gallons' => 'imp gal',
    ];

    /**
     * @param  string|null  $storeUrl  e.g. "https://acme.myshopify.com", for product URLs
     *                                 when the product isn't on the Online Store channel
     * @param  array<string, array{namespace: string, key: string}>  $metafields  neutral attribute name => product metafield
     * @param  array<string, array{namespace: string, key: string}>  $variantMetafields  neutral name => variant metafield
     */
    public function __construct(
        private ?string $storeUrl = null,
        private array $metafields = [],
        private array $variantMetafields = [],
    ) {}

    /**
     * The vendor is both the brand name and its id.
     */
    public function product(array $node): Product
    {
        $vendor = trim($node['vendor'] ?? '') ?: null;
        $attributes = $this->attributes($node['metafields'] ?? [], $this->metafields);

        return new Product(
            id: $node['id'],
            title: $node['title'] ?? '',
            slug: $node['handle'] ?? null,
            description: $node['description'] ?? '',
            descriptionHtml: $node['descriptionHtml'] ?? null,
            brand: $vendor,
            productType: ($node['productType'] ?? '') ?: null,
            tags: array_values($node['tags'] ?? []),
            available: (bool) ($node['availableForSale'] ?? false),
            minPrice: $this->money(Arr::get($node, 'priceRange.minVariantPrice')),
            maxPrice: $this->money(Arr::get($node, 'priceRange.maxVariantPrice')),
            compareAtPrice: $this->positiveMoney(Arr::get($node, 'compareAtPriceRange.minVariantPrice')),
            featuredImage: $this->image($node['featuredImage'] ?? null),
            images: $this->list(Arr::get($node, 'images.nodes', []), fn (array $image) => $this->image($image)),
            options: $this->list($node['options'] ?? [], fn (array $option) => new ProductOption(
                name: $option['name'] ?? '',
                values: array_values(array_map(
                    fn ($value) => is_array($value) ? ($value['name'] ?? '') : (string) $value,
                    $option['optionValues'] ?? $option['values'] ?? [],
                )),
            )),
            variants: $this->list(Arr::get($node, 'variants.nodes', []), fn (array $variant) => $this->variant($variant, $attributes['pack_size'] ?? null)),
            collectionIds: array_values(array_filter(Arr::pluck(Arr::get($node, 'collections.nodes', []), 'id'))),
            attributes: $attributes,
            brandId: $vendor,
            url: ($node['onlineStoreUrl'] ?? '') ?: $this->productUrl($node['handle'] ?? null),
        );
    }

    /**
     * @param  string|null  $packSize  the product's pack size, used when the variant has none
     */
    public function variant(array $node, ?string $packSize = null): Variant
    {
        return new Variant(
            id: $node['id'],
            title: $node['title'] ?? '',
            price: $this->money($node['price'] ?? null) ?? new Money(0, 'USD'),
            available: (bool) ($node['availableForSale'] ?? false),
            compareAtPrice: $this->positiveMoney($node['compareAtPrice'] ?? null),
            sku: ($node['sku'] ?? '') ?: null,
            options: collect($node['selectedOptions'] ?? [])
                ->mapWithKeys(fn (array $option) => [$option['name'] => $option['value']])
                ->all(),
            image: $this->image($node['image'] ?? null),
            quantityAvailable: isset($node['quantityAvailable']) ? (int) $node['quantityAvailable'] : null,
            packSize: $this->attributes($node['metafields'] ?? [], $this->variantMetafields)['pack_size'] ?? $packSize,
        );
    }

    public function collection(array $node): Collection
    {
        return new Collection(
            id: $node['id'],
            title: $node['title'] ?? '',
            slug: $node['handle'] ?? null,
            description: $node['description'] ?? '',
            image: $this->image($node['image'] ?? null),
        );
    }

    /**
     * Every menu item becomes a category. Items linking to a collection get its id;
     * the rest keep their URL and type, and the linked product's or page's handle.
     *
     * @return list<Category>
     */
    public function categories(array $items): array
    {
        return $this->list($items, function (array $item) {
            if (empty($item['id'])) {
                return null;
            }

            $resource = is_array($item['resource'] ?? null) ? $item['resource'] : [];
            $type = match ($item['type'] ?? '') {
                'COLLECTION' => empty($resource['id']) ? CategoryType::Other : CategoryType::Collection,
                'HTTP' => CategoryType::Url,
                'PAGE' => CategoryType::Page,
                'PRODUCT' => CategoryType::Product,
                default => CategoryType::Other,
            };

            return new Category(
                id: $item['id'],
                title: ($item['title'] ?? '') ?: ($resource['title'] ?? ''),
                collectionId: $type === CategoryType::Collection ? $resource['id'] : null,
                slug: $resource['handle'] ?? null,
                image: $this->image($resource['image'] ?? $resource['featuredImage'] ?? null),
                children: $this->categories($item['items'] ?? []),
                type: $type,
                url: ($item['url'] ?? '') ?: null,
            );
        });
    }

    /**
     * Shopify facet values carry an `input` JSON object; it becomes the opaque token.
     */
    public function facet(array $filter): Facet
    {
        return new Facet(
            id: $filter['id'],
            label: $filter['label'] ?? '',
            type: match ($filter['type'] ?? 'LIST') {
                'PRICE_RANGE' => FacetType::PriceRange,
                'BOOLEAN' => FacetType::Boolean,
                default => FacetType::List,
            },
            values: $this->list($filter['values'] ?? [], fn (array $value) => new FacetValue(
                id: $value['id'],
                label: $value['label'] ?? '',
                token: is_string($value['input'] ?? null) ? $value['input'] : json_encode($value['input'] ?? []),
                count: (int) ($value['count'] ?? 0),
            )),
        );
    }

    public function cart(array $node): Cart
    {
        return new Cart(
            id: $node['id'],
            lines: $this->list(Arr::get($node, 'lines.nodes', []), function (array $line) {
                $merchandise = $line['merchandise'] ?? [];

                if (empty($merchandise['id'])) {
                    return null;
                }

                return new CartLine(
                    id: $line['id'],
                    quantity: (int) ($line['quantity'] ?? 0),
                    variant: $this->variant($merchandise),
                    productId: Arr::get($merchandise, 'product.id', ''),
                    productTitle: Arr::get($merchandise, 'product.title', ''),
                    productSlug: Arr::get($merchandise, 'product.handle'),
                    total: $this->money(Arr::get($line, 'cost.totalAmount')),
                    productImage: $this->image(Arr::get($merchandise, 'product.featuredImage')),
                );
            }),
            totalQuantity: (int) ($node['totalQuantity'] ?? 0),
            subtotal: $this->money(Arr::get($node, 'cost.subtotalAmount')),
            total: $this->money(Arr::get($node, 'cost.totalAmount')),
        );
    }

    /**
     * Maps the normalised array returned by ShopifyAdminService::getOrderStatus().
     */
    public function order(array $data): Order
    {
        $currency = Arr::get($data, 'total.currency', 'USD');
        $discount = Arr::get($data, 'total.discount');

        return new Order(
            id: $data['order_id'],
            number: $data['order_name'] ?? null,
            total: Money::fromDecimal(Arr::get($data, 'total.total', '0'), $currency),
            subtotal: Money::fromDecimal(Arr::get($data, 'total.subtotal', '0'), $currency),
            shipping: Money::fromDecimal(Arr::get($data, 'total.shipping', '0'), $currency),
            tax: Money::fromDecimal(Arr::get($data, 'total.tax', '0'), $currency),
            paymentStatus: PaymentStatus::tryFrom($data['financial_status'] ?? '') ?? PaymentStatus::Unknown,
            fulfillmentStatus: $this->fulfillmentStatus($data['fulfillment_status'] ?? ''),
            email: $data['email'] ?? null,
            phone: $data['phone'] ?? null,
            createdAt: $data['created_at'] ?? null,
            cancelledAt: $data['cancelled_at'] ?? null,
            cancelReason: isset($data['cancel_reason']) ? strtolower($data['cancel_reason']) : null,
            shippingAddress: $this->orderAddress($data['shipping_address'] ?? null),
            lines: $this->list($data['line_items'] ?? [], fn (array $line) => new OrderLine(
                title: $line['title'] ?? '',
                quantity: (int) ($line['quantity'] ?? 0),
                total: Money::fromDecimal($line['total'] ?? '0', $currency),
                variantTitle: $line['variant_title'] ?? null,
                sku: $line['sku'] ?? null,
                variantId: $line['variant_id'] ?? null,
                productId: $line['product_id'] ?? null,
                image: $this->image($line['image'] ?? null),
                options: $this->options($line['options'] ?? []),
                unitPrice: isset($line['unit_price']) ? Money::fromDecimal($line['unit_price'], $currency) : null,
            )),
            shipments: $this->list($data['fulfillments'] ?? [], fn (array $fulfillment) => new Shipment(
                id: $fulfillment['id'],
                status: $fulfillment['status'] ?? 'unknown',
                tracking: $this->list($fulfillment['tracking'] ?? [], fn (array $tracking) => new Tracking(
                    company: $tracking['company'] ?? null,
                    number: $tracking['number'] ?? null,
                    url: $tracking['url'] ?? null,
                )),
                items: $this->list($fulfillment['items'] ?? [], fn (array $item) => new ShipmentItem(
                    title: $item['title'] ?? '',
                    quantity: (int) ($item['quantity'] ?? 0),
                )),
                createdAt: $fulfillment['created_at'] ?? null,
                updatedAt: $fulfillment['updated_at'] ?? null,
                deliveredAt: $fulfillment['delivered_at'] ?? null,
                estimatedDeliveryAt: $fulfillment['estimated_delivery_at'] ?? null,
            )),
            discount: $discount === null ? null : Money::fromDecimal($discount, $currency),
            paymentMethod: $this->paymentMethod($data['payment_gateways'] ?? []),
            billingAddress: $this->orderAddress($data['billing_address'] ?? null),
        );
    }

    /**
     * An order from the Storefront API's customer order list (summary fields only).
     * `delivered` comes from the Admin API, which alone knows delivery dates.
     */
    public function customerOrder(array $node, bool $delivered = false): Order
    {
        return new Order(
            id: $this->orderId($node['id']),
            number: $node['name'] ?? null,
            total: $this->money($node['totalPrice'] ?? null),
            subtotal: $this->money($node['subtotalPrice'] ?? null),
            paymentStatus: PaymentStatus::tryFrom(strtolower($node['financialStatus'] ?? '')) ?? PaymentStatus::Unknown,
            fulfillmentStatus: $this->fulfillmentStatus($node['fulfillmentStatus'] ?? ''),
            createdAt: $node['processedAt'] ?? null,
            cancelledAt: $node['canceledAt'] ?? null,
            cancelReason: isset($node['cancelReason']) ? strtolower($node['cancelReason']) : null,
            lines: $this->list(Arr::get($node, 'lineItems.nodes', []), fn (array $line) => new OrderLine(
                title: $line['title'] ?? '',
                quantity: (int) ($line['quantity'] ?? 0),
            )),
            trackingStatus: match (true) {
                $delivered => TrackingStatus::Delivered,
                ($node['successfulFulfillments'] ?? []) !== [] => TrackingStatus::OutForDelivery,
                default => TrackingStatus::OrderPlaced,
            },
        );
    }

    /**
     * Storefront order ids carry a `?key=` access key; the plain GID is the order's id
     * everywhere else (Admin API, /v1/orders/{id}/status).
     */
    public function orderId(string $id): string
    {
        return strtok($id, '?');
    }

    public function customer(array $node): Customer
    {
        $default = $node['defaultAddress'] ?? null;
        $phone = $node['phone'] ?? null;

        return new Customer(
            id: $node['id'],
            email: (string) ($node['email'] ?? ''),
            firstName: ($node['firstName'] ?? '') ?: null,
            lastName: ($node['lastName'] ?? '') ?: null,
            phone: is_string($phone) && preg_match('/^\+[1-9][0-9]{6,14}$/', $phone) ? $phone : null,
            acceptsMarketing: (bool) ($node['acceptsMarketing'] ?? false),
            defaultAddress: is_array($default) && ! empty($default['id']) ? $this->customerAddress($default, true) : null,
        );
    }

    /**
     * Card 8.12: a customer read by id through the Admin API (AdminCustomerQueries::CUSTOMER).
     */
    public function adminCustomer(array $node): Customer
    {
        $default = $node['defaultAddress'] ?? null;
        $phone = $node['defaultPhoneNumber']['phoneNumber'] ?? null;

        return new Customer(
            id: $node['id'],
            email: (string) ($node['defaultEmailAddress']['emailAddress'] ?? ''),
            firstName: ($node['firstName'] ?? '') ?: null,
            lastName: ($node['lastName'] ?? '') ?: null,
            phone: is_string($phone) && preg_match('/^\+[1-9][0-9]{6,14}$/', $phone) ? $phone : null,
            acceptsMarketing: Arr::get($node, 'defaultEmailAddress.marketingState') === 'SUBSCRIBED',
            defaultAddress: is_array($default) && ! empty($default['id']) ? $this->customerAddress($default, true) : null,
        );
    }

    /**
     * Card 8.12: an order from the Admin API's list of a customer's orders (summary fields only).
     */
    public function adminCustomerOrder(array $node): Order
    {
        $fulfillments = array_values(array_filter($node['fulfillments'] ?? [], 'is_array'));

        return new Order(
            id: $this->orderId($node['id']),
            number: $node['name'] ?? null,
            total: $this->money(Arr::get($node, 'totalPriceSet.shopMoney')),
            subtotal: $this->money(Arr::get($node, 'subtotalPriceSet.shopMoney')),
            paymentStatus: PaymentStatus::tryFrom(strtolower($node['displayFinancialStatus'] ?? '')) ?? PaymentStatus::Unknown,
            fulfillmentStatus: $this->fulfillmentStatus($node['displayFulfillmentStatus'] ?? ''),
            createdAt: $node['processedAt'] ?? null,
            cancelledAt: $node['cancelledAt'] ?? null,
            cancelReason: isset($node['cancelReason']) ? strtolower($node['cancelReason']) : null,
            lines: $this->list(Arr::get($node, 'lineItems.nodes', []), fn (array $line) => new OrderLine(
                title: $line['title'] ?? '',
                quantity: (int) ($line['quantity'] ?? 0),
            )),
            trackingStatus: match (true) {
                collect($fulfillments)->contains(fn (array $f) => ! empty($f['deliveredAt'])) => TrackingStatus::Delivered,
                collect($fulfillments)->contains(fn (array $f) => ($f['status'] ?? null) === 'SUCCESS') => TrackingStatus::OutForDelivery,
                default => TrackingStatus::OrderPlaced,
            },
        );
    }

    /**
     * A customer node from the Admin API's customer search.
     */
    public function searchedCustomer(array $node): Customer
    {
        $phone = $node['defaultPhoneNumber']['phoneNumber'] ?? null;

        return new Customer(
            id: $node['id'],
            email: (string) ($node['defaultEmailAddress']['emailAddress'] ?? ''),
            firstName: ($node['firstName'] ?? '') ?: null,
            lastName: ($node['lastName'] ?? '') ?: null,
            phone: is_string($phone) && preg_match('/^\+[1-9][0-9]{6,14}$/', $phone) ? $phone : null,
        );
    }

    /**
     * The free-text area is kept in Shopify's `company` field, the only free field a
     * Shopify address has; `province` there is the region (e.g. Dubai) and comes back
     * as provinceCode.
     */
    public function customerAddress(array $node, bool $isDefault): CustomerAddress
    {
        $provinceCode = ($node['provinceCode'] ?? '') ?: null;

        return new CustomerAddress(
            id: $this->addressId($node['id']),
            isDefault: $isDefault,
            firstName: (string) ($node['firstName'] ?? ''),
            lastName: (string) ($node['lastName'] ?? ''),
            address1: (string) ($node['address1'] ?? ''),
            address2: ($node['address2'] ?? '') ?: null,
            city: (string) ($node['city'] ?? ''),
            province: ($node['company'] ?? '') ?: null,
            provinceCode: $provinceCode && preg_match('/^[A-Z0-9]{1,3}$/', $provinceCode) ? $provinceCode : null,
            countryCode: (string) ($node['countryCodeV2'] ?? ''),
            zip: ($node['zip'] ?? '') ?: null,
            phone: ($node['phone'] ?? '') ?: null,
        );
    }

    /**
     * Storefront address ids carry the shopper's access token in the query string; it
     * must never leave the server.
     */
    public function addressId(string $id): string
    {
        if (! str_contains($id, '?')) {
            return $id;
        }

        [$base, $query] = explode('?', $id, 2);
        $params = array_values(array_filter(explode('&', $query), fn (string $pair) => $pair !== '' && ! str_starts_with($pair, 'customer_access_token=')));

        return $params === [] ? $base : $base.'?'.implode('&', $params);
    }

    /**
     * Maps the result of ShopifyAdminService::createOrder().
     */
    public function createdOrder(array $result): Order
    {
        $total = Arr::get($result, 'order_data.totalPriceSet.shopMoney');

        return new Order(
            id: $result['order_id'],
            number: ($result['order_name'] ?? '') ?: null,
            total: $this->money($total),
            paymentStatus: PaymentStatus::Pending,
            fulfillmentStatus: FulfillmentStatus::Unfulfilled,
        );
    }

    private function orderAddress(mixed $address): ?Address
    {
        if (! is_array($address)) {
            return null;
        }

        return new Address(
            firstName: $address['firstName'] ?? null,
            lastName: $address['lastName'] ?? null,
            address1: $address['address1'] ?? null,
            address2: $address['address2'] ?? null,
            city: $address['city'] ?? null,
            province: $address['province'] ?? null,
            country: $address['country'] ?? null,
            postalCode: $address['zip'] ?? null,
            phone: $address['phone'] ?? null,
            provinceCode: $address['provinceCode'] ?? null,
            countryCode: $address['countryCodeV2'] ?? null,
            area: ($address['company'] ?? '') ?: null,
        );
    }

    /**
     * @return array<string, string>
     */
    private function options(array $selected): array
    {
        return collect($selected)
            ->filter(fn ($option) => is_array($option) && isset($option['name'], $option['value']))
            ->mapWithKeys(fn (array $option) => [$option['name'] => (string) $option['value']])
            ->all();
    }

    /**
     * Shopify's "manual" gateway is how our own checkout marks orders paid, not a
     * method the shopper chose; the caller fills that in from the checkout.
     *
     * @param  list<string>  $gateways
     */
    private function paymentMethod(array $gateways): ?string
    {
        $name = collect($gateways)->first(fn ($gateway) => is_string($gateway) && $gateway !== '' && strtolower($gateway) !== 'manual');

        return $name ?: null;
    }

    public function storeSettings(array $data): StoreSettings
    {
        $payment = Arr::get($data, 'shop.paymentSettings', []);
        $languages = collect([Arr::get($data, 'localization.language'), ...Arr::get($data, 'localization.availableLanguages', [])])
            ->filter(fn ($language) => ! empty($language['isoCode']))
            ->map(fn (array $language) => new StoreLanguage($this->languageCode($language['isoCode']), $language['endonymName'] ?? $language['isoCode']))
            ->unique('code')
            ->values()
            ->all();

        return new StoreSettings(
            currency: $payment['currencyCode'] ?? 'USD',
            country: $payment['countryCode'] ?? null,
            cardBrands: array_values($payment['acceptedCardBrands'] ?? []),
            digitalWallets: array_values($payment['supportedDigitalWallets'] ?? []),
            languages: $languages,
        );
    }

    public function storeMarkets(array $data): StoreMarkets
    {
        $countries = collect(Arr::get($data, 'localization.availableCountries', []))
            ->filter(fn ($country) => is_string($country['isoCode'] ?? null) && is_string($country['currency']['isoCode'] ?? null))
            ->map(fn (array $country) => new StoreCountry(
                code: $country['isoCode'],
                name: filled($country['name'] ?? null) ? $country['name'] : $country['isoCode'],
                currency: $country['currency']['isoCode'],
                currencySymbol: filled($country['currency']['symbol'] ?? null) ? $country['currency']['symbol'] : null,
            ))
            ->unique('code')
            ->values()
            ->all();

        return new StoreMarkets($countries, Arr::get($data, 'localization.country.isoCode'));
    }

    public function storeBranding(array $data): StoreBranding
    {
        return new StoreBranding(
            name: Arr::get($data, 'shop.name'),
            logoUrl: Arr::get($data, 'shop.brand.logo.image.url'),
            primaryColor: Arr::get($data, 'shop.brand.colors.primary.0.background'),
            secondaryColor: Arr::get($data, 'shop.brand.colors.secondary.0.background'),
        );
    }

    /**
     * Shopify's LanguageCode ("EN", "PT_BR") as "en" / "pt-BR".
     */
    private function languageCode(string $isoCode): string
    {
        [$language, $region] = array_pad(explode('_', $isoCode, 2), 2, null);

        return strtolower($language).($region ? '-'.strtoupper($region) : '');
    }

    public function money(?array $money): ?Money
    {
        if (! isset($money['amount'], $money['currencyCode'])) {
            return null;
        }

        return Money::fromDecimal((string) $money['amount'], $money['currencyCode']);
    }

    public function image(?array $image): ?Image
    {
        if (empty($image['url'])) {
            return null;
        }

        return new Image(
            url: $image['url'],
            alt: $image['altText'] ?? null,
            width: isset($image['width']) ? (int) $image['width'] : null,
            height: isset($image['height']) ? (int) $image['height'] : null,
        );
    }

    /**
     * Configured metafields become their neutral name with a display string; any
     * other metafield keeps its key and raw value.
     *
     * @param  array<string, array{namespace: string, key: string}>  $neutral
     * @return array<string, string>
     */
    private function attributes(array $metafields, array $neutral): array
    {
        $attributes = [];

        foreach ($metafields as $field) {
            if (! is_array($field) || ! isset($field['key'])) {
                continue;
            }

            $name = collect($neutral)->search(fn ($identifier) => is_array($identifier)
                && ($identifier['namespace'] ?? null) === ($field['namespace'] ?? null)
                && ($identifier['key'] ?? null) === $field['key']);

            $value = $name === false ? (string) ($field['value'] ?? '') : $this->displayValue($field);

            if ($value !== null && $value !== '') {
                $attributes[$name === false ? $field['key'] : $name] = $value;
            }
        }

        return $attributes;
    }

    /**
     * A metafield as a short display string: text and numbers as is ("6", no
     * unit), weight and volume as "1 kg" or "250 ml". Null for other types and
     * unreadable values.
     */
    private function displayValue(array $field): ?string
    {
        $value = $field['value'] ?? null;

        if (! is_string($value)) {
            return null;
        }

        $units = match ($field['type'] ?? null) {
            'number_integer', 'number_decimal' => is_numeric(trim($value)) ? null : false,
            'single_line_text_field' => null,
            'weight' => self::WEIGHT_UNITS,
            'volume' => self::VOLUME_UNITS,
            default => false,
        };

        if ($units === false) {
            return null;
        }

        if ($units === null) {
            return trim($value);
        }

        $measure = json_decode($value, true);
        $amount = $measure['value'] ?? null;
        $unit = $units[strtolower((string) ($measure['unit'] ?? ''))] ?? null;

        if (! is_numeric($amount) || $unit === null) {
            return null;
        }

        return rtrim(rtrim(number_format((float) $amount, 3, '.', ''), '0'), '.').' '.$unit;
    }

    private function productUrl(?string $handle): ?string
    {
        return $this->storeUrl && $handle ? rtrim($this->storeUrl, '/').'/products/'.rawurlencode($handle) : null;
    }

    private function positiveMoney(?array $money): ?Money
    {
        $money = $this->money($money);

        return $money && $money->amount > 0 ? $money : null;
    }

    private function fulfillmentStatus(string $status): FulfillmentStatus
    {
        return match (strtolower($status)) {
            'unfulfilled', 'open', 'pending_fulfillment' => FulfillmentStatus::Unfulfilled,
            'scheduled' => FulfillmentStatus::Scheduled,
            'on_hold' => FulfillmentStatus::OnHold,
            'in_progress' => FulfillmentStatus::InProgress,
            'partially_fulfilled' => FulfillmentStatus::PartiallyFulfilled,
            'fulfilled' => FulfillmentStatus::Fulfilled,
            'restocked' => FulfillmentStatus::Restocked,
            default => FulfillmentStatus::Unknown,
        };
    }

    /**
     * Map a list, dropping non-arrays and null results.
     *
     * @template T
     *
     * @param  callable(array): (T|null)  $map
     * @return list<T>
     */
    private function list(array $items, callable $map): array
    {
        return array_values(array_filter(
            array_map(fn ($item) => is_array($item) ? $map($item) : null, $items),
            fn ($mapped) => $mapped !== null,
        ));
    }
}
