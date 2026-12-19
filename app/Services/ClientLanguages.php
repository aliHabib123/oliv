<?php

namespace App\Services;

use App\Models\Tenant;
use App\Services\Commerce\CachingCommerceProvider;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Data\StoreLanguage;
use App\Services\Commerce\Exceptions\CommerceException;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * A client's languages (card 3.18): the languages its content is written in, served by
 * GET /v1/catalog/languages and used as the keys of every localized_text.
 *
 * Card 9.2: the client allows them. Two lists are stored on the client:
 * - tenants.store_languages [{code, name}]: the store's published languages as last read, the store's
 *   primary one first, including the ones the app can't show yet (not in yottocode.supported_languages;
 *   a regional variant such as en-GB counts as its language).
 * - tenants.languages [{code, name}] and tenants.default_language: the ones the client allows, i.e. the
 *   ones the app offers shoppers and every editor writes text in. of() is the one read of this set for
 *   the portal and the API (editors, previews, push, in-app messages, /v1/catalog/languages).
 *
 * The client switches languages on and off on Settings > Languages (allow()); staff do the same on the
 * Client form. Turning a language off keeps its text in the content (LocalizedTextInput keeps text in
 * languages without an input), so it is back when the language is turned on again. At least one
 * language is on, and the default is always on.
 *
 * The store is read while nothing is allowed yet (on the first /v1/catalog/languages call, or when the
 * client connects or reconnects its store: SyncClientLanguages), and when the client or staff ask for
 * it (refresh()). The first read allows every supported language the store publishes, with the store's
 * primary language as default (else the first one offered). Later reads keep the client's choices: a
 * newly published language comes in off, one the store no longer publishes is turned off. Never empty:
 * with nothing allowed the client is English only.
 */
class ClientLanguages
{
    /** Languages written right to left (by base code: ar-AE counts as ar). */
    public const RIGHT_TO_LEFT = ['ar', 'he', 'fa', 'ur'];

    public function __construct(private CommerceManager $commerce) {}

    /**
     * @return array<string, string> code => the language's name in itself
     */
    public static function supported(): array
    {
        return config('yottocode.supported_languages', ['en' => 'English']);
    }

    public static function fallback(): string
    {
        return config('yottocode.default_language', 'en');
    }

    public static function isRightToLeft(string $code): bool
    {
        return in_array(strtolower(explode('-', $code)[0]), self::RIGHT_TO_LEFT, true);
    }

    /** "rtl" or "ltr", for an input's or a preview's dir attribute. */
    public static function direction(string $code): string
    {
        return self::isRightToLeft($code) ? 'rtl' : 'ltr';
    }

    /**
     * One of the app's own words (lang/{code}/storefront.php) in a language, or null when the app has
     * no translation for it. A regional variant (en-GB) uses its language's file.
     */
    public static function translation(string $key, string $code): ?string
    {
        foreach (array_unique([$code, explode('-', $code)[0]]) as $locale) {
            if (Lang::hasForLocale($key, $locale)) {
                return (string) Lang::get($key, [], $locale, false);
            }
        }

        return null;
    }

    /**
     * Built-in starting text (e.g. the welcome button) as localized text in the client's languages:
     * each language the app has a translation for, and the default language always, with the English
     * text when the app has none in it. So a client can save it without retyping it.
     *
     * @return array<string, string> default language first
     */
    public static function builtInText(string $key, Tenant $tenant): array
    {
        $default = self::defaultOf($tenant);
        $text = [$default => self::translation($key, $default) ?? (string) Lang::get($key, [], 'en', false)];

        foreach (self::codesOf($tenant) as $code) {
            if (! isset($text[$code]) && ($line = self::translation($key, $code)) !== null) {
                $text[$code] = $line;
            }
        }

        return $text;
    }

    /**
     * A line for the editors about writing text in the client's languages, or null for a client with
     * one language. E.g. "Every text needs English; العربية is optional. Shoppers see the English text
     * where there is none in their language."
     */
    public static function editorNote(Tenant $tenant): ?string
    {
        $languages = self::of($tenant);

        if (count($languages) < 2) {
            return null;
        }

        $default = $languages[0]['name'];
        $others = array_column(array_slice($languages, 1), 'name');
        $list = count($others) === 1 ? $others[0] : implode(', ', array_slice($others, 0, -1)).' and '.end($others);
        $verb = count($others) === 1 ? 'is' : 'are';

        return "Every text needs {$default}; {$list} {$verb} optional. Shoppers see the {$default} text where there is none in their language.";
    }

    public static function isSupported(string $code): bool
    {
        return preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$/', $code) === 1
            && array_key_exists(explode('-', $code)[0], self::supported());
    }

