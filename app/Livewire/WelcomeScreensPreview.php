<?php

namespace App\Livewire;

use App\Livewire\Concerns\PreviewsCountry;
use App\Models\Tenant;
use App\Services\Countries\CountryTargeting;
use App\Services\EditingLanguage;
use App\Services\Home\HomePreview;
use App\Services\Welcome\WelcomeEditor;
use App\Services\Welcome\WelcomePreview;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Phone preview of the client's welcome screens, styled by their theme, with a switch between
 * the client's languages (none for a one-language client) and, for three slides, a slide switch. Follows the Welcome screens editor
 * (the draft, with unsaved edits) through the `welcome-preview-updated` event.
 *
 * The client is always the signed-in user's own; the document only holds what that user
 * already sees in their editor.
 */
class WelcomeScreensPreview extends Component
{
    use PreviewsCountry;

    public const EVENT = 'welcome-preview-updated';

    /** Sent by the editor when the client works in a slide's fields (`slide` is its 0-based position). */
    public const SLIDE_EVENT = 'welcome-slide-focused';

    /** @var array<string, mixed> */
    #[Locked]
    public array $welcome = [];

    public string $locale = 'en';

    public int $slide = 0;

    #[On(self::EVENT)]
    public function updateWelcome(array $welcome = []): void
    {
        // The slide the client is on stays; only a slide that no longer exists falls back.
        $this->welcome = $welcome;
        $this->slide = $this->validSlide($this->slide);
    }

    #[On(self::SLIDE_EVENT)]
    public function focusSlide(int $slide = 0): void
    {
        $this->showSlide($slide);
    }

    /** The slide if it exists in the draft, otherwise the last one that does. */
    private function validSlide(int $slide): int
    {
        $count = count(array_filter((array) ($this->welcome['screens'] ?? []), 'is_array'));
        $last = max(0, min(WelcomeEditor::SLIDES, $count) - 1);

        return max(0, min($last, $slide));
    }

    /**
     * @param  array<string, mixed>  $welcome
     */
    public function mount(array $welcome = []): void
    {
        $this->welcome = $welcome;
        // Card 9.4: in an editor the phone shows the language being edited (the "Editing:" switch).
        $this->locale = ($tenant = $this->tenant()) ? EditingLanguage::current($tenant) : $this->locale;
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

    /** Card 9.4: the editor's "Editing:" switch changed language. */
    #[On(EditingLanguage::EVENT)]
    public function followEditingLanguage(string $language = ''): void
    {
        $this->setLocale($language);
    }

    public function setLocale(string $locale): void
    {
        $tenant = $this->tenant();
        $this->locale = $tenant ? HomePreview::locale($tenant, $locale) : $this->locale;
    }

    public function showSlide(int $slide): void
    {
        $this->slide = $this->validSlide($slide);
    }

    public function nextSlide(): void
    {
        $this->showSlide($this->slide + 1);
    }

    /** Skip leaves the slides, so the preview shows the last one (where the app's Start button is). */
    public function skipSlides(): void
    {
        $this->showSlide(WelcomeEditor::SLIDES);
    }

    public function render(): View
    {
        $tenant = $this->tenant();
        $this->slide = $this->validSlide($this->slide);

        return view('livewire.welcome-screens-preview', [
            'preview' => $tenant ? app(WelcomePreview::class)->build($tenant, $this->welcome, $this->locale) : null,
            'languages' => $tenant?->contentLanguages() ?? [],
            'countries' => $this->previewCountries($tenant),
            // Card 9.3: the picked country's name when the welcome screens aren't for it (shoppers there skip them).
            'notShownIn' => $tenant && ($country = $this->previewCountry($tenant)) !== null && ! CountryTargeting::allows($tenant, $this->welcome[CountryTargeting::KEY] ?? null, $country)
                ? collect($this->previewCountries($tenant))->firstWhere('code', $country)['label'] ?? $country
                : null,
        ]);
    }
}
