<?php

namespace App\Filament\Forms\Components;

use App\Models\Tenant;
use App\Services\Countries\ClientCountries;
use App\Services\Countries\CountryTargeting;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/**
 * Card 9.3: "Countries: All · Change", the countries an item is for (CountryTargeting), from the countries
 * the client offers (Store details > Countries). Change opens a checkbox per country in place, like a
 * section's schedule line (8.17); "All countries" clears the pick. None picked is all countries.
 *
 * State: `countries` (codes) in the container it is placed in. Shown only to a client offering two or
 * more countries; otherwise nothing is saved, which is all countries. A country the client stopped
 * offering is not in the list (the item keeps its other countries).
 */
final class CountryPicker
{
    public const STATE = CountryTargeting::KEY;

    /**
     * @param  Closure(Get): bool|bool  $required  at least one country must be picked (push "By country")
     */
    public static function make(?Tenant $tenant, Closure|bool $required = false): Group
    {
        $isRequired = fn (Get $get): bool => $required instanceof Closure ? (bool) $required($get) : $required;

        if ($tenant === null) {
            return Group::make([])->hidden();
        }

        return Group::make([
            Text::make(fn (Get $get, Text $component): Htmlable => self::line($tenant, $get(self::STATE), $component->getContainer()->getStatePath(), $isRequired($get))),
            CheckboxList::make(self::STATE)
                ->hiddenLabel()
                ->required($isRequired)
                ->validationMessages(['required' => 'Pick at least one country.'])
                ->options(fn (): array => self::options($tenant))
                ->in(fn (): array => array_keys(self::options($tenant)))
                ->columns(2)
                ->live()
                ->afterStateHydrated(fn (CheckboxList $component, mixed $state) => $component->state(CountryTargeting::effective($tenant, $state)))
                ->dehydrateStateUsing(fn (mixed $state): array => is_array($state) ? array_values(array_intersect(array_keys(self::options($tenant)), $state)) : [])
                ->extraAttributes(['class' => 'yc-countries-fields', 'data-yc-countries-fields' => '']),
        ])
            ->visible(fn (): bool => count(ClientCountries::of($tenant)) > 1)
            ->extraAttributes([
                'class' => 'yc-countries',
                'x-data' => '{ open: false }',
                'x-bind:class' => "{ 'yc-countries-open': open }",
            ]);
    }

    /**
     * code => "🇦🇪 United Arab Emirates", in the store's order.
     *
     * @return array<string, string>
     */
    public static function options(Tenant $tenant): array
    {
        $options = [];

        foreach (ClientCountries::of($tenant) as $country) {
            $options[$country['code']] = ClientCountries::flag($country['code']).' '.ClientCountries::name($country, $tenant->defaultLanguage(), $tenant);
        }

        return $options;
    }

    /** $all, or the picked countries with their flags. */
    public static function summary(Tenant $tenant, mixed $countries, string $all = 'All countries'): string
    {
        $picked = CountryTargeting::effective($tenant, $countries);

        if ($picked === []) {
            return $all;
        }

        $options = self::options($tenant);

        return implode(', ', array_map(fn (string $code) => $options[$code] ?? $code, $picked));
    }

    private static function line(Tenant $tenant, mixed $countries, string $containerPath, bool $required = false): Htmlable
    {
        return new HtmlString(view('filament.forms.country-picker-line', [
            'summary' => self::summary($tenant, $countries, $required ? 'none picked yet' : 'All'),
            'clearable' => ! $required && CountryTargeting::effective($tenant, $countries) !== [],
            'statePath' => ($containerPath === '' ? '' : $containerPath.'.').self::STATE,
        ])->render());
    }
}
