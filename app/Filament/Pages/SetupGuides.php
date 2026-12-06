<?php

namespace App\Filament\Pages;

use App\Filament\Guides\Guide;
use BackedEnum;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;

/**
 * Setup guides (card 5.5): every guide the signed-in user may read, or one guide with ?guide=<key>.
 * Not in the sidebar: guides are linked next to the forms they explain (GuideLink) and from the
 * client's Overview.
 */
class SetupGuides extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-question-mark-circle';

    protected static ?string $title = 'Setup guides';

    protected static ?string $slug = 'guides';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.setup-guides';

    /** The open guide's key; null shows the list. */
    #[Locked]
    public ?string $guide = null;

    public static function canAccess(): bool
    {
        return Guide::readableByGroup() !== [];
    }

    public function mount(): void
    {
        $key = request()->query('guide');

        if ($key === null || $key === '') {
            return;
        }

        $guide = is_string($key) ? Guide::tryFrom($key) : null;

        abort_if($guide === null, 404);
        abort_unless($guide->canRead(), 403);

        $this->guide = $guide->value;
    }

    public function openGuide(): ?Guide
    {
        return $this->guide !== null ? Guide::from($this->guide) : null;
    }

    public function getTitle(): string
    {
        return $this->openGuide()?->title() ?? static::$title;
    }

    public function getBreadcrumbs(): array
    {
        return $this->openGuide() !== null
            ? [static::getUrl() => 'Setup guides', 'Guide']
            : [];
    }

    protected function getViewData(): array
    {
        return [
            'open' => $this->openGuide(),
            'groups' => Guide::readableByGroup(),
            'supportEmail' => config('guides.support_email'),
        ];
    }
}
