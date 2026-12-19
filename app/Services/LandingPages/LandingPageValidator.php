<?php

namespace App\Services\LandingPages;

use App\Models\LandingPage;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\ClientLanguages;
use App\Services\Countries\CountryTargeting;
use App\Services\Home\SectionValidator;
use App\Support\ClientTime;
use App\Support\JsonSchema\JsonSchemaValidator;
use App\Support\LocalizedText;
use App\Support\StoredImage;

/**
 * Checks a landing page before it is saved (LandingPagePublisher): the handle, the page against
 * contracts/landing-pages/v1/landing_page.schema.json, the widgets with SectionValidator (the
 * client's theme rules) plus the landing page rules (no hero or announcement bar, at most
 * MAX_WIDGETS), every text in the client's default language, the product scope, the dates and the
 * countries (card 9.3: ones the client offers).
 *
 * Errors are a path into the content document (['banner', 'cta', 'link', 'value'],
 * ['sections', 2, 'props', 'title', 'en'], ['handle']) and a message written for the client.
 */
class LandingPageValidator
{
    public const MAX_WIDGETS = 6;

    /** Home section types a landing page can't use: its banner takes the hero's place. */
    public const EXCLUDED_TYPES = ['announcement_bar', 'hero'];

    public const MAX_SCOPE_ITEMS = 20;

    private const PAGE_SCHEMA = SectionValidator::BASE_URI.'landing-pages/v1/landing_page.schema.json';

    private JsonSchemaValidator $schemas;

    public function __construct(
        private SectionValidator $sections,
    ) {
        $this->schemas = new JsonSchemaValidator(SectionValidator::BASE_URI, base_path('contracts'));
    }

    /**
     * @param  array<string, mixed>  $content  LandingPage::CONTENT_KEYS, as LandingPagePublisher::normalize() returns it
     * @return list<array{path: list<string|int>, message: string}>
     */
    public function validate(array $content, Tenant $tenant, ?string $handle = null, ?LandingPage $page = null): array
    {
        $default = $tenant->defaultLanguage();
        $errors = $handle === null ? [] : $this->handleErrors($handle, $tenant, $page);

        $title = is_array($content['title'] ?? null) ? $content['title'] : [];

        if (! is_string($title[$default] ?? null) || trim($title[$default]) === '') {
            $errors[] = $this->error(['title', $default], 'Add the page title in '.ClientLanguages::nameOf($tenant, $default).'.');
            $title = [$default => 'title'] + $title;
        }

        // The page itself against the contract (widgets and chips are checked on their own below).
        $served = [
            'ok' => true,
            'version' => 1,
            'handle' => 'page',
            'title' => $title,
            'banner' => is_array($content['banner'] ?? null) ? StoredImage::toUrls($content['banner']) : null,
            'sections' => [],
            'products' => ['filters' => ['categories' => [], 'brands' => []]],
            'starts_at' => $content['starts_at'] ?? null,
            'ends_at' => $content['ends_at'] ?? null,
        ];

        foreach ($this->schemas->validate(json_decode(json_encode($served)), self::PAGE_SCHEMA) as $message) {
            $error = SectionValidator::describeSchemaError($message);

            // anyOf/oneOf wording on a date is "isn't valid"; say what is expected.
            if (in_array($error['path'][0] ?? null, ['starts_at', 'ends_at'], true)) {
                $error['message'] = 'Enter a date and time.';
            }

            $errors[] = $error;
        }

        if (is_array($content['banner'] ?? null)) {
            foreach (LocalizedText::missing($content['banner'], $default) as $path) {
                $errors[] = $this->error(['banner', ...$path], 'Add this text in '.ClientLanguages::nameOf($tenant, $default).'.');
            }

            $label = $content['banner']['cta']['label'] ?? null;

            if (is_array($label) && (! is_string($label[$default] ?? null) || trim($label[$default]) === '')) {
                $errors[] = $this->error(['banner', 'cta', 'label', $default], 'Add this text in '.ClientLanguages::nameOf($tenant, $default).'.');
            }
        }

        $startsAt = ClientTime::parse($content['starts_at'] ?? null);
        $endsAt = ClientTime::parse($content['ends_at'] ?? null);

        if ($startsAt !== null && $endsAt !== null && $endsAt->lte($startsAt)) {
            $errors[] = $this->error(['ends_at'], 'The end must be after the start.');
        }

        if (($countryError = CountryTargeting::error($tenant, $content['countries'] ?? null)) !== null) {
            $errors[] = $this->error(['countries'], $countryError);
        }

        array_push($errors, ...$this->scopeErrors($content['product_scope'] ?? null));
        array_push($errors, ...$this->widgetErrors(is_array($content['sections'] ?? null) ? array_values($content['sections']) : [], $tenant));

        return $errors;
    }

