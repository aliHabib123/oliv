<?php

namespace App\Services\Home;

use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\Preset;
use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Services\Commerce\IdCodec;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Card 6.13: fills a client's Home screen from the template (preset) they chose at sign-up, so
 * Home is never empty. The template's sections use lists that fill from the client's own store
 * (category menu, brands, newest products); a section marked with a collection number becomes a
 * product row of the client's Nth collection, and is left out when the store has fewer. Texts
 * come in the client's languages (English and Arabic are shipped), always including their default.
 *
 * The choice is kept at config.onboarding.template with a fingerprint of what was written, so
 * choosing again replaces the starter content but never a Home the client has since edited.
 */
class StarterHome
{
    public const SECTION_VERSION = 1;

    /** Languages the shipped starter texts exist in. */
    private const TEXT_LANGUAGES = ['en', 'ar'];

    /** @var array<int, array<string, string>> collections read this request, by client id */
    private array $collectionsRead = [];

    public function __construct(private SectionValidator $validator) {}

    /**
     * The template's sections for this client, ready to save. With $category (card 8.8, a Home screen for
     * one top-level category) the template is drawn for that category: its first collection row shows the
     * category's own products and its category grid the category's subcategories (left out when it has
     * none); further collection rows are left out.
     *
     * @param  array{handle: string, title: string, gid: string|null}|null  $category
     * @return list<array<string, mixed>>
     */
    public function sectionsFor(Tenant $tenant, Preset $preset, ?array $category = null): array
    {
        $collections = $category === null
            ? $this->collections($tenant, $preset)
            : (filled($category['gid'] ?? null) ? [app(IdCodec::class)->encode($tenant->commercePlatform(), $category['gid']) => $category['title']] : []);
        $default = $tenant->defaultLanguage();
        $sections = [];

        foreach (array_values($preset->sections ?? []) as $definition) {
            $props = $this->localize($definition['props'] ?? [], $tenant);

            if (isset($definition['collection'])) {
                $collection = array_slice($collections, (int) $definition['collection'] - 1, 1, true);

                if ($collection === []) {
                    continue;
                }

                $id = (string) array_key_first($collection);
                $props['title'] ??= [$default => (string) $collection[$id]];
                $props['source'] = ['type' => 'collection', 'value' => $id];
                $props['see_all'] = ['type' => 'collection', 'value' => $id];
            }

            // A category's Home lists that category's subcategories, not the top-level ones; without any
            // (or when the store can't say), the grid is left out rather than shown empty.
            if ($category !== null && $definition['type'] === 'shop_by_category' && ($props['source']['type'] ?? null) === 'menu') {
                $parent = (string) array_key_first($collections);

                if ($collections === [] || ! array_key_exists($parent, CatalogLookup::for($tenant)->parentCategories())) {
                    continue;
                }

                $props['source']['parent'] = $parent;
            }

            $sections[] = [
                'id' => 'starter-'.(count($sections) + 1),
                'type' => $definition['type'],
                'version' => self::SECTION_VERSION,
                'visible' => true,
                'props' => $props,
            ];
        }

        return $sections;
    }

    /**
     * Saves the client's choice: their theme, and the template's sections as the published
     * default Home tab. Returns whether the Home screen was filled (false when the client has
     * edited their Home since an earlier choice; their Home stays as it is, the choice is still saved).
     *
     * @throws StarterHomeException when the template can't be used (no theme, or sections that fail
     *                              validation); nothing is saved
     */
    public function apply(Tenant $tenant, Preset $preset): bool
    {
        $theme = $preset->theme;
        $sections = $this->sectionsFor($tenant, $preset);

        if ($theme === null || $this->validator->validate($sections, $theme, $tenant) !== []) {
            Log::error('Starter template is not valid for this client', ['tenant_id' => $tenant->id, 'preset_id' => $preset->id]);

            throw new StarterHomeException;
        }

        return DB::transaction(function () use ($tenant, $preset, $sections): bool {
            // The Tenant updated hook clears the client's home cache after commit.
            $tenant->update(['theme_id' => $preset->theme_id]);
            $tenant->unsetRelation('theme');

            $config = AppConfiguration::firstOrCreate(['tenant_id' => $tenant->id], ['config' => []]);
            $full = $config->config ?? [];
            $previous = $full['onboarding']['template']['sections_hash'] ?? null;

            $tab = HomeTab::where('tenant_id', $tenant->id)->default()->first();
            $mayFill = $this->mayFill($tenant, $tab, $previous);

            if ($mayFill) {
                $attributes = [
                    'is_default' => true,
                    'name' => 'Default tab',
                    'sections' => $sections,
                    'sections_source' => HomeTab::SOURCE_V2,
                    'draft_sections' => null,
                    'draft_updated_at' => null,
                    'status' => 'active',
                    'published_at' => $tab?->published_at ?? now(),
                ];

                $tab ? $tab->forceFill($attributes)->save() : HomeTab::create(['tenant_id' => $tenant->id, ...$attributes]);
            }

            $full['onboarding'] = [...($full['onboarding'] ?? []), 'template' => [
                'preset_id' => $preset->id,
                'sections_hash' => $mayFill ? self::hash($sections) : $previous,
                'chosen_at' => now()->toIso8601String(),
            ]];
            $config->config = $full;
            $config->save();

            return $mayFill;
        });
    }

