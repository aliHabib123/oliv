<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\UniqueConstraintViolationException;

class DeviceToken extends Model
{
    /** Push goes through Firebase Cloud Messaging only (card 3.20); push_token is the FCM registration token. */
    public const PROVIDER_FIREBASE = 'firebase';

    protected $fillable = [
        'tenant_id',
        'user_id',
        'customer_id',
        'customer_token_id',
        'push_token',
        'provider',
        'device_type',
        'platform',
        'app_version',
        'language',
        'country',
        'metadata',
        'last_active_at',
    ];

    protected $casts = [
        'metadata' => 'array',
        'last_active_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customerToken(): BelongsTo
    {
        return $this->belongsTo(CustomerToken::class);
    }

    /**
     * Devices of signed-in shoppers whose session is still active (card 3.10).
     */
    public function scopeSignedIn(Builder $query): Builder
    {
        return $query->whereNotNull('customer_id')
            ->whereHas('customerToken', fn (Builder $token) => $token->active()
                ->whereColumn('customer_tokens.tenant_id', 'device_tokens.tenant_id')
                ->whereColumn('customer_tokens.customer_id', 'device_tokens.customer_id'));
    }

    /**
     * Register or refresh a device of one client. Only a valid customer token links (or
     * relinks) it; without one an existing link is kept, since anyone holding the push token
     * could send that request (card 3.15). Ending the session unlinks it (CustomerSessions).
     */
    public static function registerToken(
        int $tenantId,
        string $pushToken,
        ?int $userId = null,
        ?string $provider = self::PROVIDER_FIREBASE,
        ?string $deviceType = null,
        ?string $platform = null,
        ?string $appVersion = null,
        ?array $metadata = null,
        ?CustomerToken $customerToken = null,
        ?string $language = null,
        ?string $country = null,
    ): self {
        $attributes = [
            'user_id' => $userId,
            'provider' => $provider,
            'device_type' => $deviceType,
            'platform' => $platform,
            'app_version' => $appVersion,
            'metadata' => $metadata,
            'last_active_at' => now(),
        ];

        // Card 8.10: the app's language, for pushes "By language". A registration without it keeps the last one.
        if ($language !== null) {
            $attributes['language'] = $language;
        }

        // Card 9.3: the shopper's country, for pushes "By country". Likewise kept when left out.
        if ($country !== null) {
            $attributes['country'] = $country;
        }

        if ($customerToken) {
            $attributes += ['customer_id' => $customerToken->customer_id, 'customer_token_id' => $customerToken->id];
        }

        $key = ['tenant_id' => $tenantId, 'push_token' => $pushToken];

        try {
            return static::updateOrCreate($key, $attributes);
        } catch (UniqueConstraintViolationException) {
            // A concurrent first registration of the same device created it first.
            return static::updateOrCreate($key, $attributes);
        }
    }

    /**
     * Devices whose app is in this language (card 8.10): the code itself or a regional form of it
     * (en matches en-GB), except a regional form the client offers as a language of its own (with fr
     * and fr-CA, fr-CA phones are only fr-CA's: exact match first). For the client's default language, also devices that never reported a
     * language or report one the client doesn't offer (any more): the app shows those shoppers
     * the client's default language.
     *
     * @param  list<string>  $clientLanguages  the client's language codes (letters, digits and a hyphen only, so no LIKE wildcards)
     */
    public function scopeInLanguage(Builder $query, string $language, array $clientLanguages, bool $isDefault): Builder
    {
        $matches = function (Builder $query, string $code): void {
            $query->where('device_tokens.language', $code)
                ->orWhere('device_tokens.language', 'like', $code.'-%');
        };

        // Card 9.4 QA: a regional form the client offers itself (fr-CA next to fr) is its own group, so
        // those phones are not also counted (or sent a push) as the base language.
        $regional = array_values(array_filter($clientLanguages, fn (string $code): bool => str_starts_with($code, $language.'-')));

        return $query->where(function (Builder $query) use ($language, $clientLanguages, $isDefault, $matches, $regional): void {
            $query->where(function (Builder $query) use ($language, $matches, $regional): void {
                $query->where(fn (Builder $query) => $matches($query, $language));

                foreach ($regional as $code) {
                    $query->whereNot(fn (Builder $query) => $matches($query, $code));
                }
            });

            if ($isDefault) {
                $query->orWhereNull('device_tokens.language')
                    ->orWhereNot(function (Builder $query) use ($clientLanguages, $matches): void {
                        foreach ($clientLanguages as $code) {
                            $query->orWhere(fn (Builder $query) => $matches($query, $code));
                        }
                    });
            }
        });
    }

    /**
     * Devices in these countries (card 9.3). For the client's default country, also devices that never
     * reported a country or report one the client doesn't offer (any more): the app shows those shoppers
     * the default country. Countries the client doesn't offer match no device.
     *
     * @param  list<string>  $countries  the picked countries
     * @param  list<string>  $clientCountries  the countries the client offers
     */
    public function scopeInCountries(Builder $query, array $countries, array $clientCountries, ?string $defaultCountry): Builder
    {
        $countries = array_values(array_intersect($countries, $clientCountries));

        return $query->where(function (Builder $query) use ($countries, $clientCountries, $defaultCountry): void {
            $query->whereIn('device_tokens.country', $countries);

            if ($defaultCountry !== null && in_array($defaultCountry, $countries, true)) {
                $query->orWhereNull('device_tokens.country')
                    ->orWhereNotIn('device_tokens.country', $clientCountries);
            }
        });
    }

    /**
     * Whether the device is linked to a shopper whose session is still active, i.e. one
     * that only that shopper's token may unlink.
     */
    public function isLinkedToActiveSession(): bool
    {
        return $this->customer_id !== null
            && static::whereKey($this->getKey())->signedIn()->exists();
    }
}
