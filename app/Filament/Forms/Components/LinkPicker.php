<?php

namespace App\Filament\Forms\Components;

use App\Models\LandingPage;
use App\Models\Tenant;
use App\Services\Home\CatalogLookup;
use App\Support\LocalizedText;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * Where a tap goes: one field for every link in a home section. Its state is the
 * contract link object {type, value} (contracts/sections/v1/common.schema.json#/$defs/link),
 * or null when nothing is picked.
 *
 * Product, collection, category and brand are searched in the client's store
 * (CatalogLookup, cached like /v1/catalog); the stored value is the store's opaque id.
 * Web page accepts only http(s) addresses. Landing page lists the client's landing pages
 * (any status, so a page can be linked before it goes live); the stored value is its handle.
 */
class LinkPicker extends Component
{
    public const TYPE_LABELS = [
        'product' => 'Product',
        'collection' => 'Collection',
        'category' => 'Category',
        'brand' => 'Brand',
        'url' => 'Web page',
        'landing_page' => 'Landing page',
    ];

    protected string $view = 'filament-schemas::components.grid';

    /** @var list<string> */
    protected array $types = ['product', 'collection', 'category', 'brand', 'url', 'landing_page'];

    protected bool $isRequired = false;

    protected string $typeLabel = 'When tapped, open';

    protected Tenant|Closure|null $tenant = null;

    private ?CatalogLookup $lookup = null;

    final public function __construct(string $name)
    {
        $this->statePath($name);
    }

    public static function make(string $name = 'link'): static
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
            Select::make('type')
                ->label(fn (): string => $this->typeLabel)
                ->options(fn (): array => array_intersect_key(self::TYPE_LABELS, array_flip($this->types)))
                ->placeholder($this->isRequired ? 'Choose' : 'Nothing (not tappable)')
                ->required($this->isRequired)
                ->native(false)
                ->live()
                ->afterStateUpdated(fn (Set $set) => $set('value', null)),

            ...array_map(
                fn (string $kind): Select => self::catalogSelect($kind, fn (): ?CatalogLookup => $this->lookup())
                    ->visible(fn (Get $get): bool => $get('type') === $kind),
                array_values(array_intersect(CatalogLookup::KINDS, $this->types)),
            ),

            Select::make('value')
                ->label('Landing page')
                ->options(fn (): array => $this->landingPageOptions())
                ->getOptionLabelUsing(fn ($value): string => $this->landingPageOptions()[$value] ?? 'This landing page no longer exists')
                ->searchable()
                ->native(false)
                ->required()
                ->noSearchResultsMessage('No landing page matches that search.')
                ->visible(fn (Get $get): bool => $get('type') === 'landing_page' && in_array('landing_page', $this->types, true)),

            TextInput::make('value')
                ->label('Web address')
                ->placeholder('https://')
                ->url()
                ->rules(['regex:/^https?:\/\//i'])
                ->validationMessages(['regex' => 'Enter a web address that starts with http:// or https://.'])
                ->maxLength(2048)
                ->required()
                ->visible(fn (Get $get): bool => $get('type') === 'url'),
        ]);

        // The field's state is the contract link, or null when nothing is picked.
        $this->mutateDehydratedStateUsing(fn (?array $state): ?array => self::toContract($state));
    }

    /**
     * @param  list<string>  $types  any of product, collection, category, brand, url, landing_page
     */
    public function types(array $types): static
    {
        $this->types = array_values(array_intersect(array_keys(self::TYPE_LABELS), $types));

        return $this;
    }

    public function required(bool $condition = true): static
    {
        $this->isRequired = $condition;

        return $this;
    }

    public function typeLabel(string $label): static
    {
        $this->typeLabel = $label;

        return $this;
    }

    public function tenant(Tenant|Closure|null $tenant): static
    {
        $this->tenant = $tenant;

        return $this;
    }

    /**
     * @param  array<string, mixed>|null  $state
     * @return array{type: string, value: string}|null
     */
    public static function toContract(?array $state): ?array
    {
        $type = $state['type'] ?? null;
        $value = is_string($state['value'] ?? null) ? trim($state['value']) : null;

        if (! is_string($type) || ! isset(self::TYPE_LABELS[$type]) || $value === null || $value === '') {
            return null;
        }

        return ['type' => $type, 'value' => $value];
    }

    /**
     * A required Select of one kind of store item, storing its opaque id. Products are searched
     * as the client types; collections, categories and brands are listed and filtered.
     *
     * @param  Closure(): ?CatalogLookup  $lookup
     */
    public static function catalogSelect(string $kind, Closure $lookup, string $name = 'value'): Select
    {
        $select = Select::make($name)
            ->label(self::TYPE_LABELS[$kind])
            ->searchable()
            ->native(false)
            ->required()
            ->noSearchResultsMessage("No {$kind} matches that search.")
            ->getOptionLabelUsing(fn ($value): string => $lookup()?->label($kind, is_string($value) ? $value : null) ?? 'No longer in your store');

        if ($kind === 'product') {
            // Too many to list: search the store as the client types.
            return $select
                ->searchPrompt('Type to search your products')
                ->getSearchResultsUsing(fn (?string $search): array => $lookup()?->search('product', $search) ?? []);
        }

        return $select->options(fn (): array => $lookup()?->search($kind, null) ?? []);
    }

    /**
     * The client's landing pages, handle => "Title (handle)", marked when shoppers can't open them yet.
     *
     * @return array<string, string>
     */
    public function landingPageOptions(): array
    {
        $tenant = $this->evaluate($this->tenant);

        return $tenant instanceof Tenant ? self::landingPagesOf($tenant) : [];
    }

    /**
     * @return array<string, string>
     */
    public static function landingPagesOf(Tenant $tenant): array
    {
        $default = $tenant->defaultLanguage();

        return LandingPage::forTenant($tenant)
            ->orderBy('handle')
            ->get()
            ->mapWithKeys(function (LandingPage $page) use ($default): array {
                $title = LocalizedText::pick($page->editorContent()['title'], $default) ?? $page->handle;
                $note = match (true) {
                    $page->isPublished() => '',
                    $page->status === LandingPage::STATUS_UNPUBLISHED => ' · unpublished',
                    default => ' · not published yet',
                };

                return [$page->handle => "{$title} ({$page->handle}){$note}"];
            })
            ->all();
    }

    public function lookup(): ?CatalogLookup
    {
        if ($this->lookup) {
            return $this->lookup;
        }

        $tenant = $this->evaluate($this->tenant);

        return $tenant instanceof Tenant ? $this->lookup = CatalogLookup::for($tenant) : null;
    }
}
