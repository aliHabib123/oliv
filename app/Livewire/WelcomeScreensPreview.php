<?php

namespace App\Livewire;

use App\Models\Tenant;
use App\Services\Welcome\WelcomeEditor;
use App\Services\Welcome\WelcomePreview;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Phone preview of the client's welcome screens, styled by their theme, with an English /
 * Arabic switch and, for three slides, a slide switch. Follows the Welcome screens editor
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
    }

    public function setLocale(string $locale): void
    {
        $this->locale = in_array($locale, ['en', 'ar'], true) ? $locale : 'en';
    }

    public function showSlide(int $slide): void
    {
        $this->slide = max(0, min(WelcomeEditor::SLIDES - 1, $slide));
    }

    public function render(): View
    {
        $tenantId = auth()->user()?->tenant_id;
        $tenant = $tenantId ? Tenant::find($tenantId) : null;

        return view('livewire.welcome-screens-preview', [
            'preview' => $tenant ? app(WelcomePreview::class)->build($tenant, $this->welcome, $this->locale) : null,
        ]);
    }
}
