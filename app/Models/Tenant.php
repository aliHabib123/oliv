<?php

namespace App\Models;

use App\Jobs\SyncClientLanguages;
use App\Services\ClientLanguages;
use App\Services\Home\HomeTabCache;
use App\Services\LandingPages\LandingPageCache;
use App\Services\Overview\ClientOverview;
use App\Services\Welcome\WelcomeScreens;
use App\Support\StoredImage;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
        'languages',
        'default_language',
        // Card 5.1, staff only (EditTenant::STAFF_ONLY_FIELDS): paths on the public disk and a #RRGGBB colour.
        'app_icon',
        'app_splash',
        'app_splash_color',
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
        'languages' => 'array',
        'firebase_service_account' => 'encrypted:array',
        'firebase_android_config' => 'encrypted',
        'firebase_ios_config' => 'encrypted',
    ];

    /**
     * Card 3.20: Firebase keys and files, set by staff only through FirebaseSettings (never
     * mass assigned, never serialised, never filled into a form).
     *
     * @var list<string>
     */
    protected $hidden = [
        'firebase_service_account',
        'firebase_android_config',
        'firebase_ios_config',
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

        // Card 3.18: a connected store fills the client's languages while none are stored. A stored set
        // (e.g. edited by staff) is kept on a reconnect; staff refresh it with "Use the store's languages".
        static::created(function (Tenant $tenant): void {
            if ($tenant->shopify_connected_at !== null && ! ClientLanguages::hasStored($tenant)) {
                SyncClientLanguages::dispatch($tenant->id)->afterCommit();
            }
        });

        static::updated(function (Tenant $tenant): void {
            if ($tenant->wasChanged(['theme_id', 'home_layout'])) {
                DB::afterCommit(fn () => HomeTabCache::forgetTenant($tenant->id));
            }

            // Landing page widgets follow the theme's section rules.
            if ($tenant->wasChanged('theme_id')) {
                DB::afterCommit(fn () => LandingPageCache::forgetTenant($tenant->id));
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

            // Card 5.1: a replaced or removed app icon or splash leaves no file behind.
            foreach (['app_icon', 'app_splash'] as $field) {
                $old = $tenant->getOriginal($field);

                if ($tenant->wasChanged($field) && is_string($old) && $old !== '' && ! StoredImage::isUrl($old)) {
                    DB::afterCommit(fn () => Storage::disk(StoredImage::DISK)->delete($old));
                }
            }

            if ($tenant->wasChanged('shopify_connected_at') && $tenant->shopify_connected_at !== null && ! ClientLanguages::hasStored($tenant)) {
                SyncClientLanguages::dispatch($tenant->id)->afterCommit();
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
     * The languages the client's content is written in, default first (ClientLanguages).
     *
     * @return list<array{code: string, name: string}>
     */
    public function contentLanguages(): array
    {
        return ClientLanguages::of($this);
    }

    /** The language every text of the client's content has (ClientLanguages). */
    public function defaultLanguage(): string
    {
        return ClientLanguages::defaultOf($this);
    }

    /** Whether pushes can be sent: the client's Firebase server key is saved (card 3.20). */
    public function hasFirebase(): bool
    {
        return is_array($this->firebase_service_account) && filled($this->firebase_service_account['project_id'] ?? null);
    }

    public function firebaseProjectId(): ?string
    {
        return $this->hasFirebase() ? $this->firebase_service_account['project_id'] : null;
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

    public function landingPages()
    {
        return $this->hasMany(LandingPage::class);
    }

    public function paymentGateways()
    {
        return $this->hasMany(PaymentGateway::class);
    }
}
