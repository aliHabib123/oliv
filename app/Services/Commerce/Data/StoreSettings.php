<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * Store-wide settings. `country` is the store's own country (ISO 3166-1 alpha-2).
 * Card brands and digital wallets are the store's codes in upper snake case
 * (e.g. VISA, APPLE_PAY); empty when the platform doesn't report them.
 * `languages` are the languages the catalog is offered in, default language first.
 */
final readonly class StoreSettings implements Arrayable
{
    use SerializesData;

    /**
     * @param  list<string>  $cardBrands
     * @param  list<string>  $digitalWallets
     * @param  list<StoreLanguage>  $languages
     */
    public function __construct(
        public string $currency,
        public ?string $country = null,
        public array $cardBrands = [],
        public array $digitalWallets = [],
        public array $languages = [],
    ) {}
}
