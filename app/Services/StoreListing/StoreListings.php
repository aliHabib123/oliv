<?php

namespace App\Services\StoreListing;

use App\Models\AppConfiguration;
use App\Models\StoreListing;
use App\Models\Tenant;
use App\Models\User;
use App\Services\StaffAlerts;
use App\Support\LocalizedText;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Card 10.9: the client's optional store listing. Not a Setup step: it is never counted in steps
 * left or readiness and never blocks "Submit my app"; YottoCode writes anything left empty.
 *
 * The client's owner and admins fill it in (as Store details and Branding); staff read it on the
 * client. A new listing starts from what the client already gave us (app name, contact email,
 * privacy policy link). Once the client has submitted their app, staff get a bell when it changes.
 */
class StoreListings
{
    /** Who edits it: the client's owner and admins, as the other settings pages. */
    public const ROLES = ['owner', 'admin'];

    public function __construct(private StaffAlerts $alerts) {}

    public static function mayEdit(?User $user, Tenant $tenant): bool
    {
        return $user !== null
            && ! $user->hasRole('super_admin')
            && (int) $user->tenant_id === $tenant->id
            && $user->hasAnyRole(self::ROLES);
    }

    /** Staff, and whoever edits it. */
    public static function mayView(?User $user, Tenant $tenant): bool
    {
        return $user !== null && ($user->hasRole('super_admin') || self::mayEdit($user, $tenant));
    }

    public static function of(Tenant $tenant): ?StoreListing
    {
        return StoreListing::where('tenant_id', $tenant->id)->first();
    }

    /**
     * What we already know about the client, for a listing they haven't saved yet and for the parts of
     * the export they left empty: the app name (in their default language, cut to the stores' 30
     * characters), their contact email and their privacy policy link (Store details).
     *
     * @return array{name: ?array<string, string>, support_email: ?string, privacy_url: ?string}
     */
    public static function known(Tenant $tenant): array
    {
        $config = AppConfiguration::where('tenant_id', $tenant->id)->first()?->config ?? [];

        $appName = Arr::get($config, 'basic.app_name');
        $appName = is_string($appName) && trim($appName) !== '' ? $appName : $tenant->name;
        $email = Arr::get($config, 'contact.email');
        $privacy = Arr::get($config, 'static_pages.privacy_policy');

        return [
            'name' => LocalizedText::clean([$tenant->defaultLanguage() => Str::limit(trim((string) $appName), StoreListing::MAX['name'], '')]),
            'support_email' => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
            'privacy_url' => is_string($privacy) && str_starts_with($privacy, 'https://') ? $privacy : null,
        ];
    }

    /**
     * The form's starting state: the saved listing, else what we already know.
     *
     * @return array<string, mixed>
     */
    public static function formState(Tenant $tenant): array
    {
        $listing = self::of($tenant);

        if ($listing === null) {
            return [...array_fill_keys(StoreListing::TEXTS, null), ...self::known($tenant)];
        }

        return Arr::only($listing->toArray(), array_values(array_diff($listing->getFillable(), ['tenant_id', 'updated_by'])));
    }

    /**
     * Saves the client's listing. Texts keep only languages with text; a "no" answer clears the
     * details that go with it. Staff get a bell when something changed after the client submitted.
     *
     * @param  array<string, mixed>  $state  the form's state
     */
    public function save(Tenant $tenant, User $by, array $state): StoreListing
    {
        $values = [];

        foreach (StoreListing::TEXTS as $text) {
            $values[$text] = LocalizedText::clean($state[$text] ?? null);
        }

        foreach (['apple_category', 'google_category', 'support_email', 'support_url', 'privacy_url', 'marketing_url', 'personal_data_details', 'age_restriction_details'] as $field) {
            $value = $state[$field] ?? null;
            $values[$field] = is_string($value) && trim($value) !== '' ? trim($value) : null;
        }

        foreach (['collects_personal_data', 'has_ads', 'age_restricted'] as $question) {
            $values[$question] = self::answer($state[$question] ?? null);
        }

        if ($values['collects_personal_data'] !== true) {
            $values['personal_data_details'] = null;
        }

        if ($values['age_restricted'] !== true) {
            $values['age_restriction_details'] = null;
        }

        $listing = StoreListing::firstOrNew(['tenant_id' => $tenant->id]);
        $listing->fill($values);

        if (! $listing->exists || $listing->isDirty()) {
            $listing->updated_by = $by->id;
            $listing->save();
            $this->changed($tenant, $by);
        }

        return $listing;
    }

    /**
     * Something in the listing changed (a picture added or removed): "Last updated" moves on and, once
     * the app is submitted, staff are told.
     */
    public function touched(Tenant $tenant, User $by): void
    {
        $listing = StoreListing::firstOrNew(['tenant_id' => $tenant->id]);

        if (! $listing->exists) {
            $listing->fill(self::known($tenant));
        }

        $listing->updated_by = $by->id;
        $listing->updated_at = now();
        $listing->save();

        $this->changed($tenant, $by);
    }

    private function changed(Tenant $tenant, User $by): void
    {
        // Before the first submission staff read it with everything else when the app comes in.
        if (! $tenant->inFirstSetup()) {
            $this->alerts->clientChangedStoreListing($tenant, $by);
        }
    }

    /** "yes" / "no" (or a boolean) as true / false; anything else unanswered. */
    private static function answer(mixed $value): ?bool
    {
        return match (true) {
            $value === true, $value === 'yes', $value === '1', $value === 1 => true,
            $value === false, $value === 'no', $value === '0', $value === 0 => false,
            default => null,
        };
    }
}
