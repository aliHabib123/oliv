<?php

namespace App\Livewire;

use App\Enums\HomeLayoutMode;
use App\Livewire\Concerns\PreviewsCountry;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Branding\BrandingPreview;
use App\Services\EditingLanguage;
use App\Services\Home\HomePreview;
use App\Services\Home\SectionValidator;
use App\Support\ClientTime;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Phone preview of a home tab's sections (v2), styled by the client's theme, with a
 * country switch in the editor (card 9.3) and a switch between the client's languages (none for a one-language client). On the Home screen page it follows the editor (draft) through
 * the `home-preview-updated` event; elsewhere (preset and tab previews) it shows the
 * sections it was given.
 *
 * The client is always the signed-in user's own; sections only hold what that user
 * already sees in their editor.
 */
class HomeScreenPreview extends Component
{
    use PreviewsCountry;

    public const EVENT = 'home-preview-updated';

    /** Most sections drawn; a tab has far fewer. */
    public const MAX_SECTIONS = 50;

    /** @var list<array<string, mixed>> */
    #[Locked]
    public array $sections = [];

    /** The preview language: one of the client's languages, their default language at first. */
    public string $locale = 'en';

    /**
     * "Preview at": a date and time in the client's time zone (datetime-local value,
     * "2026-12-01T18:00"); empty means now. Sections outside their schedule at that time are greyed.
     */
    public string $previewAt = '';

    #[Locked]
    public bool $followsEditor = true;

    /**
     * Card 8.8: the top-level categories drawn as the app's tabs under the Home header (titles, and which one
     * is open), for a Home screen per top-level category; empty for one Home.
     *
     * @var array{titles: list<string>, selected: int}
     */
    public array $tabs = ['titles' => [], 'selected' => 0];

    #[On(self::EVENT)]
    public function updateSections(array $sections = [], array $tabs = []): void
    {
        if ($this->followsEditor) {
            $this->sections = self::limit($sections);
            $this->tabs = self::tabs($tabs);
        }
    }

    public function mount(array $sections = [], bool $followsEditor = true, array $tabs = []): void
    {
        $this->sections = self::limit($sections);
        $this->tabs = self::tabs($tabs);
        $this->followsEditor = $followsEditor;
        // Card 9.4: in an editor the phone shows the language being edited (the "Editing:" switch).
        $this->locale = ($tenant = $this->tenant()) ? ($this->followsEditor ? EditingLanguage::current($tenant) : $tenant->defaultLanguage()) : $this->locale;
    }

    protected function previewClient(): ?Tenant
    {
        return $this->tenant();
    }

    /** The signed-in user's own client. */
    private function tenant(): ?Tenant
    {
        $tenantId = auth()->user()?->tenant_id;

        return $tenantId ? Tenant::find($tenantId) : null;
    }

    /**
     * Known section types only, at most MAX_SECTIONS: the event payload comes from the browser.
     *
     * @return list<array<string, mixed>>
     */
    public static function limit(array $sections): array
    {
        return array_slice(array_values(array_filter(
            $sections,
            fn ($section) => is_array($section) && is_string($section['type'] ?? null) && isset(SectionValidator::TYPE_LABELS[$section['type']]),
        )), 0, self::MAX_SECTIONS);
    }

    /**
     * Tab titles as strings only (the event payload comes from the browser).
     *
     * @return array{titles: list<string>, selected: int}
     */
    public static function tabs(array $tabs): array
    {
        $titles = array_values(array_filter(is_array($tabs['titles'] ?? null) ? $tabs['titles'] : [], 'is_string'));

        return ['titles' => array_slice($titles, 0, 20), 'selected' => min(max(0, (int) ($tabs['selected'] ?? 0)), max(0, count($titles) - 1))];
    }

    /** Card 9.4: the editor's "Editing:" switch changed language. */
    #[On(EditingLanguage::EVENT)]
    public function followEditingLanguage(string $language = ''): void
    {
        if ($this->followsEditor) {
            $this->setLocale($language);
        }
    }

    public function setLocale(string $locale): void
    {
        $tenant = $this->tenant();
        $this->locale = $tenant ? HomePreview::locale($tenant, $locale) : $this->locale;
    }

    public function previewNow(): void
    {
        $this->previewAt = '';
    }

    /**
     * The moment the preview shows, in UTC; null (now) when previewAt is empty or not a date.
     */
    public static function previewMoment(string $previewAt, string $timezone): ?Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/', $previewAt)) {
            return null;
        }

        try {
            return Carbon::parse($previewAt, $timezone)->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> BrandingPreview::homeHeader() with the open tab */
    private function header(Tenant $tenant, string $locale): array
    {
        $theme = $tenant->theme ?? Theme::default();
        $config = AppConfiguration::where('tenant_id', $tenant->id)->value('config');
        $titles = $this->tabs['titles'];
        $layout = $titles === [] ? HomeLayoutMode::Single : HomeLayoutMode::PerCategory;

        return [
            ...BrandingPreview::homeHeader($tenant, $theme, $locale, is_array($config) ? $config : [], array_map(fn (string $title): array => ['id' => null, 'title' => $title], $titles), $layout),
            'selected_tab' => $this->tabs['selected'],
        ];
    }

    public function render(): View
    {
        $tenant = $this->tenant();
        $timezone = $tenant?->timezoneName() ?? Tenant::DEFAULT_TIMEZONE;
        $at = self::previewMoment($this->previewAt, $timezone);

        // Card 9.3: with a country picked, only the sections shoppers there get.
        $preview = $tenant ? app(HomePreview::class)->build($tenant, $this->forPreviewCountry($tenant, $this->sections), $this->locale, $at) : null;

        return view('livewire.home-screen-preview', [
            'preview' => $preview,
            // Card 8.8: in the editor, the whole Home as the app draws it: its header (with the tabs for a Home
            // per top-level category) and tab bar around the sections, as on the Branding phone (8.6).
            'header' => $tenant && $preview && $this->followsEditor ? $this->header($tenant, $preview['locale']) : null,
            'languages' => $tenant?->contentLanguages() ?? [],
            'countries' => $this->followsEditor ? $this->previewCountries($tenant) : [],
            'previewingLater' => $at !== null,
            'previewAtLabel' => $at !== null ? ClientTime::format($at, $timezone) : null,
            'timezoneLabel' => ClientTime::label($timezone, $at),
        ]);
    }
}
