<?php

namespace App\Models;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Enums\HomeLayoutMode;
use App\Enums\ShopifyConnectionState;
use App\Enums\StoreAccount;
use App\Jobs\SyncClientLanguages;
use App\Services\ClientLanguages;
use App\Services\ClientStoreReset;
use App\Services\Home\HomeTabCache;
use App\Services\LandingPages\LandingPageCache;
use App\Services\Messages\MessageAttachments;
use App\Services\Overview\ClientOverview;
use App\Services\Overview\StaffOverview;
use App\Services\Welcome\WelcomeScreens;
use App\Support\StoredImage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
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
        'email',
        'phone',
        'website',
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
        'home_layout_mode',
        'theme_id',
        'timezone',
        'languages',
        'default_language',
        // Card 5.1, staff only (EditTenant::STAFF_ONLY_FIELDS): paths on the public disk and a #RRGGBB colour.
        'app_icon',
        'app_splash',
        'app_splash_color',
    ];

    /** Card 5.1: top folder on the public disk for app icons and splashes, one folder per client. */
    public const APP_ASSETS_DIRECTORY = 'app-assets';

    /** Time zone for clients who haven't picked one (Store details). */
    public const DEFAULT_TIMEZONE = 'Asia/Dubai';

    /**
     * Card 5.3: app_status, app_status_reason and app_status_changed_at are not mass assignable;
     * they change only through App\Services\AppStatusChanger (which emails the client's owner).
     */
    protected $attributes = [
        'app_status' => 'setting_up',
    ];

    protected $casts = [
        'app_status' => AppStatus::class,
        'app_status_changed_at' => 'datetime',
        'firebase_invited_at' => 'datetime',
        // Card 10.2: store account invites (StoreAccount); not mass assignable, set by Setup and the Client form.
        'apple_invited_at' => 'datetime',
        'apple_invite_accepted_at' => 'datetime',
        'google_invited_at' => 'datetime',
        'google_invite_accepted_at' => 'datetime',
        'store_reset_requested_at' => 'datetime',
        'past_due_since' => 'datetime',
        'home_layout' => 'array',
        'home_layout_mode' => HomeLayoutMode::class,
        // Card 8.8: not mass assignable; set and cleared only by App\Services\Home\HomeLayoutSwitch.
        'published_home_layout_mode' => HomeLayoutMode::class,
        'intro_config' => 'array',
        'welcome_screens' => 'array',
        'welcome_screens_draft' => 'array',
        'welcome_screens_draft_saved_at' => 'datetime',
        'welcome_screens_published_at' => 'datetime',
        'shopify_admin_token_expires_at' => 'datetime',
        'shopify_connected_at' => 'datetime',
        'shopify_client_secret' => 'encrypted',
        'languages' => 'array',
        // Card 9.2: the store's published languages as last read; set only by ClientLanguages::refresh().
        'store_languages' => 'array',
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

        // Card 6.9: the billing grace runs from the first move to past_due; any other status ends it.
        static::saving(function (Tenant $tenant): void {
            if ($tenant->isDirty('status')) {
                $tenant->past_due_since = $tenant->status === 'past_due' ? ($tenant->past_due_since ?? now()) : null;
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
        // (the client's choices) is kept on a reconnect; it is read again from Settings > Languages (card 9.2).
        static::created(function (Tenant $tenant): void {
            if ($tenant->shopify_connected_at !== null && ! ClientLanguages::hasStored($tenant)) {
                SyncClientLanguages::dispatch($tenant->id)->afterCommit();
            }
        });

        static::updated(function (Tenant $tenant): void {
            // Card 6.9: counts and "needing attention" (past due, days left) follow the status;
            // card 8.2: and the Firebase invite waiting on staff; card 10.2: and the store account invites.
            if ($tenant->wasChanged(['status', 'firebase_invited_at', 'firebase_service_account', 'firebase_android_config', 'firebase_ios_config', ...StoreAccount::columns()])) {
                DB::afterCommit(fn () => StaffOverview::forget());
            }

            if ($tenant->wasChanged(['theme_id', 'home_layout', 'home_layout_mode', 'published_home_layout_mode'])) {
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

            // Card 5.1: a replaced or removed app icon or splash (Branding page, wizard, Client form)
            // leaves no file behind. Only files in the client's own app-assets folder are deleted,
            // and (card 8.2) only when no client's icon or splash still points at the file.
            foreach (['app_icon', 'app_splash'] as $field) {
                $old = $tenant->getOriginal($field);

                if ($tenant->wasChanged($field) && is_string($old) && $tenant->ownsAppAsset($old)) {
                    DB::afterCommit(function () use ($old): void {
                        $inUse = self::query()
                            ->where(fn ($query) => $query->where('app_icon', $old)->orWhere('app_splash', $old))
                            ->exists();

                        if (! $inUse) {
                            Storage::disk(StoredImage::DISK)->delete($old);
                        }
                    });
                }
            }

            if ($tenant->wasChanged('shopify_connected_at') && $tenant->shopify_connected_at !== null && ! ClientLanguages::hasStored($tenant)) {
                SyncClientLanguages::dispatch($tenant->id)->afterCommit();
            }
        });

        // Card 5.1: a deleted client's app icon and splash go with it.
        static::deleted(function (Tenant $tenant): void {
            DB::afterCommit(fn () => Storage::disk(StoredImage::DISK)->deleteDirectory($tenant->appAssetsFolder()));
        });

        // Card 10.6: and its message attachments (the rows go with the client's foreign keys).
        static::deleted(function (Tenant $tenant): void {
            DB::afterCommit(fn () => Storage::disk(MessageAttachments::DISK)->deleteDirectory(MessageAttachments::DIRECTORY.'/'.$tenant->id));
        });
    }

    /**
     * The client's time zone (a PHP identifier such as "Europe/London"). The portal shows and
     * edits schedules in it; they are stored in UTC.
     */
    public function timezoneName(): string
    {
        return $this->validTimezone() ?? self::DEFAULT_TIMEZONE;
    }

    /** The stored time zone when it is a valid identifier. */
    public function validTimezone(): ?string
    {
        $timezone = $this->timezone;

        return is_string($timezone) && in_array($timezone, \DateTimeZone::listIdentifiers(), true) ? $timezone : null;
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

    /** Card 5.1: the public-disk folder the client's app icon and splash are uploaded to. */
    public function appAssetsFolder(): string
    {
        return self::APP_ASSETS_DIRECTORY.'/'.$this->id;
    }

    /** Whether the path is a file in this client's own app-assets folder (so it may be deleted). */
    public function ownsAppAsset(string $path): bool
    {
        $prefix = $this->appAssetsFolder().'/';

        return $this->id !== null && str_starts_with($path, $prefix) && strlen($path) > strlen($prefix)
            && array_intersect(explode('/', $path), ['', '.', '..']) === [];
    }

    /**
     * Card 5.3: the app's overall status, "Setting up" when unknown. Card 10.4: worked out from both
     * platforms (AppStatus::overall()) and stored by AppStatusChanger whenever a platform moves.
     */
    public function appStatus(): AppStatus
    {
        return $this->app_status instanceof AppStatus ? $this->app_status : AppStatus::DEFAULT;
    }

    /**
     * Card 10.4: at least one platform is in its store. Rules that protect a live app (the client
     * can't reset their store) use this, not the overall status, which is Live only when both are.
     */
    public function hasLivePlatform(): bool
    {
        foreach ($this->platforms() as $row) {
            if ($row->status === AppStatus::Live) {
                return true;
            }
        }

        return false;
    }

    /**
     * Card 10.4: the client is on its first setup: every platform at Setting up and not submitted
     * since the store was last reset (a reset starts the client again; its earlier submissions stay
     * as history). Only then do Setup's steps wait for each other and the portal lock (SetupLock); a
     * platform sent back to Setting up later doesn't lock it again.
     */
    public function inFirstSetup(): bool
    {
        return $this->platformsSettingUp() === array_values(AppPlatform::cases()) && ! $this->submittedSinceReset();
    }

    /**
     * The client pressed "Submit my app" since the store was last reset (or ever, without a reset):
     * the current run has been sent to YottoCode. Card 10.12 closes Setup from here on (SetupEditing).
     */
    public function submittedSinceReset(): bool
    {
        $resetAt = AppStatusEvent::where('tenant_id', $this->id)->where('kind', AppStatusEvent::KIND_RESET)->max('created_at');

        return AppSubmission::where('tenant_id', $this->id)
            ->when($resetAt !== null, fn ($query) => $query->where('submitted_at', '>', $resetAt))
            ->exists();
    }

    /**
     * Card 10.4: the platforms at Setting up, which "Submit my app" sends to YottoCode.
     *
     * @return list<AppPlatform>
     */
    public function platformsSettingUp(): array
    {
        $platforms = [];

        foreach ($this->platforms() as $row) {
            if ($row->status === AppStatus::SettingUp) {
                $platforms[] = $row->platform;
            }
        }

        return $platforms;
    }

    /** Card 10.4: each platform's status row. */
    public function platformStatuses(): HasMany
    {
        return $this->hasMany(AppPlatformStatus::class);
    }

    /**
     * Card 10.4: every platform's status, in platform order. A platform without a row yet stands
     * where the client's overall status does (a new client: Setting up).
     *
     * @return array<string, AppPlatformStatus> platform value => status
     */
    public function platforms(): array
    {
        $rows = AppPlatformStatus::where('tenant_id', $this->id)->get()->keyBy(fn (AppPlatformStatus $row): string => $row->platform->value);
        $platforms = [];

        foreach (AppPlatform::cases() as $platform) {
            $platforms[$platform->value] = $rows->get($platform->value) ?? (new AppPlatformStatus)->forceFill([
                'tenant_id' => $this->id,
                'platform' => $platform,
                'status' => $this->appStatus(),
                'reason' => $this->appStatus()->needsReason() ? $this->app_status_reason : null,
                'changed_at' => $this->app_status_changed_at,
            ]);
        }

        return $platforms;
    }

    /**
     * Card 6.6: a store reset was asked for and hasn't run yet. A request older than
     * ClientStoreReset::PENDING_MINUTES is treated as lost, so the client is never stuck.
     */
    public function storeResetPending(): bool
    {
        return $this->store_reset_requested_at !== null
            && $this->store_reset_requested_at->gt(now()->subMinutes(ClientStoreReset::PENDING_MINUTES));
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

    /**
     * Card 9.1: a store has been connected (its address and admin access are stored), whether or not
     * it still answers. The store checks (sign-in, countries) run only for these clients.
     */
    public function hasConnectedStore(): bool
    {
        return filled($this->shopify_shop_domain) && filled($this->shopify_admin_token);
    }

    /** Clients with a connected store, as hasConnectedStore(). */
    public function scopeWithConnectedStore(Builder $query): void
    {
        $query->whereNotNull('shopify_shop_domain')->where('shopify_shop_domain', '!=', '')
            ->whereNotNull('shopify_admin_token');
    }

    /**
     * Card 6.3: from what is stored, no call to Shopify. A store without an admin or Storefront
     * token, or whose expiring admin token ran out with no refresh token, needs reconnecting.
     */
    public function shopifyConnectionState(): ShopifyConnectionState
    {
        if (blank($this->shopify_shop_domain)) {
            return ShopifyConnectionState::NotConnected;
        }

        $expired = $this->shopify_admin_token_expires_at !== null
            && $this->shopify_admin_token_expires_at->isPast()
            && blank($this->shopify_admin_refresh_token);

        if (blank($this->shopify_admin_token) || blank($this->shopify_storefront_token) || $expired) {
            return ShopifyConnectionState::NeedsReconnect;
        }

        return ShopifyConnectionState::Connected;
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

    public function subscriptions()
    {
        return $this->hasMany(Subscription::class);
    }

    public function addonPurchases()
    {
        return $this->hasMany(AddonPurchase::class);
    }

    /**
     * Card 6.8: signed up through /subscriptions (staff-created clients have no subscription).
     */
    public function signedUp(): bool
    {
        return $this->subscriptions()->exists();
    }

    /** Signed up, but Stripe never confirmed a payment: waiting for it, or abandoned. */
    public function neverPaid(): bool
    {
        return $this->signedUp() && ! $this->subscriptions()->whereNotNull('activated_at')->exists();
    }

    /**
     * Card 6.8: may use onboarding. Staff-created clients always; signed-up clients only while
     * a subscription is active (not waiting for payment, past due or cancelled).
     */
    public function mayOnboard(): bool
    {
        return ! $this->signedUp() || $this->subscriptions()->where('status', 'active')->exists();
    }

    /**
     * Card 6.9: when a past-due client's app stops, `yottocode.billing_grace_days` after the first
     * failed renewal. Null when not past due (or past due with no recorded start: no grace).
     */
    public function billingGraceEndsAt(): ?Carbon
    {
        if ($this->status !== 'past_due' || $this->past_due_since === null) {
            return null;
        }

        return self::billingGraceEnd($this->past_due_since);
    }

    public static function billingGraceEnd(Carbon $pastDueSince): Carbon
    {
        return $pastDueSince->copy()->addDays(max(0, (int) config('yottocode.billing_grace_days')));
    }

    /** Card 6.9: the mobile API serves the client: active, or past due within the grace period. */
    public function servesApp(): bool
    {
        if ($this->status === 'active') {
            return true;
        }

        $graceEndsAt = $this->billingGraceEndsAt();

        return $graceEndsAt !== null && now()->lt($graceEndsAt);
    }

    /** The client's owners: who the subscription emails go to. */
    public function owners()
    {
        return $this->users()->whereHas('roles', fn ($query) => $query->where('name', 'owner'));
    }
}
