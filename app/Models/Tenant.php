<?php

namespace App\Models;

use App\Services\Home\HomeTabCache;
use App\Services\Overview\ClientOverview;
use App\Services\Welcome\WelcomeScreens;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Tenant extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'app_key',
        'shopify_shop_domain',
        'shopify_storefront_token',
        'shopify_admin_token',
        'shopify_client_id',
        'shopify_client_secret',
        'shopify_admin_token_expires_at',
        'shopify_admin_refresh_token',
        'status',
        'commerce_platform',
        'home_layout',
        'theme_id',
        'timezone',
    ];

    /** Time zone for clients who haven't picked one (Store details). */
    public const DEFAULT_TIMEZONE = 'Asia/Dubai';

    protected $casts = [
        'home_layout' => 'array',
        'intro_config' => 'array',
        'welcome_screens' => 'array',
        'welcome_screens_draft' => 'array',
        'welcome_screens_draft_saved_at' => 'datetime',
        'welcome_screens_published_at' => 'datetime',
        'shopify_admin_token_expires_at' => 'datetime',
        'shopify_connected_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (Tenant $tenant): void {
            if (empty($tenant->app_key)) {
                do {
                    $appKey = Str::uuid()->toString();
                } while (static::where('app_key', $appKey)->exists());

                $tenant->app_key = $appKey;
            }

            if (empty($tenant->theme_id)) {
                $tenant->theme_id = Theme::default()?->id;
            }
        });

        // Card 3.16: staff entering a custom app's credentials connect the store, as the OAuth callback does.
        static::saving(function (Tenant $tenant): void {
            if (filled($tenant->shopify_client_secret) && filled($tenant->shopify_shop_domain)
                && $tenant->isDirty(['shopify_client_secret', 'shopify_shop_domain']) && ! $tenant->isDirty('shopify_connected_at')) {
                $tenant->shopify_connected_at = now();
            }
        });

        static::updated(function (Tenant $tenant): void {
            if ($tenant->wasChanged(['theme_id', 'home_layout'])) {
                DB::afterCommit(fn () => HomeTabCache::forgetTenant($tenant->id));
            }

            if ($tenant->wasChanged('welcome_screens')) {
                DB::afterCommit(function () use ($tenant): void {
                    WelcomeScreens::forget($tenant->id);
                    ClientOverview::forgetLiveContent($tenant->id);
                });
            }

            if ($tenant->wasChanged('theme_id')) {
                DB::afterCommit(fn () => ClientOverview::forgetLiveContent($tenant->id));
            }
        });
    }

    /**
     * The client's time zone (a PHP identifier such as "Europe/London"). The portal shows and
     * edits schedules in it; they are stored in UTC.
     */
    public function timezoneName(): string
    {
        $timezone = $this->timezone;

        return is_string($timezone) && in_array($timezone, \DateTimeZone::listIdentifiers(), true)
            ? $timezone
            : self::DEFAULT_TIMEZONE;
    }

    /**
     * The store platform behind this client's app, e.g. "shopify".
     */
    public function commercePlatform(): string
    {
        return $this->commerce_platform ?: 'shopify';
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function theme(): BelongsTo
    {
        return $this->belongsTo(Theme::class);
    }

    public function homeTabs()
    {
        return $this->hasMany(HomeTab::class);
    }

    public function paymentGateways()
    {
        return $this->hasMany(PaymentGateway::class);
    }
}
