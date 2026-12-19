<?php

namespace App\Filament\Forms\Components;

use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Services\EditingLanguage;
use App\Support\LocalizedText;
use Closure;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Str;

/**
 * Text shoppers read, one input per language of the client being edited (card 3.18), labelled with
 * the language's own name ("Title (العربية)"), or just "Title" for a one-language client. The
 * client's default language comes first and is the only one that can be required; the others are
 * optional. Each input gets its language's lang and dir (right to left for ar, he, fa, ur).
 *
 * The client is the one given with tenant(), else the form's record when it is a client, else the
 * signed-in client user's own; without one, English only.
 *
 * Card 9.4: on a page with the "Editing:" switch (EditsOneLanguageAtATime) only the picked language's input
 * shows, labelled just "Title", with the default language's text as its placeholder; the other inputs stay
 * in the form, hidden, so their text is validated and saved as before. A hidden input with an error shows.
 *
 * State is keyed by language code; it saves as the contract localized_text (LocalizedText: empty
 * languages left out), or null when every language is empty. Text stored in a language the client
 * no longer has is kept on save next to text in the client's languages (it has no input, and the app
 * doesn't show it), so it comes back if the language is added again; when every input is empty, it
 * goes too. The server checks the client's default language.
 */
class LocalizedTextInput extends Component
{
    protected string $view = 'filament-schemas::components.grid';

    protected string $label;

    protected bool $isRequired = false;

    protected bool $isMultiline = false;

    protected int $maxLength = 255;

    /** Send each input to the server when it loses focus (e.g. to refresh a preview). */
    protected bool $isLiveOnBlur = false;

    protected Tenant|Closure|null $tenant = null;

    protected string|Closure|null $requiredLanguage = null;

    protected ?Closure $configureInput = null;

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

        // Closures get the component they run for (repeater items work on copies), not this one.
        // Card 9.4: on a page with the "Editing:" switch the inputs stack, and only the picked language's shows.
        $this->columns(fn (self $component): array => count($component->languages()) > 1 && EditingLanguage::of($component) === null ? ['default' => 1, 'sm' => 2] : ['default' => 1]);
        $this->columnSpanFull();

        $this->schema(fn (self $component): array => $component->inputs());

        $this->mutateDehydratedStateUsing(fn (?array $state, self $component): ?array => self::toContract($component->withOtherLanguages($state)));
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

    public function liveOnBlur(bool $condition = true): static
    {
        $this->isLiveOnBlur = $condition;

        return $this;
    }

    public function maxLength(int $length): static
    {
        $this->maxLength = $length;

        return $this;
    }

    /**
     * The language whose input is required (with required()), e.g. the one a push goes to; the client's
     * default language when it gives null or one the client doesn't have.
     */
    public function requiredLanguage(string|Closure|null $language): static
    {
        $this->requiredLanguage = $language;

        return $this;
    }

    /**
     * Extra settings for each language's input (counters, help): called with the input, its language and
     * whether it is the default one.
     *
     * @param  Closure(TextInput|Textarea, string, bool): (TextInput|Textarea|null)  $callback
     */
    public function configureInputUsing(Closure $callback): static
    {
        $this->configureInput = $callback;

        return $this;
    }

    private function requiredCode(string $default): string
    {
        $code = $this->evaluate($this->requiredLanguage);

        return is_string($code) && in_array($code, array_column($this->languages(), 'code'), true) ? $code : $default;
    }

    /** The client whose languages the inputs are for. */
    public function tenant(Tenant|Closure|null $tenant): static
    {
        $this->tenant = $tenant;

        return $this;
    }

    /**
     * @param  array<string, mixed>|null  $state
     * @return array<string, string>|null
     */
    public static function toContract(?array $state): ?array
    {
        return LocalizedText::clean($state);
    }

    /**
     * The label of one language's input: "Title" for a one-language client, else "Title (English)".
     *
     * @param  list<array{code: string, name: string}>  $languages
     */
    public static function inputLabel(string $label, array $languages, string $code): string
    {
        if (count($languages) <= 1) {
            return $label;
        }

        $name = collect($languages)->firstWhere('code', $code)['name'] ?? ClientLanguages::name($code);

        return "{$label} ({$name})";
    }

    /**
     * The editing client's languages, default first.
     *
     * @return list<array{code: string, name: string}>
     */
    public function languages(): array
    {
        $tenant = $this->editingTenant();

        return $tenant ? $tenant->contentLanguages() : ClientLanguages::of(new Tenant);
    }

