<?php

namespace App\Services\Welcome;

use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Services\Countries\CountryTargeting;
use App\Support\LocalizedText;

/**
 * Draft → publish for welcome screens, like Home screen tabs (HomeTabPublisher).
 *
 * The editor saves to tenants.welcome_screens_draft; GET /v1/welcome keeps serving
 * tenants.welcome_screens until publish() copies the draft over. Both hold the full
 * welcome/v1 document and are checked against the schema before they are stored.
 * Only publish changes welcome_screens, so only publish clears the client's /v1/welcome
 * cache (Tenant's updated hook).
 */
class WelcomePublisher
{
    public function __construct(private WelcomeScreens $welcome) {}

    /**
     * What the editor opens: the draft, else what shoppers see, else "not set up".
     *
     * @return array<string, mixed>
     */
    public function editorDocument(Tenant $tenant): array
    {
        foreach ([$tenant->welcome_screens_draft, $tenant->welcome_screens] as $document) {
            if (is_array($document) && in_array($document['preset'] ?? null, WelcomeScreens::PRESETS, true)) {
                return $document;
            }
        }

        return WelcomeScreens::notSetUp();
    }

    public function hasDraft(Tenant $tenant): bool
    {
        return is_array($tenant->welcome_screens_draft);
    }

    public function isPublished(Tenant $tenant): bool
    {
        return is_array($tenant->welcome_screens) && in_array($tenant->welcome_screens['preset'] ?? null, WelcomeScreens::PRESETS, true);
    }

    /**
     * Stores the document as the draft. A draft identical to what is published is dropped.
     *
     * @param  array<string, mixed>  $document
     *
     * @throws InvalidWelcomeScreensException
     */
    public function saveDraft(Tenant $tenant, array $document): void
    {
        $document = self::withCountries($document, CountryTargeting::normalize($document[CountryTargeting::KEY] ?? null));

        $this->validate($document, $tenant);

        $unchanged = $document === $tenant->welcome_screens;

        $tenant->forceFill([
            'welcome_screens_draft' => $unchanged ? null : $document,
            'welcome_screens_draft_saved_at' => $unchanged ? null : now(),
        ])->save();
    }

    /**
     * Copies the draft to what shoppers see. Returns false when there is no draft.
     *
     * @throws InvalidWelcomeScreensException
     */
    public function publish(Tenant $tenant): bool
    {
        $draft = $tenant->welcome_screens_draft;

        if (! is_array($draft)) {
            return false;
        }

        // Card 9.3: countries the client stopped offering since the draft was saved are dropped.
        $draft = self::withCountries($draft, CountryTargeting::prune($tenant, $draft[CountryTargeting::KEY] ?? null));

        $this->validate($draft, $tenant);

        $tenant->forceFill([
            'welcome_screens' => $draft,
            'welcome_screens_draft' => null,
            'welcome_screens_draft_saved_at' => null,
            'welcome_screens_published_at' => now(),
        ])->save();

        return true;
    }

    /**
     * Throws the draft away. Returns false when there was none.
     */
    public function discard(Tenant $tenant): bool
    {
        if (! $this->hasDraft($tenant)) {
            return false;
        }

        $tenant->forceFill(['welcome_screens_draft' => null, 'welcome_screens_draft_saved_at' => null])->save();

        return true;
    }

    /**
     * Against the schema and, with the client given, every text in the client's default language and
     * the countries (card 9.3: ones the client offers).
     *
     * @param  array<string, mixed>  $document
     *
     * @throws InvalidWelcomeScreensException
     */
    public function validate(array $document, ?Tenant $tenant = null): void
    {
        $errors = array_map(self::fromSchemaError(...), $this->welcome->validate($document));

        if ($tenant !== null) {
            $default = $tenant->defaultLanguage();

            foreach (LocalizedText::missing($document, $default) as $path) {
                $errors[] = ['path' => $path, 'message' => 'Add this text in '.ClientLanguages::nameOf($tenant, $default).'.'];
            }

            if (($countryError = CountryTargeting::error($tenant, $document[CountryTargeting::KEY] ?? null)) !== null) {
                $errors[] = ['path' => [CountryTargeting::KEY], 'message' => $countryError];
            }
        }

        if ($errors !== []) {
            throw new InvalidWelcomeScreensException($errors);
        }
    }

    /**
     * The document with its countries; none (all countries) leaves the key out.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    private static function withCountries(array $document, mixed $countries): array
    {
        unset($document[CountryTargeting::KEY]);

        return $countries === [] ? $document : $document + [CountryTargeting::KEY => $countries];
    }

    /**
     * Turns "$.screens[0].items[2]: missing required 'title'" into a path inside the document
     * and a plain message for the client.
     *
     * @return array{path: list<string|int>, message: string}
     */
    public static function fromSchemaError(string $error): array
    {
        [$where, $what] = array_pad(explode(': ', $error, 2), 2, '');

        preg_match_all('/\.([A-Za-z0-9_]+)|\[(\d+)\]/', substr($where, 1), $matches, PREG_SET_ORDER);
        $path = array_map(fn (array $match) => ($match[2] ?? '') !== '' ? (int) $match[2] : $match[1], $matches);

        if (preg_match("/^missing required '([^']+)'$/", $what, $missing)) {
            $path[] = $missing[1];

            return ['path' => $path, 'message' => 'This is required.'];
        }

        $message = match (true) {
            str_starts_with($what, 'expected object') && str_ends_with($what, 'got null') => 'This is required.',
            str_starts_with($what, 'shorter than') => 'This can’t be empty.',
            (bool) preg_match('/^longer than (\d+)$/', $what, $m) => "Use {$m[1]} characters or fewer.",
            (bool) preg_match('/^needs at least (\d+) items$/', $what, $m) => "Add at least {$m[1]}.",
            (bool) preg_match('/^allows at most (\d+) items$/', $what, $m) => "You can add up to {$m[1]}.",
            str_starts_with($what, 'must be one of'), str_starts_with($what, 'must equal') => 'Pick one of the options.',
            str_contains($what, 'is not a valid'), str_contains($what, 'does not match') => 'Upload this image again.',
            default => 'This value isn’t valid.',
        };

        return ['path' => $path, 'message' => $message];
    }
}
