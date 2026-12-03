<?php

namespace App\Services\Home;

use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\Brand;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\CommerceContext;

/**
 * The client's store in each of the client's languages (same country), opened once per resolve()
 * call. The default language is the main read; the others only translate titles.
 *
 * Reads run with the short home timeout. A main read that hits an availability error flags the
 * store as down for every caller (HomeStoreHealth) and is not tried again in this request; while
 * the flag is up nothing is read. Other errors (not found, GraphQL errors) give an empty result
 * for that read only. A translation failure (e.g. no Arabic menu) only skips that language here.
 *
 * Used by GridSourceResolver and LandingPageService (filter chip titles).
 */
final class ResolverStores
{
    /** @var array<string, CommerceProvider> */
    private array $stores = [];

    private bool $failed = false;

    /** @var array<string, true> */
    private array $translationFailed = [];

    public readonly string $defaultLanguage;

    /** @var list<string> the client's other languages */
    public readonly array $otherLanguages;

    public function __construct(
        private CommerceManager $commerce,
        private Tenant $tenant,
        private ?CommerceContext $context,
    ) {
        $this->defaultLanguage = $tenant->defaultLanguage();
        $this->otherLanguages = array_values(array_diff(ClientLanguages::codesOf($tenant), [$this->defaultLanguage]));
    }

    /**
     * @return list<Category>
     *
     * @throws StoreUnavailableException|\Throwable
     */
    public function categories(): array
    {
        return $this->read(fn () => $this->store($this->defaultLanguage)->categories());
    }

    /**
     * @return list<Category>|null null when the menu can't be read in that language
     */
    public function translatedCategories(string $language): ?array
    {
        if (isset($this->translationFailed[$language]) || $this->failed || HomeStoreHealth::isDown($this->tenant->id)) {
            return null;
        }

        try {
            return HomeStoreHealth::read(fn () => $this->store($language)->categories());
        } catch (\Throwable) {
            $this->translationFailed[$language] = true;

            return null;
        }
    }

    /**
     * @return list<Brand>
     *
     * @throws StoreUnavailableException|\Throwable
     */
    public function brands(int $limit): array
    {
        return $this->read(fn () => $this->store($this->defaultLanguage)->brands(null, $limit));
    }

    /**
     * A collection's title in one of the client's languages (default: the client's default
     * language), or null when it can't be read. A failed read in the default language counts like
     * any main read (it may flag the store down); a translation failure only skips that language.
     */
    public function collectionTitle(string $collectionId, ?string $language = null): ?string
    {
        $language ??= $this->defaultLanguage;
        $translation = $language !== $this->defaultLanguage;

        if (($translation && isset($this->translationFailed[$language])) || $this->failed || HomeStoreHealth::isDown($this->tenant->id)) {
            return null;
        }

        try {
            $title = HomeStoreHealth::read(fn () => $this->store($language)->collection($collectionId))?->title;
        } catch (\Throwable $exception) {
            if ($translation) {
                $this->translationFailed[$language] = true;
            } elseif (HomeStoreHealth::failed($this->tenant->id, $exception, ['while' => 'reading a collection title'])) {
                $this->failed = true;
            }

            return null;
        }

        return is_string($title) && trim($title) !== '' ? trim($title) : null;
    }

    /**
     * @param  callable(): array  $read
     */
    private function read(callable $read): array
    {
        if ($this->failed || HomeStoreHealth::isDown($this->tenant->id)) {
            throw new StoreUnavailableException('Store flagged as unavailable.');
        }

        try {
            return HomeStoreHealth::read($read);
        } catch (\Throwable $exception) {
            if (! HomeStoreHealth::failed($this->tenant->id, $exception, ['while' => 'resolving home grids'])) {
                return [];
            }

            $this->failed = true;

            throw $exception;
        }
    }

    /** A client language as the store reads it: its base language (en-GB reads as en). */
    private function store(string $language): CommerceProvider
    {
        $base = explode('-', $language)[0];

        return $this->stores[$base] ??= $this->commerce->forTenant($this->tenant, new CommerceContext($base, $this->context?->country));
    }
}
