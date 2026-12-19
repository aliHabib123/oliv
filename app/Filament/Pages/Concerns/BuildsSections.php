<?php

namespace App\Filament\Pages\Concerns;

use App\Filament\Schemas\HomeSectionBlocks;
use App\Services\Home\SectionValidator;
use Filament\Actions\Action;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Notifications\Notification;

/**
 * The section builder shared by the Home screen (card 8.8) and landing pages (card 8.9): the sections as
 * compact rows (icon, name, one-line summary, visibility eye, Move up / Move down, drag handle) that open
 * their fields in place, and "Add section", a gallery of the section types the client's theme allows,
 * grouped, each with a small picture. Pairs with EditsSections (the builder's data and errors).
 *
 * The page puts sectionList() in its form (state: data.sections) and the shared
 * filament.section-builder.adder view under it, and provides refreshPreview() and sectionsPlace().
 */
trait BuildsSections
{
    /**
     * Where the sections show, for the client ("your Home", "this page").
     */
    abstract protected function sectionsPlace(): string;

    /** Runs before a section is added from the gallery (the Home starts a tab that isn't started yet). */
    protected function beforeAddSection(): void {}

    /**
     * The section list: compact rows, every section closed until opened; sections are added from the gallery.
     *
     * @param  list<Block>  $blocks  HomeSectionBlocks::blocks() for the page
     */
    protected function sectionList(array $blocks, ?int $maxItems = null): Builder
    {
        return Builder::make('sections')
            ->label('Sections')
            ->hiddenLabel()
            ->blocks($blocks)
            ->blockIcons()
            ->maxItems($maxItems)
            ->addable(false)
            ->reorderableWithDragAndDrop()
            ->reorderableWithButtons(false)
            ->cloneable(false)
            ->collapsible()
            ->collapsed()
            ->blockNumbers(false)
            ->extraItemActions([$this->moveSectionAction('up'), $this->moveSectionAction('down'), $this->toggleSectionVisibleAction()])
            ->extraAttributes(['class' => 'yc-section-list'])
            ->live()
            ->afterStateUpdated(fn () => $this->refreshPreview())
            ->collapseAllAction(fn (Action $action) => $action->hidden())
            ->expandAllAction(fn (Action $action) => $action->hidden())
            ->columnSpanFull();
    }

    /**
     * Card 8.8 QA: "Move up" / "Move down" in a section's row, next to the eye, so the order can be changed
     * without dragging (keyboard and screen readers). Hidden on the first and last row.
     */
    protected function moveSectionAction(string $direction): Action
    {
        $up = $direction === 'up';
        $position = function (array $arguments, Builder $component): array {
            $keys = array_keys($component->getRawState() ?? []);

            return [$keys, array_search($arguments['item'] ?? null, $keys, true)];
        };

        return Action::make($up ? 'moveSectionUp' : 'moveSectionDown')
            ->label($up ? 'Move up' : 'Move down')
            ->icon($up ? 'heroicon-m-arrow-up' : 'heroicon-m-arrow-down')
            ->iconButton()
            ->color('gray')
            ->extraAttributes(['data-section-move' => $direction])
            ->visible(function (array $arguments, Builder $component) use ($position, $up): bool {
                [$keys, $at] = $position($arguments, $component);

                return $at !== false && ($up ? $at > 0 : $at < count($keys) - 1);
            })
            ->action(function (array $arguments, Builder $component) use ($position, $up): void {
                [$keys, $at] = $position($arguments, $component);
                $to = $up ? $at - 1 : $at + 1;

                if ($at === false || ! isset($keys[$to])) {
                    return;
                }

                [$keys[$at], $keys[$to]] = [$keys[$to], $keys[$at]];
                $items = $component->getRawState();
                $component->rawState(array_merge(array_flip($keys), $items));
                $component->callAfterStateUpdated();
            });
    }

    /** The eye in a section's row: hides it from shoppers (kept in the list) or shows it again. */
    protected function toggleSectionVisibleAction(): Action
    {
        $visible = fn (array $arguments, Builder $component): bool => ($component->getRawState()[$arguments['item'] ?? '']['data']['visible'] ?? true) !== false;

        return Action::make('toggleVisible')
            ->label(fn (array $arguments, Builder $component): string => $visible($arguments, $component) ? 'Hide from shoppers' : 'Show to shoppers')
            ->icon(fn (array $arguments, Builder $component): string => $visible($arguments, $component) ? 'heroicon-o-eye' : 'heroicon-o-eye-slash')
            ->iconButton()
            ->color('gray')
            ->extraAttributes(['data-section-eye' => ''])
            ->action(function (array $arguments, Builder $component) use ($visible): void {
                $items = $component->getRawState();
                $key = $arguments['item'] ?? null;

                if (! is_string($key) || ! isset($items[$key])) {
                    return;
                }

                $items[$key]['data']['visible'] = ! $visible($arguments, $component);
                $component->rawState($items);
                $component->callAfterStateUpdated();
            });
    }

