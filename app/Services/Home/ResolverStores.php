<?php

namespace App\Services\Home;

use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\Brand;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\CommerceContext;

/**
 * The client's store in English and Arabic (same country), opened once per resolve() call.
 *
 * Reads run with the short home timeout. An English read that hits an availability error
 * flags the store as down for every caller (HomeStoreHealth) and is not tried again in this
 * request; while the flag is up nothing is read. Other errors (not found, GraphQL errors)
 * give an empty result for that read only. An Arabic failure (e.g. no Arabic menu) only
 * skips Arabic here.
 *
 * Used by GridSourceResolver.
 */
final class ResolverStores
{
    private ?CommerceProvider $english = null;

    private ?CommerceProvider $arabic = null;

    private bool $failed = false;

    private bool $arabicFailed = false;

    public function __construct(
        private CommerceManager $commerce,
        private Tenant $tenant,
        private ?CommerceContext $context,
    ) {}

    /**
     * @return list<Category>
     *
     * @throws StoreUnavailableException|\Throwable
     */
    public function categories(): array
    {
        return $this->read(fn () => $this->english()->categories());
    }

    /**
     * @return list<Category>|null null when the Arabic menu can't be read
     */
    public function arabicCategories(): ?array
    {
        if ($this->arabicFailed || $this->failed || HomeStoreHealth::isDown($this->tenant->id)) {
            return null;
        }

        try {
            return HomeStoreHealth::read(fn () => $this->arabic()->categories());
        } catch (\Throwable) {
            $this->arabicFailed = true;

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
        return $this->read(fn () => $this->english()->brands(null, $limit));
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

    private function english(): CommerceProvider
    {
        return $this->english ??= $this->commerce->forTenant($this->tenant, new CommerceContext('en', $this->context?->country));
    }

    private function arabic(): CommerceProvider
    {
        return $this->arabic ??= $this->commerce->forTenant($this->tenant, new CommerceContext('ar', $this->context?->country));
    }
}