    public function editingTenant(): ?Tenant
    {
        $tenant = $this->evaluate($this->tenant);

        if ($tenant instanceof Tenant) {
            return $tenant;
        }

        $record = $this->getRecord();

        if ($record instanceof Tenant) {
            return $record;
        }

        $user = auth()->user();

        if ($user && method_exists($user, 'hasRole') && ! $user->hasRole('super_admin') && $user->tenant_id !== null) {
            return $user->tenant instanceof Tenant ? $user->tenant : null;
        }

        return null;
    }

    /**
     * @return list<TextInput|Textarea>
     */
    private function inputs(): array
    {
        $languages = $this->languages();
        $codes = array_column($languages, 'code');
        $default = $codes[0];
        $others = array_slice($codes, 1);
        $defaultName = $languages[0]['name'];

        $inputs = [];

        foreach ($codes as $code) {
            $input = $this->input($code)
                // Card 9.4: with the switch, the picked language's input is just "Title"; the others are hidden
                // and named with their language when an error shows them ("Title (English)").
                ->label(fn (Field $component): string => EditingLanguage::of($component) === $code ? $this->label : self::inputLabel($this->label, $languages, $code))
                ->extraFieldWrapperAttributes(fn (Field $component): array => self::languageWrapper($component, $code))
                ->extraInputAttributes(['dir' => ClientLanguages::direction($code), 'lang' => $code]);

            if ($code !== $default) {
                // The default language's text, to translate from.
                $input->placeholder(fn (Field $component, Get $get): ?string => EditingLanguage::of($component) !== null && is_string($text = $get($default)) && trim($text) !== ''
                    ? Str::limit(trim($text), 120)
                    : null);
            }

            if ($this->isLiveOnBlur) {
                $input->live(onBlur: true);
            }

            // The required language is the default one, unless requiredLanguage() names another (a push to one language).
            $input->required(fn (): bool => $this->isRequired && $this->requiredCode($default) === $code);

            if ($code === $default) {
                if ($others !== [] && ! $this->isRequired) {
                    // Text in another language needs the default one too: the app falls back to it.
                    $input->requiredWith(fn (): array => $this->requiredCode($default) === $default ? $others : [])
                        ->validationMessages(['required_with' => "Add this text in {$defaultName} too."]);
                }
            } else {
                $input->hint(fn (): ?string => $this->isRequired && $this->requiredCode($default) === $code ? null : 'Optional');
            }

            if ($this->configureInput !== null) {
                $input = ($this->configureInput)($input, $code, $code === $default) ?? $input;
            }

            $inputs[] = $input;
        }

        return $inputs;
    }

    /**
     * The state with the text stored in languages the client no longer has, so saving doesn't drop it.
     *
     * @param  array<string, mixed>|null  $state
     * @return array<string, mixed>|null
     */
    private function withOtherLanguages(?array $state): ?array
    {
        $raw = $this->getRawState();

        if (! is_array($raw)) {
            return $state;
        }

        $codes = array_column($this->languages(), 'code');

        // Empty in every language the client has: the text is gone, also in languages they no longer
        // have (it looks empty, so it must not fail "Add this text in ..." or come back unseen).
        if (LocalizedText::clean(array_intersect_key($state ?? [], array_flip($codes))) === null) {
            return null;
        }

        $ordered = [];

        // The client's languages in their order (default first), then the ones they no longer have.
        foreach ($codes as $code) {
            if (array_key_exists($code, $state ?? [])) {
                $ordered[$code] = $state[$code];
            }
        }

        return [...$ordered, ...array_diff_key($state ?? [], $ordered), ...array_diff_key($raw, array_flip($codes))];
    }

    /**
     * Card 9.4: the wrapper of one language's input on a page with the "Editing:" switch: marked with its
     * language, and hidden (theme.css .yc-lang-off) unless it is the language being edited or shows an error.
     *
     * @return array<string, string>
     */
    public static function languageWrapper(Component $component, string $code): array
    {
        $editing = EditingLanguage::of($component);

        if ($editing === null) {
            return [];
        }

        return ['data-yc-lang' => $code, 'class' => $editing === $code ? 'yc-lang-field' : 'yc-lang-field yc-lang-off'];
    }

    private function input(string $language): TextInput|Textarea
    {
        return ($this->isMultiline ? Textarea::make($language)->rows(2) : TextInput::make($language))
            ->maxLength($this->maxLength);
    }
}
