<?php

namespace App\Livewire;

use App\Models\Tenant;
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
 * switch between the client's languages (none for a one-language client). On the Home screen page it follows the editor (draft) through
 * the `home-preview-updated` event; elsewhere (preset and tab previews) it shows the
 * sections it was given.
 *
 * The client is always the signed-in user's own; sections only hold what that user
 * already sees in their editor.
 */
class HomeScreenPreview extends Component
{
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

    #[On(self::EVENT)]
    public function updateSections(array $sections = []): void
    {
        if ($this->followsEditor) {
            $this->sections = self::limit($sections);
        }
    }

    public function mount(array $sections = [], bool $followsEditor = true): void
    {
        $this->sections = self::limit($sections);
        $this->followsEditor = $followsEditor;
        $this->locale = ($tenant = $this->tenant()) ? $tenant->defaultLanguage() : $this->locale;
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

    public function render(): View
    {
        $tenant = $this->tenant();
        $timezone = $tenant?->timezoneName() ?? Tenant::DEFAULT_TIMEZONE;
        $at = self::previewMoment($this->previewAt, $timezone);

        return view('livewire.home-screen-preview', [
            'preview' => $tenant ? app(HomePreview::class)->build($tenant, $this->sections, $this->locale, $at) : null,
            'languages' => $tenant?->contentLanguages() ?? [],
            'previewingLater' => $at !== null,
            'previewAtLabel' => $at !== null ? ClientTime::format($at, $timezone) : null,
            'timezoneLabel' => ClientTime::label($timezone, $at),
        ]);
    }
}
