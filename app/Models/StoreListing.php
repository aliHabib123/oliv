<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Card 10.9: what a client would like their App Store and Google Play pages to say. Optional: it
 * never blocks "Submit my app" and is not a Setup step; YottoCode writes anything left empty. Texts
 * are per language ({"en": "...", "ar": "..."}). Edited on the client's Store listing page, read
 * by staff on the client's Store listing tab (StoreListingExport). Kept on a store reset.
 */
class StoreListing extends Model
{
    /** The texts written per language. */
    public const TEXTS = ['name', 'subtitle', 'short_description', 'description', 'keywords'];

    /** Longest text per field, as the stores allow. */
    public const MAX = [
        'name' => 30,
        'subtitle' => 30,
        'short_description' => 80,
        'description' => 4000,
        'keywords' => 100,
    ];

    protected $fillable = [
        'tenant_id',
        'name',
        'subtitle',
        'short_description',
        'description',
        'keywords',
        'apple_category',
        'google_category',
        'support_email',
        'support_url',
        'privacy_url',
        'marketing_url',
        'collects_personal_data',
        'personal_data_details',
        'has_ads',
        'age_restricted',
        'age_restriction_details',
        'updated_by',
    ];

    protected $casts = [
        'name' => 'array',
        'subtitle' => 'array',
        'short_description' => 'array',
        'description' => 'array',
        'keywords' => 'array',
        'collects_personal_data' => 'boolean',
        'has_ads' => 'boolean',
        'age_restricted' => 'boolean',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
