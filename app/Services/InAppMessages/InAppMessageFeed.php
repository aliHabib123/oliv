<?php

namespace App\Services\InAppMessages;

use App\Models\InAppMessage;
use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Services\Countries\CountryTargeting;
use App\Support\ClientTime;
use Carbon\CarbonInterface;

/**
 * Card 8.10: the in-app messages a shopper sees now (contracts/in-app-messages/v1): turned on,
 * inside their dates, for this shopper's audience and (card 9.3) for their country.
 */
class InAppMessageFeed
{
    /**
     * @param  bool  $signedIn  the request carries a valid customer token
     * @param  string|null  $acceptLanguage  the Accept-Language header
     * @param  string|null  $country  the shopper's country (ResolveCommerceContext); null: any
     * @return array{version: int, messages: list<array<string, mixed>>}
     */
    public function for(Tenant $tenant, bool $signedIn, ?string $acceptLanguage, CarbonInterface $at, ?string $country = null): array
    {
        $language = self::shopperLanguage($tenant, $acceptLanguage);

        $messages = InAppMessage::forTenant($tenant)
            ->showingAt($at)
            ->latest('id')
            ->get()
            ->filter(fn (InAppMessage $message): bool => CountryTargeting::allows($tenant, $message->countries, $country) && match ($message->audience) {
                InAppMessage::AUDIENCE_SIGNED_IN => $signedIn,
                InAppMessage::AUDIENCE_GUESTS => ! $signedIn,
                InAppMessage::AUDIENCE_LANGUAGE => $message->audience_language === $language,
                default => true,
            })
            ->map(fn (InAppMessage $message): array => self::toContract($message, $tenant->defaultLanguage()))
            ->values()
            ->all();

        return ['version' => 1, 'messages' => $messages];
    }

    /**
     * @return array<string, mixed>
     */
    public static function toContract(InAppMessage $message, ?string $defaultLanguage = null): array
    {
        $banner = $message->type === InAppMessage::TYPE_TOP_BANNER;
        // Card 9.4: only when the client set pictures for other languages (optional in the contract).
        $pictures = $message->picturesForApp($defaultLanguage);

        return [
            'id' => $message->id,
            'type' => $message->type,
            'title' => $message->title,
            'message' => $message->message ?: null,
            'image' => $message->imageForApp(),
            ...($pictures === null ? [] : ['image_by_language' => $pictures]),
            'button_label' => $banner ? null : ($message->button_label ?: null),
            'link' => $message->link ?: null,
            'frequency' => $message->frequency,
            'starts_at' => ClientTime::toUtc($message->starts_at, 'UTC'),
            'ends_at' => ClientTime::toUtc($message->ends_at, 'UTC'),
        ];
    }

    /**
     * The shopper's language among the client's: the first Accept-Language entry that is one of
     * them (exactly, or by its main part: ar-AE is ar), else the client's default language.
     */
    public static function shopperLanguage(Tenant $tenant, ?string $acceptLanguage): string
    {
        $codes = ClientLanguages::codesOf($tenant);

        foreach (explode(',', (string) $acceptLanguage) as $entry) {
            $tag = trim(explode(';', $entry)[0]);

            if ($tag === '') {
                continue;
            }

            foreach ($codes as $code) {
                if (strcasecmp($tag, $code) === 0) {
                    return $code;
                }
            }

            $main = strtolower(strtok($tag, '-_'));

            foreach ($codes as $code) {
                if (strtolower(strtok($code, '-_')) === $main) {
                    return $code;
                }
            }
        }

        return $tenant->defaultLanguage();
    }
}
