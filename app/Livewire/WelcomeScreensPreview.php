<?php

namespace App\Livewire;

use App\Models\Tenant;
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
    public const EVENT = 'welcome-preview-updated';

    /** @var array<string, mixed> */
    #[Locked]
    public array $welcome = [];

    public string $locale = 'en';

    public int $slide = 0;

    #[On(self::EVENT)]
    public function updateWelcome(array $welcome = []): void
    {
        $this->welcome = $welcome;
        $this->slide = min($this->slide, WelcomeEditor::SLIDES - 1);
    }

    /**
     * @param  array<string, mixed>  $welcome
     */
    public function mount(array $welcome = []): void
    {
        $this->welcome = $welcome;
        $this->locale = ($tenant = $this->tenant()) ? $tenant->defaultLanguage() : $this->locale;
    }

    /** The signed-in user's own client. */
    private function tenant(): ?Tenant
    {
        $tenantId = auth()->user()?->tenant_id;

        return $tenantId ? Tenant::find($tenantId) : null;
    }

    public function setLocale(string $locale): void
    {
        $tenant = $this->tenant();
        $this->locale = $tenant ? HomePreview::locale($tenant, $locale) : $this->locale;
    }

    public function showSlide(int $slide): void
    {
        $this->slide = max(0, min(WelcomeEditor::SLIDES - 1, $slide));
    }

    public function render(): View
    {
        $tenant = $this->tenant();

        return view('livewire.welcome-screens-preview', [
            'preview' => $tenant ? app(WelcomePreview::class)->build($tenant, $this->welcome, $this->locale) : null,
            'languages' => $tenant?->contentLanguages() ?? [],
        ]);
    }
}
