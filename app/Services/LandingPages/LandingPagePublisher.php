<?php

namespace App\Services\LandingPages;

use App\Models\LandingPage;
use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Services\Countries\CountryTargeting;
use App\Support\ClientTime;
use App\Support\LocalizedText;
use App\Support\StoredImage;
use Illuminate\Support\Facades\DB;

/**
 * Create → draft → publish for landing pages, like HomeTabPublisher for home tabs.
 *
 * The editor saves to `draft`; shoppers keep the published columns until publish() copies the
 * draft over. Only changes to the published columns, status or handle drop the page cache (the
 * model's updated hook ignores draft-only saves). Every save is checked by LandingPageValidator.
 */
class LandingPagePublisher
{
    public function __construct(
        private LandingPageValidator $validator,
    ) {}

    /**
     * A new, unpublished page holding $content as its draft.
     *
     * @param  array<string, mixed>  $content
     *
     * @throws InvalidLandingPageException
     */
    public function create(Tenant $tenant, string $handle, array $content): LandingPage
    {
        $handle = trim($handle);
        $content = $this->normalize($content, $tenant);

        $this->check($content, $tenant, $handle);

        return LandingPage::create([
            'tenant_id' => $tenant->id,
            'handle' => $handle,
            'status' => LandingPage::STATUS_DRAFT,
            'draft' => $content,
            'draft_updated_at' => now(),
        ]);
    }

    /**
     * A new, empty page from the portal's "New landing page" form: only its link and title are
     * checked; the rest (products, banner, sections) is filled in the editor before publishing.
     *
     * @param  array<string, mixed>|null  $title  language map
     *
     * @throws InvalidLandingPageException
     */
    public function start(Tenant $tenant, string $handle, ?array $title): LandingPage
    {
        $handle = trim($handle);
        $content = $this->normalize(['title' => $title], $tenant);
        $default = $tenant->defaultLanguage();

        $errors = $this->validator->handleErrors($handle, $tenant);

        if (! is_string($content['title'][$default] ?? null) || trim($content['title'][$default]) === '') {
            $errors[] = ['path' => ['title', $default], 'message' => 'Add the page title in '.ClientLanguages::nameOf($tenant, $default).'.'];
        }

        if ($errors !== []) {
            throw new InvalidLandingPageException($errors);
        }

        return LandingPage::create([
            'tenant_id' => $tenant->id,
            'handle' => $handle,
            'status' => LandingPage::STATUS_DRAFT,
            'draft' => $content,
            'draft_updated_at' => now(),
        ]);
    }

    /**
     * Stores $content as the page's draft. A draft identical to what is published is dropped,
     * so the page shows no unpublished changes.
     *
     * @param  array<string, mixed>  $content
     *
     * @throws InvalidLandingPageException
     */
    public function saveDraft(LandingPage $page, array $content): void
    {
        $content = $this->normalize($content, $page->tenant);

        $this->check($content, $page->tenant);

        $unchanged = $page->wasEverPublished() && $content === $page->publishedContent();

        $page->forceFill([
            'draft' => $unchanged ? null : $content,
            'draft_updated_at' => $unchanged ? null : now(),
        ])->save();
    }

    /**
     * Changes the page's link. Links already pointing at the old handle stop working.
     *
     * @throws InvalidLandingPageException
     */
    public function rename(LandingPage $page, string $handle): void
    {
        $handle = trim($handle);

        if (($errors = $this->validator->handleErrors($handle, $page->tenant, $page)) !== []) {
            throw new InvalidLandingPageException($errors);
        }

        $page->forceFill(['handle' => $handle])->save();
    }

    /**
     * Copies the draft (if any) to what shoppers see and shows the page, after checking it again
     * against the client's current theme and languages. Returns false when there is nothing to
     * publish (no draft and already published).
     *
     * @throws InvalidLandingPageException
     */
    public function publish(LandingPage $page): bool
    {
        if (! $page->hasDraft() && ($page->isPublished() || ! $page->wasEverPublished())) {
            return false;
        }

        $content = $page->editorContent();
        // Card 9.3: countries the client stopped offering since the draft was saved are dropped.
        $content['countries'] = CountryTargeting::prune($page->tenant, $content['countries']);
        $content['sections'] = CountryTargeting::pruneAll($page->tenant, $content['sections']);

        $this->check($content, $page->tenant);

        $attributes = [
            'title' => $content['title'],
            'banner' => $content['banner'],
            'sections' => $content['sections'],
            'product_scope' => $content['product_scope'],
            'starts_at' => ClientTime::parse($content['starts_at']),
            'ends_at' => ClientTime::parse($content['ends_at']),
            'countries' => $content['countries'] === [] ? null : $content['countries'],
            'status' => LandingPage::STATUS_PUBLISHED,
            'published_at' => now(),
            'draft' => null,
            'draft_updated_at' => null,
        ];

        DB::transaction(fn () => $page->forceFill($attributes)->save());

        return true;
    }

