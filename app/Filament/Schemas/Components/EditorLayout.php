<?php

namespace App\Filament\Schemas\Components;

use Closure;
use Filament\Forms\Components\Builder;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;

/**
 * The shared editor layout (card 8.5) as a schema component: the form components on the left,
 * the phone preview on the right, sticky and scaled to fit the window. Every portal page with a
 * phone preview uses it, so no page lays out its own preview column or frame. Renders
 * resources/views/components/editor-layout.blade.php.
 *
 *     EditorLayout::make(form: [$intro, $this->getFormContentComponent()], preview: [LivewireComponent::make(...)])
 */
class EditorLayout extends Component
{
    public const PREVIEW_SCHEMA_KEY = 'preview';

    /**
     * @var view-string
     */
    protected string $view = 'filament.schemas.editor-layout';

    protected string|Closure $previewLabel = 'Preview';

    /**
     * @param  array<Component>  $form
     * @param  array<Component>  $preview
     */
    final public function __construct(array $form = [], array $preview = [])
    {
        $this->childComponents($form);
        $this->childComponents($preview, self::PREVIEW_SCHEMA_KEY);
    }

    /**
     * @param  array<Component>  $form
     * @param  array<Component>  $preview
     */
    public static function make(array $form = [], array $preview = []): static
    {
        $static = app(static::class, ['form' => $form, 'preview' => $preview]);
        $static->configure();

        return $static;
    }

    public function previewLabel(string|Closure $label): static
    {
        $this->previewLabel = $label;

        return $this;
    }

    public function getPreviewLabel(): string
    {
        return (string) $this->evaluate($this->previewLabel);
    }

    /**
     * For a Builder's ->collapsed(): the first item opens and the rest start closed, so a long list
     * reads as rows (one open at a time; public/js/editor-layout.js keeps it that way).
     */
    public static function onlyFirstItemOpen(): Closure
    {
        return function (?Schema $item, Builder $component): bool {
            if (! $item) {
                return false;
            }

            $first = array_key_first((array) $component->getRawState());

            return $first === null || ! str_ends_with((string) $item->getStatePath(), '.'.$first.'.data');
        };
    }
}
