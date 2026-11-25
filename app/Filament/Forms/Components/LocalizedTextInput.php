<?php

namespace App\Filament\Forms\Components;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;

/**
 * Text shoppers read, in English and (optionally) Arabic, side by side. Its state is
 * the contract localized_text {en, ar} (ar null when empty), or null when both are empty.
 */
class LocalizedTextInput extends Component
{
    protected string $view = 'filament-schemas::components.grid';

    protected string $label;

    protected bool $isRequired = false;

    protected bool $isMultiline = false;

    protected int $maxLength = 255;

    final public function __construct(string $name)
    {
        $this->statePath($name);
        $this->label = ucfirst(str_replace('_', ' ', $name));
    }

    public static function make(string $name): static
    {
        $static = app(static::class, ['name' => $name]);
        $static->configure();

        return $static;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->columns(['default' => 1, 'sm' => 2]);
        $this->columnSpanFull();

        $this->schema(fn (): array => [
            $this->input('en')
                ->label($this->label)
                ->required($this->isRequired)
                ->requiredWith('ar'),

            $this->input('ar')
                ->label("{$this->label} in Arabic")
                ->hint('Optional')
                ->extraInputAttributes(['dir' => 'rtl', 'lang' => 'ar']),
        ]);

        $this->mutateDehydratedStateUsing(fn (?array $state): ?array => self::toContract($state));
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function required(bool $condition = true): static
    {
        $this->isRequired = $condition;

        return $this;
    }

    public function multiline(bool $condition = true): static
    {
        $this->isMultiline = $condition;

        return $this;
    }

    public function maxLength(int $length): static
    {
        $this->maxLength = $length;

        return $this;
    }

    /**
     * @param  array<string, mixed>|null  $state
     * @return array{en: string, ar: ?string}|null
     */
    public static function toContract(?array $state): ?array
    {
        $clean = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;

        $en = $clean($state['en'] ?? null);
        $ar = $clean($state['ar'] ?? null);

        if ($en === null && $ar === null) {
            return null;
        }

        // en is always present in the contract; a missing one is caught by validation.
        return ['en' => (string) $en, 'ar' => $ar];
    }

    private function input(string $language): TextInput|Textarea
    {
        return ($this->isMultiline ? Textarea::make($language)->rows(2) : TextInput::make($language))
            ->maxLength($this->maxLength);
    }
}