    /**
     * Takes the page down (its links answer "no longer available"), keeping its content.
     */
    public function unpublish(LandingPage $page): void
    {
        if ($page->isPublished()) {
            $page->forceFill(['status' => LandingPage::STATUS_UNPUBLISHED])->save();
        }
    }

    /**
     * Drops the draft so the editor shows the published content again. Returns false when there
     * was none or the page was never published (nothing to go back to).
     */
    public function discard(LandingPage $page): bool
    {
        if (! $page->hasDraft() || ! $page->wasEverPublished()) {
            return false;
        }

        $page->forceFill(['draft' => null, 'draft_updated_at' => null])->save();

        return true;
    }

    /**
     * The content document as stored: texts cleaned, images as disk paths, the banner image at the
     * theme's banner ratio, the scope as id lists, dates as UTC strings and the countries as upper-case
     * codes (card 9.3; empty is all countries). Dates without a zone
     * ("2026-08-01 00:00", as the editor holds them) are read in the client's time zone.
     *
     * @param  array<string, mixed>  $content
     * @return array{title: ?array, banner: ?array, sections: list<mixed>, product_scope: array{categories: list<string>, brands: list<string>}, starts_at: ?string, ends_at: ?string, countries: mixed}
     */
    public function normalize(array $content, Tenant $tenant): array
    {
        $timezone = $tenant->timezoneName();

        return [
            'title' => LocalizedText::clean($content['title'] ?? null),
            'banner' => $this->banner($content['banner'] ?? null),
            'sections' => CountryTargeting::normalizeAll(array_map(
                fn ($section) => is_array($section) ? StoredImage::toPaths(LocalizedText::cleanAll($section)) : $section,
                array_values(is_array($content['sections'] ?? null) ? $content['sections'] : []),
            )),
            'product_scope' => LandingPage::productScope($content['product_scope'] ?? null),
            'starts_at' => ClientTime::toUtc($content['starts_at'] ?? null, $timezone),
            'ends_at' => ClientTime::toUtc($content['ends_at'] ?? null, $timezone),
            'countries' => CountryTargeting::normalize($content['countries'] ?? null),
        ];
    }

    private function banner(mixed $banner): ?array
    {
        if (! is_array($banner)) {
            return null;
        }

        $banner = LocalizedText::cleanAll($banner);

        if (is_array($banner['image'] ?? null) && is_string($banner['image']['url'] ?? null) && trim($banner['image']['url']) !== '') {
            $banner['image'] = StoredImage::toPaths(['image' => ['url' => trim($banner['image']['url']), 'ratio' => 'banner'] + $banner['image']])['image'];
        } else {
            unset($banner['image']);
        }

        // Card 9.4: the banner's pictures per language, at the banner ratio, only next to its picture.
        $pictures = [];

        foreach (isset($banner['image']) && is_array($banner[StoredImage::PICTURES_BY_LANGUAGE] ?? null) ? $banner[StoredImage::PICTURES_BY_LANGUAGE] : [] as $code => $picture) {
            if (is_string($code) && is_array($picture) && is_string($picture['url'] ?? null) && trim($picture['url']) !== '') {
                $pictures[$code] = ['url' => StoredImage::toPath(trim($picture['url'])), 'ratio' => 'banner'];
            }
        }

        unset($banner[StoredImage::PICTURES_BY_LANGUAGE]);

        if ($pictures !== []) {
            $banner = ['image' => $banner['image'], StoredImage::PICTURES_BY_LANGUAGE => $pictures] + $banner;
        }

        if (is_array($banner['cta'] ?? null)) {
            $label = LocalizedText::clean($banner['cta']['label'] ?? null);
            $link = is_array($banner['cta']['link'] ?? null) ? $banner['cta']['link'] : null;
            $banner['cta'] = array_filter(['label' => $label, 'link' => $link], fn ($value) => $value !== null);
        }

        if (($banner['cta'] ?? null) === []) {
            unset($banner['cta']);
        }

        $banner = array_filter($banner, fn ($value) => $value !== null);

        return $banner === [] ? null : $banner;
    }

    /**
     * @param  array<string, mixed>  $content
     *
     * @throws InvalidLandingPageException
     */
    private function check(array $content, Tenant $tenant, ?string $handle = null): void
    {
        $errors = $this->validator->validate($content, $tenant, $handle);

        if ($errors !== []) {
            throw new InvalidLandingPageException($errors);
        }
    }
}