    /**
     * @return list<array{path: list<string|int>, message: string}>
     */
    public function handleErrors(string $handle, Tenant $tenant, ?LandingPage $page = null): array
    {
        if ($handle === '') {
            return [$this->error(['handle'], 'This is required.')];
        }

        if (strlen($handle) > LandingPage::HANDLE_MAX || ! preg_match(LandingPage::HANDLE_PATTERN, $handle)) {
            return [$this->error(['handle'], 'Use lowercase letters, numbers and single dashes, up to '.LandingPage::HANDLE_MAX.' characters (e.g. back-to-school).')];
        }

        $taken = LandingPage::forTenant($tenant)
            ->where('handle', $handle)
            ->when($page?->exists, fn ($query) => $query->whereKeyNot($page->getKey()))
            ->exists();

        return $taken ? [$this->error(['handle'], 'Another landing page already uses this link. Pick another one.')] : [];
    }

    /**
     * @return list<array{path: list<string|int>, message: string}>
     */
    private function scopeErrors(mixed $scope): array
    {
        $scope = LandingPage::productScope($scope);

        if ($scope['categories'] === [] && $scope['brands'] === []) {
            return [$this->error(['product_scope'], 'Pick at least one category or brand for the products.')];
        }

        $errors = [];

        foreach (['categories', 'brands'] as $key) {
            if (count($scope[$key]) > self::MAX_SCOPE_ITEMS) {
                $errors[] = $this->error(['product_scope', $key], 'You can pick up to '.self::MAX_SCOPE_ITEMS.'.');
            }
        }

        return $errors;
    }

    /**
     * @param  list<mixed>  $sections
     * @return list<array{path: list<string|int>, message: string}>
     */
    private function widgetErrors(array $sections, Tenant $tenant): array
    {
        $errors = [];

        if (count($sections) > self::MAX_WIDGETS) {
            $errors[] = $this->error(['sections'], 'A landing page can have up to '.self::MAX_WIDGETS.' sections. Remove one to save.');
        }

        foreach ($sections as $index => $section) {
            if (is_array($section) && in_array($section['type'] ?? null, self::EXCLUDED_TYPES, true)) {
                $errors[] = $this->error(['sections', $index, 'type'], 'Landing pages can’t use a '.SectionValidator::typeLabel($section['type']).'. Remove it to save.');
            }
        }

        $theme = $tenant->theme ?? Theme::default();

        if (! $theme) {
            return $sections === [] ? $errors : [...$errors, $this->error(['sections'], 'Your app has no theme yet, so sections can’t be saved.')];
        }

        foreach ($this->sections->validate($sections, $theme, $tenant) as $error) {
            $errors[] = $this->error($error['section'] < 0 ? ['sections'] : ['sections', $error['section'], ...$error['path']], $error['message']);
        }

        return $errors;
    }

    /**
     * @param  list<string|int>  $path
     * @return array{path: list<string|int>, message: string}
     */
    private function error(array $path, string $message): array
    {
        return ['path' => $path, 'message' => $message];
    }
}
