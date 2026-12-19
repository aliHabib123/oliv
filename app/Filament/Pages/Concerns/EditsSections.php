<?php

namespace App\Filament\Pages\Concerns;

use App\Filament\Schemas\HomeSectionBlocks;
use App\Services\Countries\CountryTargeting;
use App\Services\Home\GridSourceResolver;
use App\Services\Home\LegacyBlockConverter;
use App\Services\Home\SectionValidator;
use App\Support\ClientTime;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * The section editor shared by the Home screen and landing pages: a Builder named `sections` in
 * the form's `data`, its items as {type, data: {id, visible, schedule, countries, props}} (HomeSectionBlocks).
 * Turns the builder into section envelopes, maps section errors back to the fields and makes
 * raw state ready for the phone preview. The page provides resolveTenant().
 */
trait EditsSections
{
    /**
     * Stored section envelopes as builder items. Sections of a type not in $allowed are left out
     * (their labels are added to $leftOut).
     *
     * @param  list<array<string, mixed>>  $sections
     * @param  list<string>  $allowed
     * @param  list<string>  $leftOut
     * @return list<array{type: string, data: array<string, mixed>}>
     */
    protected function builderItems(array $sections, array $allowed, array &$leftOut = []): array
    {
        $items = [];

        foreach ($sections as $section) {
            if (! is_array($section) || ! in_array($section['type'] ?? null, $allowed, true)) {
                $leftOut[] = SectionValidator::typeLabel((string) (is_array($section) ? ($section['type'] ?? 'unknown') : 'unknown'));

                continue;
            }

            $props = $section['props'] ?? [];

            if (in_array($section['type'], GridSourceResolver::GRID_TYPES, true)) {
                $props['source'] ??= ['type' => 'manual'];
            }

            $items[] = [
                'type' => $section['type'],
                'data' => [
                    'id' => $section['id'] ?? HomeSectionBlocks::newId(),
                    'visible' => ($section['visible'] ?? true) === true,
                    'schedule' => [
                        'starts_at' => $section['schedule']['starts_at'] ?? null,
                        'ends_at' => $section['schedule']['ends_at'] ?? null,
                    ],
                    'countries' => CountryTargeting::effective($this->resolveTenant(), $section['countries'] ?? null),
                    'props' => $props,
                ],
            ];
        }

        return $items;
    }

    /**
     * Builder state to section envelopes: dehydrated state when saving, raw state for the preview.
     * Times arrive as UTC strings (dehydrated) or as the client typed them in their time zone
     * (raw); both end up as the contract's UTC strings.
     *
     * @param  array<int|string, mixed>  $items
     * @return list<array<string, mixed>>
     */
    protected function toSections(array $items): array
    {
        $timezone = $this->resolveTenant()->timezoneName();
        $sections = [];

        foreach (array_values($items) as $item) {
            $data = is_array($item['data'] ?? null) ? $item['data'] : [];
            $id = is_string($data['id'] ?? null) && $data['id'] !== '' ? $data['id'] : HomeSectionBlocks::newId();

            $section = [
                'id' => $id,
                'type' => $item['type'] ?? null,
                'version' => LegacyBlockConverter::SECTION_VERSION,
                'visible' => (bool) ($data['visible'] ?? true),
            ];

            $schedule = is_array($data['schedule'] ?? null) ? $data['schedule'] : [];
            $schedule = [
                'starts_at' => ClientTime::toUtc($schedule['starts_at'] ?? null, $timezone),
                'ends_at' => ClientTime::toUtc($schedule['ends_at'] ?? null, $timezone),
            ];

            // No start and no end: always shown, so no schedule at all (as sections had before).
            if ($schedule['starts_at'] !== null || $schedule['ends_at'] !== null) {
                $section['schedule'] = $schedule;
            }

            // Card 9.3: none picked is all countries, so no list at all.
            if (is_array($data['countries'] ?? null) && $data['countries'] !== []) {
                $section['countries'] = array_values($data['countries']);
            }

            $section['props'] = $this->withoutEmpty(is_array($data['props'] ?? null) ? $data['props'] : []);

            if (array_key_exists('countdown_ends_at', $section['props'])) {
                $section['props']['countdown_ends_at'] = ClientTime::toUtc($section['props']['countdown_ends_at'], $timezone);
                $section['props'] = $this->withoutEmpty($section['props']);
            }

            // Grids filled only from the store have no items of their own (the list is hidden).
            if (in_array($section['type'], GridSourceResolver::GRID_TYPES, true)) {
                $section['props']['items'] ??= [];
            }

            $sections[] = $section;
        }

        return $sections;
    }

