<?php

namespace App\Filament\Forms\Components;

use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Support\StoredImage;
use Closure;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * Card 9.4: pictures per language, next to a banner's or promo's picture (state `image`). For each of the
 * client's languages other than the default: "Use a different picture for Français" and, when on, an
 * upload just for that language. Without one, shoppers in that language see the default picture.
 *
 * State: `image_by_language` next to `image`, {code: contract image} (the same shape as `image`), left out
 * when there is none. Pictures in languages the client has turned off are kept. The switches are form-only
 * (`picture_for_<code>`, never saved); turning one off removes that language's picture.
 *
 * On a page with the "Editing:" switch only the language being edited shows (nothing while editing the
 * default language); on other pages every language shows.
 */
final class LanguagePictures
{
    public const STATE = StoredImage::PICTURES_BY_LANGUAGE;

    /**
     * @param  Closure(string): SectionImageUpload  $upload  the upload for one language, named with its code
     *                                                       (same ratio, folder and client as the default picture)
     * @return list<Component>
     */
    public static function make(Tenant $tenant, Closure $upload): array
    {
        $languages = array_slice(ClientLanguages::of($tenant), 1);

        if ($languages === []) {
            return [];
        }

        $known = ClientLanguages::codesOf($tenant);
        $switches = [];
        $uploads = [];

        foreach ($languages as $language) {
            $code = $language['code'];
            $switch = self::switchName($code);

            $switches[] = Toggle::make($switch)
                ->label('Use a different picture for '.$language['name'])
                ->dehydrated(false)
                ->live()
                // On from the saved picture (read raw: the upload may not have hydrated yet).
                ->afterStateHydrated(fn (Toggle $component) => $component->state(self::hasPicture(
                    data_get($component->getLivewire(), $component->getContainer()->getStatePath().'.'.self::STATE.'.'.$code),
                )))
                ->afterStateUpdated(function (mixed $state, Set $set) use ($code): void {
                    if (! $state) {
                        $set(self::STATE.'.'.$code, null);
                    }
                })
                ->extraFieldWrapperAttributes(fn (Field $component): array => LocalizedTextInput::languageWrapper($component, $code));

            $uploads[] = $upload($code)
                ->label('Picture for '.$language['name'])
                ->visible(fn (Get $get): bool => (bool) $get('../'.$switch))
                ->extraAttributes(fn (Component $component): array => LocalizedTextInput::languageWrapper($component, $code));
        }

        return [
            ...$switches,
            Group::make($uploads)
                ->statePath(self::STATE)
                ->columnSpanFull()
                ->mutateDehydratedStateUsing(fn (?array $state, Group $component): ?array => self::toContract($state, $component->getRawState(), $known)),
        ];
    }

    public static function switchName(string $code): string
    {
        return 'picture_for_'.$code;
    }

    /**
     * The pictures as saved: the uploads that hold one, plus pictures in languages the client no longer has
     * (no upload for them; kept for when the language is turned on again). Null when there are none.
     *
     * @param  array<string, mixed>|null  $state
     * @param  list<string>  $known  the client's languages
     * @return array<string, array<string, mixed>>|null
     */
    public static function toContract(?array $state, mixed $raw, array $known): ?array
    {
        $pictures = [];

        foreach ((array) $state as $code => $image) {
            if (is_string($code) && in_array($code, $known, true) && is_array($image) && is_string($image['url'] ?? null) && trim($image['url']) !== '') {
                $pictures[$code] = $image;
            }
        }

        foreach (is_array($raw) ? $raw : [] as $code => $image) {
            if (is_string($code) && ! in_array($code, $known, true) && ClientLanguages::isSupported($code) && is_array($image) && is_string($image['url'] ?? null) && trim($image['url']) !== '') {
                $pictures[$code] = ['url' => StoredImage::toPath($image['url'])] + $image;
            }
        }

        return $pictures === [] ? null : $pictures;
    }

    /** Whether an image's form or stored state holds a file. */
    public static function hasPicture(mixed $image): bool
    {
        $url = is_array($image) ? ($image['url'] ?? null) : null;

        if (is_array($url)) {
            return collect($url)->contains(fn ($file): bool => is_object($file) || (is_string($file) && trim($file) !== ''));
        }

        return is_string($url) && trim($url) !== '';
    }
}