    /**
     * Card 8.8: "Start from the template" for a top-level category's Home: the template the client chose,
     * else the first template of their industry, drawn for that category. Null when there is none.
     *
     * @param  array{handle: string, title: string, gid: string|null}  $category
     * @return list<array<string, mixed>>|null
     */
    public function forCategory(Tenant $tenant, array $category): ?array
    {
        $preset = $this->templateFor($tenant);

        if ($preset === null) {
            return null;
        }

        // Templates staff built from blocks have no per-category form: they start as they are.
        if ($preset->blocks() !== null || empty($preset->sections)) {
            return $preset->startingSections($tenant);
        }

        return $this->sectionsFor($tenant, $preset, $category);
    }

    /** The client's chosen template when it is still available for their industry, else its first one. */
    public function templateFor(Tenant $tenant): ?Preset
    {
        $available = Preset::query()->availableFor($tenant);
        $chosen = $this->chosenPresetId($tenant);

        return ($chosen !== null ? (clone $available)->whereKey($chosen)->first() : null)
            ?? $available->orderBy('id')->first();
    }

    /** The template the client saved at sign-up, when it still exists. */
    public function chosenPreset(Tenant $tenant): ?Preset
    {
        $id = $this->chosenPresetId($tenant);

        return $id !== null ? Preset::find($id) : null;
    }

    /** The id of the template the client chose (one query; the preset may since be gone). */
    public function chosenPresetId(Tenant $tenant): ?int
    {
        $id = AppConfiguration::where('tenant_id', $tenant->id)->first()?->config['onboarding']['template']['preset_id'] ?? null;

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * Card 8.4: whether choosing a template now would fill the client's Home screen (it is empty or
     * still exactly what an earlier choice wrote), or keep it because the client has changed it.
     */
    public function wouldFill(Tenant $tenant): bool
    {
        $previous = AppConfiguration::where('tenant_id', $tenant->id)->first()?->config['onboarding']['template']['sections_hash'] ?? null;

        return $this->mayFill($tenant, HomeTab::where('tenant_id', $tenant->id)->default()->first(), is_string($previous) ? $previous : null);
    }

    private function mayFill(Tenant $tenant, ?HomeTab $tab, ?string $previousHash): bool
    {
        return $this->mayReplace($tab, $previousHash) && empty($tenant->home_layout);
    }

    /** No Home yet, an empty one, or still exactly what an earlier choice wrote. */
    private function mayReplace(?HomeTab $tab, ?string $previousHash): bool
    {
        if ($tab === null) {
            return true;
        }

        if ($tab->draft_sections !== null) {
            return false;
        }

        $sections = array_values($tab->sections ?? []);

        return $sections === [] || ($previousHash !== null && hash_equals($previousHash, self::hash($sections)));
    }

    public static function hash(array $sections): string
    {
        return md5((string) json_encode(array_values($sections)));
    }

    /**
     * The client's collections, public id => title, when the template needs any. Empty when the
     * store can't be read: the rows are left out and the other sections still fill Home.
     *
     * @return array<string, string>
     */
    protected function collections(Tenant $tenant, Preset $preset): array
    {
        if (! collect($preset->sections)->contains(fn (array $definition): bool => isset($definition['collection']))) {
            return [];
        }

        try {
            return $this->collectionsRead[$tenant->id] ??= CatalogLookup::for($tenant)->search('collection', null);
        } catch (\Throwable $e) {
            Log::warning('Starter template: could not read the store\'s collections', ['tenant_id' => $tenant->id, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Turns the shipped {en, ar} texts into the client's languages; their default language is always there.
     *
     * @param  array<int|string, mixed>  $value
     * @return array<int|string, mixed>
     */
    private function localize(array $value, Tenant $tenant): array
    {
        if ($value !== [] && ! array_is_list($value) && array_diff(array_keys($value), self::TEXT_LANGUAGES) === [] && collect($value)->every(fn (mixed $text): bool => is_string($text))) {
            $default = $tenant->defaultLanguage();
            $languages = array_unique([$default, ...ClientLanguages::codesOf($tenant)]);
            $text = [];

            foreach ($languages as $code) {
                $own = $value[$code] ?? ($code === $default ? ($value['en'] ?? reset($value)) : null);

                if ($own !== null) {
                    $text[$code] = $own;
                }
            }

            return $text;
        }

        return array_map(fn (mixed $item): mixed => is_array($item) ? $this->localize($item, $tenant) : $item, $value);
    }
}
