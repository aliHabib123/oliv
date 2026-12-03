<?php

namespace Tests\Support\Commerce;

use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\Collection;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Product;
use App\Services\Commerce\Data\ProductPage;
use App\Services\Commerce\Data\ProductQuery;
use App\Services\Commerce\Data\Variant;

/**
 * The store behind contracts/fixtures/landing-pages-v1: backpacks and school shoes are in the
 * menu, uniforms are only a collection; titles in English and Arabic (by context language).
 * Each withContext() gives its own copy (the base fake changes itself); every products() query
 * of every copy is kept in $queries.
 */
class LandingPageStore extends FakeCommerceProvider
{
    public const BACKPACKS = 'gid://shopify/Collection/411000000001';

    public const SHOES = 'gid://shopify/Collection/411000000002';

    public const UNIFORMS = 'gid://shopify/Collection/411000000003';

    public const TITLES = [
        self::BACKPACKS => ['en' => 'Backpacks', 'ar' => 'حقائب الظهر'],
        self::SHOES => ['en' => 'School shoes', 'ar' => 'أحذية مدرسية'],
        self::UNIFORMS => ['en' => 'Uniforms', 'ar' => 'الزي المدرسي'],
    ];

    /** @var list<ProductQuery> */
    public static array $queries = [];

    public static function make(): self
    {
        self::$queries = [];

        $product = fn (string $id, string $title, string $brand, int $price, array $collections) => new Product(
            id: $id,
            title: $title,
            slug: str($title)->slug()->toString(),
            brand: $brand,
            minPrice: new Money($price, 'AED'),
            maxPrice: new Money($price, 'AED'),
            variants: [new Variant("{$id}-v1", 'S', new Money($price, 'AED'), true, options: ['Size' => 'S'], quantityAvailable: 5)],
            collectionIds: $collections,
            brandId: $brand,
        );

        $products = [
            'p-canvas' => $product('p-canvas', 'Canvas backpack', 'Atelier Noor', 18900, [self::BACKPACKS]),
            'p-leather' => $product('p-leather', 'Leather backpack', 'Sahara Studio', 25900, [self::BACKPACKS]),
            'p-mini' => $product('p-mini', 'Mini backpack', 'Atelier Noor', 12900, [self::BACKPACKS]),
            'p-shoes' => $product('p-shoes', 'School shoes', 'Atelier Noor', 14900, [self::SHOES]),
            'p-sneakers' => $product('p-sneakers', 'Sneakers', 'Sahara Studio', 21900, [self::SHOES]),
            'p-shirt' => $product('p-shirt', 'Uniform shirt', 'Maison Lina', 5900, [self::UNIFORMS]),
            'p-scarf' => $product('p-scarf', 'Scarf', 'Atelier Noor', 9900, []),
        ];

        $collections = [];
        $members = [];

        foreach (self::TITLES as $id => $title) {
            $collections[$id] = new Collection($id, $title['en'], str($title['en'])->slug()->toString());
            $members[$id] = array_keys(array_filter($products, fn (Product $p) => in_array($id, $p->collectionIds, true)));
        }

        return new self($products, $collections, $members);
    }

    public function withContext(CommerceContext $context): static
    {
        $copy = clone $this;
        $copy->context = $context;

        return $copy;
    }

    public function products(ProductQuery $query = new ProductQuery): ProductPage
    {
        self::$queries[] = $query;

        return parent::products($query);
    }

    public function categories(): array
    {
        $this->calls[] = 'categories';
        $language = $this->context?->language === 'ar' ? 'ar' : 'en';

        return [
            new Category('menu-school', $language === 'ar' ? 'المدرسة' : 'School', null, 'school', children: [
                new Category('menu-backpacks', self::TITLES[self::BACKPACKS][$language], self::BACKPACKS, 'backpacks'),
                new Category('menu-shoes', self::TITLES[self::SHOES][$language], self::SHOES, 'school-shoes'),
            ]),
        ];
    }

    public function collection(string $id): ?Collection
    {
        $collection = $this->collections[$id] ?? null;
        $language = $this->context?->language === 'ar' ? 'ar' : 'en';

        return $collection ? new Collection($id, self::TITLES[$id][$language], $collection->slug) : null;
    }
}