    /**
     * "Add section" opens a gallery of the section types the client's theme allows, grouped, each with a
     * small picture; picking one adds it at the end of the list, open, and the phone scrolls to it.
     */
    public function addSectionAction(): Action
    {
        return Action::make('addSection')
            ->modalHeading('Add a section')
            ->modalDescription('It goes at the end of the list; drag it or use Move up to put it where you want it.')
            ->modalWidth('4xl')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalContent(fn () => view('filament.section-builder.gallery', ['groups' => $this->sectionGallery()]))
            ->action(fn (array $arguments) => $this->addSection(is_string($arguments['type'] ?? null) ? $arguments['type'] : ''));
    }

    /**
     * The gallery: the page's section types in groups, each marked when there's no room for another.
     *
     * @return list<array{label: string, types: list<array{type: string, name: string, text: string, available: bool}>}>
     */
    public function sectionGallery(): array
    {
        $allowed = array_map(fn (Block $block) => $block->getName(), $this->sectionsBuilder()?->getBlocks() ?? []);
        $available = $this->addableTypes();
        $full = $this->sectionsFull()
            ? ucfirst($this->sectionsPlace()).' has as many sections as it can hold.'
            : ucfirst($this->sectionsPlace()).' has as many as your app’s design allows.';
        $groups = [];

        foreach (HomeSectionBlocks::GALLERY as $label => $types) {
            $items = [];

            foreach ($types as $type => $text) {
                if (in_array($type, $allowed, true)) {
                    $canAdd = in_array($type, $available, true);
                    $items[] = ['type' => $type, 'name' => SectionValidator::typeLabel($type), 'text' => $canAdd ? $text : $full, 'available' => $canAdd];
                }
            }

            if ($items !== []) {
                $groups[] = ['label' => $label, 'types' => $items];
            }
        }

        return $groups;
    }

    /** Whether the list holds as many sections as the page allows in all (landing pages: 6). */
    protected function sectionsFull(): bool
    {
        $builder = $this->sectionsBuilder();
        $max = $builder?->getMaxItems();

        return $max !== null && count($builder->getRawState() ?? []) >= $max;
    }

    /** @return list<string> section types that can be added now: allowed by the theme, under its cap and the page's */
    protected function addableTypes(): array
    {
        if ($this->sectionsFull()) {
            return [];
        }

        return array_values(array_map(fn (Block $block) => $block->getName(), $this->sectionsBuilder()?->getBlockPickerBlocks() ?? []));
    }

    /**
     * Adds a section of this type at the end of the list, open in place. Only types there is room for.
     */
    public function addSection(string $type): void
    {
        // Checked first, so a refused type changes nothing (card 8.8 QA).
        if ($this->sectionsBuilder() === null || ! in_array($type, $this->addableTypes(), true)) {
            Notification::make()->danger()->title('Couldn’t add that section')
                ->body('Your app’s design doesn’t include it, or '.$this->sectionsPlace().' already has as many as it allows.')->send();

            return;
        }

        $this->beforeAddSection();

        $builder = $this->sectionsBuilder();
        $key = $builder->generateUuid();
        $items = $builder->getRawState() ?? [];
        $items[$key] = ['type' => $type, 'data' => []];

        $builder->rawState($items);
        $builder->getChildSchema($key)->fill();
        // The new section renders open; the others keep their state in the browser.
        $builder->collapsed(false, shouldMakeComponentCollapsible: false);
        $builder->callAfterStateUpdated();

        $this->dispatch('yc-section-added', key: $key);
    }

    protected function sectionsBuilder(): ?Builder
    {
        return collect($this->form->getFlatFields(withHidden: true))
            ->first(fn ($field) => $field instanceof Builder && $field->getStatePath() === 'data.sections');
    }

    /**
     * For the shared adder view (filament.section-builder.adder): whether the list is empty and whether a
     * section can be added.
     *
     * @return array{empty: bool, canAdd: bool}
     */
    protected function sectionAdderData(): array
    {
        return [
            'empty' => ($this->data['sections'] ?? []) === [],
            'canAdd' => $this->addableTypes() !== [],
        ];
    }
}
