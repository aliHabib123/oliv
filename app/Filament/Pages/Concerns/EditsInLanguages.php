<?php

namespace App\Filament\Pages\Concerns;

use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Services\EditingLanguage;
use App\Support\LocalizedText;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\View as ViewComponent;

/**
 * Card 9.4: editing in one language at a time. The page shows the "Editing: English | العربية | Français"
 * switch (editingLanguageSwitch(), placed at the top of its form) with "N missing" per language, and
 * "Copy from <default>"; its text fields (LocalizedTextInput) and per-language pictures (LanguagePictures)
 * show only the picked language. The others stay in the form state, hidden, so saving keeps every
 * language as it was. The choice is the user's (EditingLanguage, in the session), shared by every editor
 * and followed by the phone previews (EditingLanguage::EVENT).
 *
 * The page implements EditsOneLanguageAtATime, keeps its form state in $data and gives its client with
 * languagesClient(). Hooks: editingLanguageChanged() (e.g. a preview drawn by the page itself) and
 * translationsCopied() (e.g. refresh the preview).
 */
trait EditsInLanguages
{
    abstract protected function languagesClient(): ?Tenant;

    /** Runs after the user picks another language. */
    protected function editingLanguageChanged(string $language): void {}

    /** Runs after "Copy from <default>" filled texts in the form. */
    protected function translationsCopied(): void {}

    public function editingLanguage(): ?string
    {
        $tenant = $this->languagesClient();

        if (! $tenant || count(ClientLanguages::of($tenant)) < 2) {
            return null;
        }

        return EditingLanguage::current($tenant);
    }

    public function setEditingLanguage(string $language): void
    {
        $tenant = $this->languagesClient();

        if (! $tenant) {
            return;
        }

        $language = EditingLanguage::choose($tenant, $language);

        $this->dispatch(EditingLanguage::EVENT, language: $language);
        $this->editingLanguageChanged($language);
    }

    /**
     * "Copy from <default>": fills the texts that are empty in the language being edited with the default
     * language's text, as a starting point. Nothing written in that language changes, and nothing is
     * saved: leaving without saving undoes it.
     */
    public function copyFromDefaultLanguage(): void
    {
        $tenant = $this->languagesClient();
        $language = $this->editingLanguage();

        if (! $tenant || $language === null || $language === $tenant->defaultLanguage()) {
            return;
        }

        $filled = 0;
        $this->data = LocalizedText::fillUntranslated($this->data ?? [], $tenant->defaultLanguage(), $language, $filled);

        $this->translationsCopied();

        $name = ClientLanguages::nameOf($tenant, $language);
        $default = ClientLanguages::nameOf($tenant, $tenant->defaultLanguage());

        Notification::make()
            ->success()
            ->title($filled === 1 ? "1 text copied from {$default}" : "{$filled} texts copied from {$default}")
            ->body("Replace them with your {$name} text. Nothing is saved until you save; leave without saving to undo.")
            ->send();
    }

    /**
     * Texts filled in the default language but empty in each other language, from the form as it is now.
     *
     * @return array<string, int> code => missing
     */
    public function missingTranslations(): array
    {
        $tenant = $this->languagesClient();

        if (! $tenant) {
            return [];
        }

        $default = $tenant->defaultLanguage();
        $missing = [];

        foreach (ClientLanguages::codesOf($tenant) as $code) {
            $missing[$code] = LocalizedText::untranslated($this->data ?? [], $default, $code);
        }

        return $missing;
    }

    /** The switch, for the top of the page's form; nothing for a client with one language. */
    protected function editingLanguageSwitch(): ViewComponent
    {
        return ViewComponent::make('filament.editing-language')
            ->key('editing-language')
            ->visible(fn (): bool => $this->editingLanguage() !== null)
            ->viewData(fn (): array => $this->editingLanguageView());
    }

    /**
     * @return array{languages: list<array{code: string, name: string, default: bool, missing: int, dir: string}>, current: string, defaultName: string, missingHere: int}
     */
    protected function editingLanguageView(): array
    {
        $tenant = $this->languagesClient();
        $current = $this->editingLanguage() ?? '';
        $missing = $this->missingTranslations();
        $default = $tenant?->defaultLanguage();

        $languages = array_map(fn (array $language): array => [
            ...$language,
            'default' => $language['code'] === $default,
            'missing' => $missing[$language['code']] ?? 0,
            'dir' => ClientLanguages::direction($language['code']),
        ], $tenant ? ClientLanguages::of($tenant) : []);

        return [
            'languages' => $languages,
            'current' => $current,
            'defaultName' => $tenant ? ClientLanguages::nameOf($tenant, (string) $default) : '',
            'missingHere' => $missing[$current] ?? 0,
        ];
    }
}