    /**
     * The languages the client allows, default first: the one read of them for editors, previews and
     * the API. English only when none are stored.
     *
     * @return list<array{code: string, name: string}>
     */
    public static function of(Tenant $tenant): array
    {
        $languages = self::stored($tenant);

        if ($languages === []) {
            $code = self::fallback();

            return [['code' => $code, 'name' => self::supported()[$code] ?? $code]];
        }

        $default = self::defaultOf($tenant);

        usort($languages, fn (array $a, array $b): int => ($b['code'] === $default) <=> ($a['code'] === $default));

        return $languages;
    }

    public static function defaultOf(Tenant $tenant): string
    {
        $codes = array_column(self::stored($tenant), 'code');

        if ($codes === []) {
            return self::fallback();
        }

        return in_array($tenant->default_language, $codes, true) ? $tenant->default_language : $codes[0];
    }

    /**
     * @return list<string>
     */
    public static function codesOf(Tenant $tenant): array
    {
        return array_column(self::of($tenant), 'code');
    }

    public static function nameOf(Tenant $tenant, string $code): string
    {
        return collect(self::of($tenant))->firstWhere('code', $code)['name'] ?? self::name($code);
    }

    /** A language's own name from the config, for codes the store didn't name. */
    public static function name(string $code): string
    {
        $supported = self::supported();

        return $supported[$code] ?? $supported[explode('-', $code)[0]] ?? $code;
    }

    /**
     * What staff can pick on the Client form: the supported languages and the client's own.
     *
     * @return array<string, string> code => name
     */
    public static function options(?Tenant $tenant): array
    {
        $options = $tenant ? array_column(self::stored($tenant), 'name', 'code') : [];
        $store = $tenant ? array_column(array_filter(self::storeLanguages($tenant), fn (array $language): bool => self::isSupported($language['code'])), 'name', 'code') : [];

        return $options + $store + self::supported();
    }

    /**
     * Picked codes as stored languages, keeping the names the client has (the store's).
     *
     * @param  list<string>  $codes
     * @return list<array{code: string, name: string}>
     */
    public static function named(array $codes, ?Tenant $tenant): array
    {
        $names = self::options($tenant);

        return array_values(array_map(
            fn (string $code) => ['code' => $code, 'name' => $names[$code] ?? self::name($code)],
            array_unique(array_filter($codes, fn ($code) => is_string($code) && self::isSupported($code))),
        ));
    }

    public static function hasStored(Tenant $tenant): bool
    {
        return self::stored($tenant) !== [];
    }

    /**
     * The store's languages that the app supports, store order, and the default among them.
     *
     * @param  list<StoreLanguage>  $storeLanguages  the store's primary language first
     * @return array{languages: list<array{code: string, name: string}>, default_language: string}|null null when none is supported
     */
    public static function offered(array $storeLanguages): ?array
    {
        $languages = collect($storeLanguages)
            ->filter(fn ($language) => $language instanceof StoreLanguage && self::isSupported($language->code))
            ->unique(fn (StoreLanguage $language) => $language->code)
            ->map(fn (StoreLanguage $language) => ['code' => $language->code, 'name' => trim($language->name) !== '' ? trim($language->name) : self::name($language->code)])
            ->values()
            ->all();

        return $languages === [] ? null : ['languages' => $languages, 'default_language' => $languages[0]['code']];
    }

    /**
     * Reads the store's languages: keeps the store's whole list (store_languages) and updates the
     * allowed ones. While none are allowed, or with $allowAll (staff's "Use the store's languages"),
     * every supported one is allowed with the store's default. Otherwise the client's choices are kept:
     * new languages come in off, languages the store no longer publishes are turned off (all of them
     * gone: the store's set), and the default stays unless it was turned off. Without a store given, the
     * store is read past the catalog cache (a connect or a refresh wants today's list).
     *
     * Returns false (and leaves the allowed languages as they are) when the store offers none of the
     * supported languages.
     *
     * @throws CommerceException when the store can't be read
     */
    public function refresh(Tenant $tenant, ?CommerceProvider $store = null, bool $allowAll = false): bool
    {
        if ($store === null) {
            $store = $this->commerce->forTenant($tenant);
            $store = $store instanceof CachingCommerceProvider ? $store->inner() : $store;
        }

        $store = $store->withContext(new CommerceContext);
        $published = $store->storeSettings()->languages;
        $offered = self::offered($published);

        $tenant->forceFill(['store_languages' => self::published($published)]);

        if ($offered === null) {
            Log::info('Store offers none of the supported languages; client languages unchanged', ['tenant_id' => $tenant->id]);
            $tenant->save();

            return false;
        }

        if (! $allowAll && self::hasStored($tenant)) {
            $offered = self::keepChoices($tenant, $offered);
        }

        $tenant->forceFill($offered)->save();

        return true;
    }

