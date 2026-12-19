<?php

namespace App\Livewire\Concerns;

use App\Models\Tenant;
use App\Services\Countries\ClientCountries;
use App\Services\Countries\CountryTargeting;

/**
 * Card 9.3: the phone previews' country switch, next to the language shown. Empty (the start) shows
 * everything the editor holds; a country shows only what shoppers in that country get (CountryTargeting).
 * Offered only to a client with two or more countries.
 */
trait PreviewsCountry
{
    public string $country = '';

    public function updatedCountry(): void
    {
        $tenant = $this->previewClient();

        if ($tenant === null || ! in_array($this->country, ClientCountries::codesOf($tenant), true)) {
            $this->country = '';
        }
    }

    /**
     * @return list<array{code: string, label: string}>
     */
    protected function previewCountries(?Tenant $tenant): array
    {
        $countries = $tenant ? ClientCountries::of($tenant) : [];

        if (count($countries) < 2) {
            return [];
        }

        return array_map(fn (array $country): array => [
            'code' => $country['code'],
            'label' => ClientCountries::flag($country['code']).' '.ClientCountries::name($country, $tenant->defaultLanguage(), $tenant),
        ], $countries);
    }

    /** The preview's country when it is one the client offers, else null (every country). */
    protected function previewCountry(?Tenant $tenant): ?string
    {
        return $tenant !== null && in_array($this->country, ClientCountries::codesOf($tenant), true) ? $this->country : null;
    }

    /**
     * Items for the preview's country; all of them with no country picked. The `countries` key stays
     * (the preview never reaches the app).
     *
     * @param  list<mixed>  $items
     * @return list<mixed>
     */
    protected function forPreviewCountry(?Tenant $tenant, array $items): array
    {
        $country = $this->previewCountry($tenant);

        if ($country === null) {
            return $items;
        }

        return array_values(array_filter($items, fn ($item) => ! is_array($item) || CountryTargeting::allows($tenant, $item[CountryTargeting::KEY] ?? null, $country)));
    }

    abstract protected function previewClient(): ?Tenant;
}
