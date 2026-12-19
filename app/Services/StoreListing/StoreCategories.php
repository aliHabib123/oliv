<?php

namespace App\Services\StoreListing;

/**
 * Card 10.9: the categories a client can pick for their app on each store, by the code each store
 * uses (App Store Connect's category ids, Google Play's category names), so the export can be
 * pasted or handed to fastlane as it is. Games and developer categories are left out: a YottoCode
 * app is a store's app.
 */
final class StoreCategories
{
    public const APPLE = [
        'SHOPPING' => 'Shopping',
        'LIFESTYLE' => 'Lifestyle',
        'FOOD_AND_DRINK' => 'Food & Drink',
        'HEALTH_AND_FITNESS' => 'Health & Fitness',
        'BOOKS' => 'Books',
        'BUSINESS' => 'Business',
        'EDUCATION' => 'Education',
        'ENTERTAINMENT' => 'Entertainment',
        'FINANCE' => 'Finance',
        'GRAPHICS_AND_DESIGN' => 'Graphics & Design',
        'MAGAZINES_AND_NEWSPAPERS' => 'Magazines & Newspapers',
        'MEDICAL' => 'Medical',
        'MUSIC' => 'Music',
        'NAVIGATION' => 'Navigation',
        'NEWS' => 'News',
        'PHOTO_AND_VIDEO' => 'Photo & Video',
        'PRODUCTIVITY' => 'Productivity',
        'REFERENCE' => 'Reference',
        'SOCIAL_NETWORKING' => 'Social Networking',
        'SPORTS' => 'Sports',
        'TRAVEL' => 'Travel',
        'UTILITIES' => 'Utilities',
        'WEATHER' => 'Weather',
    ];

    public const GOOGLE = [
        'SHOPPING' => 'Shopping',
        'LIFESTYLE' => 'Lifestyle',
        'BEAUTY' => 'Beauty',
        'FOOD_AND_DRINK' => 'Food & Drink',
        'HEALTH_AND_FITNESS' => 'Health & Fitness',
        'HOUSE_AND_HOME' => 'House & Home',
        'ART_AND_DESIGN' => 'Art & Design',
        'AUTO_AND_VEHICLES' => 'Auto & Vehicles',
        'BOOKS_AND_REFERENCE' => 'Books & Reference',
        'BUSINESS' => 'Business',
        'EDUCATION' => 'Education',
        'ENTERTAINMENT' => 'Entertainment',
        'EVENTS' => 'Events',
        'FINANCE' => 'Finance',
        'MAPS_AND_NAVIGATION' => 'Maps & Navigation',
        'MEDICAL' => 'Medical',
        'MUSIC_AND_AUDIO' => 'Music & Audio',
        'NEWS_AND_MAGAZINES' => 'News & Magazines',
        'PARENTING' => 'Parenting',
        'PHOTOGRAPHY' => 'Photography',
        'PRODUCTIVITY' => 'Productivity',
        'SOCIAL' => 'Social',
        'SPORTS' => 'Sports',
        'TRAVEL_AND_LOCAL' => 'Travel & Local',
        'WEATHER' => 'Weather',
    ];

    public static function appleLabel(?string $code): ?string
    {
        return $code === null ? null : (self::APPLE[$code] ?? null);
    }

    public static function googleLabel(?string $code): ?string
    {
        return $code === null ? null : (self::GOOGLE[$code] ?? null);
    }
}
