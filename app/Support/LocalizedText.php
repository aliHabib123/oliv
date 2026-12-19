<?php

namespace App\Support;

use App\Services\ClientLanguages;

/**
 * Text shoppers read: the contract localized_text (contracts/sections/v1/common.schema.json), a map of
 * the client's language codes to non-empty text, e.g. {"fr": "Nouveautés", "en": "New arrivals"}. A
 * language without text is left out, never null; the client's default language is always present
 * (checked on save, see missing()).
 */
final class LocalizedText
{
    /** Keys that hold localized text in section and welcome content (contracts sections/v1, welcome/v1). */
    public const KEYS = ['title', 'subtitle', 'text', 'badge', 'cta_label', 'button_label', 'alt'];

    public const CODE_PATTERN = '/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$/';

    /**
     * The contract map for any {code: text} input: values trimmed, empty or non-string values and keys
     * that aren't language codes left out. Null when no text is left.
     *
     * @return array<string, string>|null
     */
    public static function clean(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $text = [];

        foreach ($value as $code => $string) {
            if (is_string($code) && preg_match(self::CODE_PATTERN, $code) && (is_string($string) || is_int($string)) && trim((string) $string) !== '') {
                $text[$code] = trim((string) $string);
            }
        }

        return $text === [] ? null : $text;
    }

    /**
     * Plain text (old content) as text in one language; a map is cleaned instead.
     *
     * @return array<string, string>|null
     */
    public static function from(mixed $value, string $language = 'en'): ?array
    {
        if (is_array($value)) {
            return self::clean($value);
        }

        return self::clean([$language => is_string($value) || is_int($value) ? (string) $value : null]);
    }

    /**
     * Content (a section, a welcome document, ...) with every localized text in it cleaned. A text with
     * nothing left is removed, so a required one is reported by the schema check.
     */
    public static function cleanAll(mixed $content): mixed
    {
        if (! is_array($content)) {
            return $content;
        }

        foreach ($content as $key => $value) {
            if (in_array($key, self::KEYS, true) && self::isText($value)) {
                $text = self::clean($value);

                if ($text === null) {
                    unset($content[$key]);
                } else {
                    $content[$key] = $text;
                }
            } else {
                $content[$key] = self::cleanAll($value);
            }
        }

        return $content;
    }

    /**
     * Where in the content a localized text has no text in the language, as paths ending in the
     * language code (['props', 'slides', 0, 'title', 'fr']).
     *
     * @param  list<string|int>  $path
     * @return list<list<string|int>>
     */
    public static function missing(mixed $content, string $language, array $path = []): array
    {
        if (! is_array($content)) {
            return [];
        }

        $missing = [];

        foreach ($content as $key => $value) {
            if (in_array($key, self::KEYS, true) && self::isText($value)) {
                if (! is_string($value[$language] ?? null) || trim($value[$language]) === '') {
                    $missing[] = [...$path, $key, $language];
                }
            } else {
                array_push($missing, ...self::missing($value, $language, [...$path, $key]));
            }
        }

        return $missing;
    }

    /**
     * The text to show in a language: that language, else the fallback language, else any text there is.
     */
    public static function pick(mixed $text, ?string $language = null, ?string $fallback = null): ?string
    {
        if (is_string($text)) {
            return trim($text) !== '' ? trim($text) : null;
        }

        $text = self::clean($text);

        if ($text === null) {
            return null;
        }

        foreach (array_filter([$language, $fallback]) as $code) {
            if (isset($text[$code])) {
                return $text[$code];
            }
        }

        return reset($text);
    }

    /**
     * Card 9.4: a text in an editor's state that has text in the default language, i.e. one that can be
     * translated: a {code: text} map whose keys are all languages the app supports, with $default filled.
     * Read from the shape, so it finds every text field of any editor (Home sections, welcome screens,
     * landing pages, in-app messages, push) without a list of field names.
     */
    public static function isTranslatable(mixed $value, string $default): bool
    {
        if (! self::isText($value) || $value === [] || ! is_string($value[$default] ?? null) || trim($value[$default]) === '') {
            return false;
        }

        foreach (array_keys($value) as $code) {
            if (! ClientLanguages::isSupported((string) $code)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Card 9.4: how many texts in an editor's state (at any depth) have text in $default but none in $language.
     */
    public static function untranslated(mixed $state, string $default, string $language): int
    {
        if (! is_array($state) || $language === $default) {
            return 0;
        }

        if (self::isTranslatable($state, $default)) {
            return self::isEmpty($state[$language] ?? null) ? 1 : 0;
        }

        $count = 0;

        foreach ($state as $value) {
            $count += self::untranslated($value, $default, $language);
        }

        return $count;
    }

    /**
     * Card 9.4: "Copy from <default>": every text in an editor's state that is empty in $language gets the
     * $default text. Text already written in $language is never changed. $filled counts the texts filled.
     */
    public static function fillUntranslated(mixed $state, string $default, string $language, int &$filled = 0): mixed
    {
        if (! is_array($state) || $language === $default) {
            return $state;
        }

        if (self::isTranslatable($state, $default)) {
            if (self::isEmpty($state[$language] ?? null)) {
                $state[$language] = trim($state[$default]);
                $filled++;
            }

            return $state;
        }

        foreach ($state as $key => $value) {
            if (is_array($value)) {
                $state[$key] = self::fillUntranslated($value, $default, $language, $filled);
            }
        }

        return $state;
    }

    private static function isEmpty(mixed $text): bool
    {
        return ! is_string($text) || trim($text) === '';
    }

    /**
     * A {code: text} map (possibly empty, with nulls), as opposed to a list or an image.
     */
    private static function isText(mixed $value): bool
    {
        if (! is_array($value) || array_is_list($value) && $value !== []) {
            return false;
        }

        foreach ($value as $code => $string) {
            if (! is_string($code) || ! preg_match(self::CODE_PATTERN, $code) || ($string !== null && ! is_string($string))) {
                return false;
            }
        }

        return true;
    }
}