    /**
     * Drops optional props left empty (null), at the top level and in list items (slides,
     * items, messages, banner grid rows and their banners), at any depth.
     *
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    protected function withoutEmpty(array $props): array
    {
        foreach ($props as $key => $value) {
            if ($value === null) {
                unset($props[$key]);
            } elseif (self::isListOfObjects($value)) {
                $props[$key] = array_map(fn ($item) => is_array($item) ? $this->withoutEmpty($item) : $item, $value);
            }
        }

        return $props;
    }

    protected static function isListOfObjects(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && $value !== [] && is_array($value[0]) && ! array_is_list($value[0]);
    }

    /**
     * Maps section errors to the editor fields they belong to, so they show next to the input.
     *
     * @param  list<array{section: int, path: list<string|int>, message: string}>  $errors
     * @return array<string, string>
     */
    protected function fieldErrors(array $errors): array
    {
        $fields = collect($this->form->getFlatFields(withHidden: false))
            ->map(fn ($field) => $field->getStatePath())
            ->flip();

        $itemKeys = array_keys($this->data['sections'] ?? []);
        $messages = [];

        foreach ($errors as $error) {
            if ($error['section'] < 0) {
                $messages['data.sections'] ??= $error['message'];

                continue;
            }

            $itemKey = $itemKeys[$error['section']] ?? null;
            $type = $this->data['sections'][$itemKey]['type'] ?? '';
            $base = "data.sections.{$itemKey}.data";
            $raw = $this->data['sections'][$itemKey]['data'] ?? [];
            $path = $base;

            foreach ($error['path'] as $segment) {
                if (is_int($segment)) {
                    // Repeater items are keyed by uuid in the form; schema paths use positions.
                    $segment = array_keys(is_array($raw) ? $raw : [])[$segment] ?? $segment;
                }

                $raw = is_array($raw) ? ($raw[$segment] ?? null) : null;
                $path .= ".{$segment}";
            }

            $target = collect([$path, "{$path}.".$this->resolveTenant()->defaultLanguage(), "{$path}.url", "{$path}.value", "{$path}.type"])
                ->first(fn (string $candidate) => $fields->has($candidate));

            if ($target === null || $itemKey === null) {
                $position = $error['section'] + 1;
                $target = 'data.sections';
                $error['message'] = "Section {$position} (".SectionValidator::typeLabel((string) $type)."): {$error['message']}";
            }

            $messages[$target] ??= $error['message'];
        }

        return $messages;
    }

    /**
     * Raw form state made preview-ready: uploads become URLs, keyed lists become lists.
     */
    protected function previewState(mixed $state, ?string $key = null): mixed
    {
        if ($state instanceof TemporaryUploadedFile) {
            try {
                return $state->temporaryUrl();
            } catch (\Throwable) {
                return null;
            }
        }

        if (! is_array($state)) {
            return $state;
        }

        if ($key === 'url') {
            // FileUpload state: [uuid => file]
            return $this->previewState(reset($state) ?: null, 'url');
        }

        $mapped = [];

        foreach ($state as $childKey => $value) {
            $mapped[$childKey] = $this->previewState($value, is_string($childKey) ? $childKey : null);
        }

        $isUuidKeyed = $mapped !== [] && collect(array_keys($mapped))->every(fn ($k) => is_string($k) && Str::isUuid($k));

        return $isUuidKeyed ? array_values($mapped) : $mapped;
    }
}