    /**
     * Sets the languages the app offers and the default (the Languages page and the Client form), in
     * the order given; names are the store's where it has them.
     *
     * @param  list<string>  $codes
     *
     * @throws InvalidArgumentException with a message for the client when nothing is on or the default is off
     */
    public static function allow(Tenant $tenant, array $codes, string $default): void
    {
        $languages = self::named($codes, $tenant);

        if ($languages === []) {
            throw new InvalidArgumentException('Keep at least one language on.');
        }

        if (! in_array($default, array_column($languages, 'code'), true)) {
            throw new InvalidArgumentException('Your default language must be on.');
        }

        $tenant->forceFill(['languages' => $languages, 'default_language' => $default])->save();
    }

    /**
     * The store's published languages as last read, the store's primary one first. Before the store
     * has been read: the allowed ones.
     *
     * @return list<array{code: string, name: string}>
     */
    public static function storeLanguages(Tenant $tenant): array
    {
        $read = is_array($tenant->store_languages) ? self::published(array_map(
            fn ($language) => is_array($language) && is_string($language['code'] ?? null) ? new StoreLanguage($language['code'], is_string($language['name'] ?? null) ? $language['name'] : '') : null,
            $tenant->store_languages,
        )) : [];

        return $read !== [] ? $read : self::stored($tenant);
    }

    /**
     * What the Languages page lists: the store's languages in its order, then allowed languages the
     * store doesn't publish (staff may have picked one), each with whether the app can show it and
     * whether it is on.
     *
     * @return list<array{code: string, name: string, supported: bool, on: bool, published: bool}>
     */
    public static function choices(Tenant $tenant): array
    {
        $store = self::storeLanguages($tenant);
        $allowed = self::of($tenant);
        $storeCodes = array_column($store, 'code');
        $allowedCodes = array_column($allowed, 'code');

        $choices = array_map(fn (array $language): array => [
            ...$language,
            'supported' => self::isSupported($language['code']),
            'on' => in_array($language['code'], $allowedCodes, true),
            'published' => true,
        ], $store);

        foreach ($allowed as $language) {
            if (! in_array($language['code'], $storeCodes, true)) {
                $choices[] = [...$language, 'supported' => true, 'on' => true, 'published' => false];
            }
        }

        return $choices;
    }

    /**
     * The allowed languages that the store still publishes (with the store's names), else the store's set;
     * the stored default when it is among them.
     *
     * @param  array{languages: list<array{code: string, name: string}>, default_language: string}  $offered
     * @return array{languages: list<array{code: string, name: string}>, default_language: string}
     */
    private static function keepChoices(Tenant $tenant, array $offered): array
    {
        $names = array_column($offered['languages'], 'name', 'code');
        $kept = array_values(array_filter(
            array_map(fn (array $language): ?array => isset($names[$language['code']]) ? ['code' => $language['code'], 'name' => $names[$language['code']]] : null, self::stored($tenant)),
        ));

        if ($kept === []) {
            return $offered;
        }

        $codes = array_column($kept, 'code');
        $default = self::defaultOf($tenant);

        return [
            'languages' => $kept,
            'default_language' => in_array($default, $codes, true) ? $default : (in_array($offered['default_language'], $codes, true) ? $offered['default_language'] : $codes[0]),
        ];
    }

    /**
     * Store languages as stored: valid codes, once each, named (the config's name when the store gave none).
     *
     * @param  list<StoreLanguage|null>  $storeLanguages
     * @return list<array{code: string, name: string}>
     */
    private static function published(array $storeLanguages): array
    {
        return collect($storeLanguages)
            ->filter(fn ($language) => $language instanceof StoreLanguage && preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$/', $language->code) === 1)
            ->unique(fn (StoreLanguage $language) => $language->code)
            ->map(fn (StoreLanguage $language) => ['code' => $language->code, 'name' => trim($language->name) !== '' ? trim($language->name) : self::name($language->code)])
            ->values()
            ->all();
    }

    /**
     * @return list<array{code: string, name: string}>
     */
    private static function stored(Tenant $tenant): array
    {
        $stored = is_array($tenant->languages) ? $tenant->languages : [];

        return array_values(array_filter(array_map(
            fn ($language) => is_array($language) && is_string($language['code'] ?? null) && self::isSupported($language['code'])
                ? ['code' => $language['code'], 'name' => is_string($language['name'] ?? null) && $language['name'] !== '' ? $language['name'] : self::name($language['code'])]
                : null,
            $stored,
        )));
    }
}
