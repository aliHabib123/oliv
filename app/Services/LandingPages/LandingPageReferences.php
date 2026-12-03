<?php

namespace App\Services\LandingPages;

use App\Models\HomeTab;
use App\Models\LandingPage;
use App\Support\LocalizedText;

/**
 * Where a client links to one of their landing pages: home tabs and other landing pages (published
 * content and drafts), as names the client recognises ("Home screen: Default tab", "Landing page:
 * Winter sale"). Shown before a page is deleted or its link changed. Push notifications already
 * sent are not stored with their link, so they can't be listed.
 */
class LandingPageReferences
{
    /**
     * @return list<string>
     */
    public function of(LandingPage $page): array
    {
        $places = [];

        $tabs = HomeTab::where('tenant_id', $page->tenant_id)->get();

        foreach ($tabs as $tab) {
            if (self::links([$tab->sections, $tab->draft_sections], $page->handle)) {
                $places[] = 'Home screen: '.($tab->category_handle === null ? 'Default tab' : ($tab->category_title ?: $tab->category_handle));
            }
        }

        $default = $page->tenant?->defaultLanguage() ?? 'en';

        $others = LandingPage::forTenant($page->tenant_id)->whereKeyNot($page->getKey())->orderBy('handle')->get();

        foreach ($others as $other) {
            if (self::links([$other->sections, $other->banner, $other->draft], $page->handle)) {
                $places[] = 'Landing page: '.(LocalizedText::pick($other->editorContent()['title'], $default) ?? $other->handle);
            }
        }

        return $places;
    }

    /**
     * Whether any link {type: landing_page, value: $handle} sits anywhere in $documents.
     */
    public static function links(mixed $documents, string $handle): bool
    {
        if (! is_array($documents)) {
            return false;
        }

        if (($documents['type'] ?? null) === 'landing_page' && ($documents['value'] ?? null) === $handle) {
            return true;
        }

        foreach ($documents as $value) {
            if (is_array($value) && self::links($value, $handle)) {
                return true;
            }
        }

        return false;
    }
}
