<?php

namespace App\Services\Setup;

use App\Enums\HomeLayoutMode;
use App\Enums\StoreAccount;
use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\PaymentGateway;
use App\Models\SignInSettings;
use App\Models\Tenant;
use App\Rules\AppImage;
use App\Services\Apps\SetupProgress;
use App\Services\Home\HomeLayoutChoice;
use App\Services\Home\HomeLayoutSwitch;
use App\Services\Home\TopLevelTabs;
use App\Services\SignIn\OwnSignIn;
use Illuminate\Support\Arr;

/**
 * The client's Setup list (card 8.2): every step from a new account to an app we can publish, in
 * the order it must be done, and the one place that says what "done" means for each step.
 *
 * Critical steps come first and are done one after the other: while the app is Setting up, a
 * critical step stays locked until the ones before it are done, and until all of them are done
 * the rest of the portal waits (SetupLock). Once the app has moved on, nothing locks again. The before-publish steps open once the critical ones are done and can be
 * done in any order. When every step is done the app is ready to publish (readyToPublish()): the
 * client can press "Submit my app" (AppSubmitter, card 10.3).
 *
 * Card 10.10: staff can make before-publish steps optional for every client (SetupRules). An
 * optional step still shows, with its button, but is never the current step and is not counted in
 * progress, steps left or readiness; once done it shows as done.
 *
 * Read by the Setup page, the Overview's Setup progress, the staff Client form, the sign-in
 * redirect and the onboarding wizard's resume point (OnboardingLink::stepsDone()).
 */
class SetupChecklist
{
    /** Done in this order; each one locks the ones after it, and the rest of the portal, until done. */
    public const CRITICAL = ['shopify', 'template', 'branding', 'categories', 'store_details'];

    /**
     * Needed before we publish, in any order, once the critical steps are done. Staff can make any
     * of them optional (SetupRules).
     */
    public const BEFORE_PUBLISH = ['payments', 'firebase', 'app_stores', 'analytics', 'sign_in', 'home_screen'];

    public const STEPS = [...self::CRITICAL, ...self::BEFORE_PUBLISH];

    /**
     * Every step in order, with its words, status and where it stands in the order.
     *
     * @return list<array{key: string, number: int, critical: bool, optional: bool, title: string, what: string, why: string, minutes: int, status: SetupStatus, missing: ?string, locked: bool, current: bool}>
     */
    public function steps(Tenant $tenant): array
    {
        $statuses = $this->statuses($tenant);
        $criticalComplete = $this->allDone($statuses, self::CRITICAL);
        // Steps wait for the ones before them only on the first setup (card 10.4: every platform
        // Setting up, never submitted); after that a step that breaks later just needs attention.
        $inOrder = $tenant->inFirstSetup();
        $optionalSteps = app(SetupRules::class)->optional();

        $steps = [];
        $earlierCriticalOpen = false;
        $currentFound = false;

        foreach (self::STEPS as $index => $key) {
            [$status, $missing] = $statuses[$key];
            $critical = in_array($key, self::CRITICAL, true);
            $done = $status === SetupStatus::Done;
            $optional = in_array($key, $optionalSteps, true);

            // A done step is never locked: it shows as done whatever happened before it. A step
            // waiting for YottoCode is never the current one: the client has done their part; nor is
            // an optional one. An optional step still opens with the others (its page is behind the
            // Setup lock until the critical steps are done) but locks nothing itself.
            $locked = $inOrder && ! $done && ($critical ? $earlierCriticalOpen : ! $criticalComplete);
            $current = ! $done && ! $locked && ! $optional && ! $currentFound && ! in_array($status, [SetupStatus::Waiting, SetupStatus::NeedsFirebase], true);
            $currentFound = $currentFound || $current;

            if ($critical && ! $done) {
                $earlierCriticalOpen = true;
            }

            $steps[] = [
                'key' => $key,
                'number' => $index + 1,
                'critical' => $critical,
                'optional' => $optional,
                ...self::WORDS[$key],
                'status' => $status,
                'missing' => $done ? null : $missing,
                'locked' => $locked,
                'current' => $current,
            ];
        }

        return $steps;
    }

    /** A step's title as the client sees it ("Payments"). */
    public static function title(string $key): string
    {
        return self::WORDS[$key]['title'];
    }

    /** Whether every critical step is done: until then the client finishes Setup first. */
    public function criticalComplete(Tenant $tenant): bool
    {
        return $this->allDone($this->statuses($tenant), self::CRITICAL);
    }

    /** Every required step done (card 10.10: optional ones don't count): the app is ready to publish. */
    public function readyToPublish(Tenant $tenant): bool
    {
        return $this->allDone($this->statuses($tenant), $this->requiredSteps());
    }

    /**
     * Required steps done, of all required steps (card 10.10: optional ones don't count).
     *
     * @return array{done: int, total: int}
     */
    public function progress(Tenant $tenant): array
    {
        $statuses = array_intersect_key($this->statuses($tenant), array_flip($this->requiredSteps()));

        return [
            'done' => count(array_filter($statuses, fn (array $status): bool => $status[0] === SetupStatus::Done)),
            'total' => count($statuses),
        ];
    }

    /**
     * The same count as progress(), from a list steps() returned: required steps done, of all required steps.
     *
     * @param  list<array{optional: bool, status: SetupStatus}>  $steps
     * @return array{done: int, total: int}
     */
    public static function count(array $steps): array
    {
        $required = array_filter($steps, fn (array $step): bool => ! $step['optional']);

        return [
            'done' => count(array_filter($required, fn (array $step): bool => $step['status'] === SetupStatus::Done)),
            'total' => count($required),
        ];
    }

    /**
     * The titles of the required steps not done yet, in order (steps left; the Apps page's "Missing").
     *
     * @param  list<array{optional: bool, status: SetupStatus, title: string}>  $steps
     * @return list<string>
     */
    public static function left(array $steps): array
    {
        return array_values(array_map(
            fn (array $step): string => $step['title'],
            array_filter($steps, fn (array $step): bool => ! $step['optional'] && $step['status'] !== SetupStatus::Done),
        ));
    }

    /** @return list<string> every step but the ones staff made optional (SetupRules) */
    private function requiredSteps(): array
    {
        return array_values(array_diff(self::STEPS, app(SetupRules::class)->optional()));
    }

    // ---- Done rules shared with the onboarding wizard (OnboardingLink::stepsDone) ----

    /** Connect your store: the Shopify store and its admin access are saved. */
    public static function storeConnected(?string $shopDomain, bool $hasAdminToken): bool
    {
        return filled($shopDomain) && $hasAdminToken;
    }

    /** Industry and template: the client picked a template on the wizard's Template step (card 6.13). */
    public static function templateChosen(array $config): bool
    {
        return filled(Arr::get($config, 'onboarding.template.preset_id'));
    }

    /**
     * Top-level categories: at least one collection picked (cards 6.12, 6.16). The sign-up wizard resumes
     * after this step once it holds (OnboardingLink::stepsDone()). Card 8.7: the step also asks for the
     * Home layout, which needs nothing more here: every client has one, their own choice or their
     * industry's default (HomeLayoutMode::for(); themes.default_home_layout_mode is never empty).
     */
    public static function categoriesChosen(array $config): bool
    {
        return filled(Arr::get($config, 'categories.collection_ids'));
    }

    // ---- Statuses ----

    /** Client columns behind a Setup step: saving one of these forgets the client's statuses. */
    private const TENANT_FIELDS = [
        'name',
        'shopify_shop_domain',
        'shopify_admin_token',
        'app_icon',
        'app_splash',
        'firebase_service_account',
        'firebase_android_config',
        'firebase_ios_config',
        'firebase_invited_at',
        // Card 10.2: the store account invites (StoreAccount::columns()).
        'apple_invited_at',
        'apple_invite_accepted_at',
        'apple_invite_problem',
        'google_invited_at',
        'google_invite_accepted_at',
        'google_invite_problem',
    ];

    /**
     * Forget a client's statuses after every save that can change a step (the client, its app
     * settings, home screen tabs, payment providers and sign-in settings), so the rest of the
     * request reads the new answer. Registered once by AppServiceProvider.
     */
    public static function watch(): void
    {
        Tenant::saved(function (Tenant $tenant): void {
            if ($tenant->wasChanged(self::TENANT_FIELDS)) {
                self::forget($tenant->id);
            }
        });
        AppConfiguration::saved(fn (AppConfiguration $configuration) => self::forget($configuration->tenant_id));
        HomeTab::saved(fn (HomeTab $tab) => self::forget($tab->tenant_id));
        HomeTab::deleted(fn (HomeTab $tab) => self::forget($tab->tenant_id));
        PaymentGateway::saved(fn (PaymentGateway $gateway) => self::forget($gateway->tenant_id));
        PaymentGateway::deleted(fn (PaymentGateway $gateway) => self::forget($gateway->tenant_id));
        SignInSettings::saved(fn (SignInSettings $settings) => self::forget($settings->tenant_id));
    }

    /**
     * Forget the statuses worked out for a client in this request, after something a step reads
     * changed (watch() calls this on every save that can change a step).
     */
    public static function forget(int $tenantId): void
    {
        app(SetupStatusMemo::class)->forget($tenantId);
        // Card 10.5: the staff Apps page's cached progress.
        SetupProgress::forget($tenantId);
    }

    /**
     * Every step's status, worked out once per client per request (SetupStatusMemo): the lock, the
     * sidebar ring and the page all read the same answer.
     *
     * @return array<string, array{0: SetupStatus, 1: string}> step key => [status, what is still missing]
     */
    private function statuses(Tenant $tenant): array
    {
        return app(SetupStatusMemo::class)->remember($tenant->id, fn (): array => $this->computeStatuses($tenant));
    }

    /** @return array<string, array{0: SetupStatus, 1: string}> */
    private function computeStatuses(Tenant $tenant): array
    {
        $config = AppConfiguration::where('tenant_id', $tenant->id)->value('config');
        $config = is_string($config) ? json_decode($config, true) : $config;
        $config = is_array($config) ? $config : [];

        return [
            'shopify' => $this->shopify($tenant),
            'template' => [self::templateChosen($config) ? SetupStatus::Done : SetupStatus::ToDo, 'Pick the kind of store you run and a template.'],
            'branding' => $this->branding($tenant, $config),
            'categories' => [self::categoriesChosen($config) ? SetupStatus::Done : SetupStatus::ToDo, 'Pick at least one top-level category.'],
            'store_details' => $this->storeDetails($tenant, $config),
            'payments' => $this->payments($tenant),
            'firebase' => $this->firebase($tenant),
            'app_stores' => $this->appStores($tenant),
            'analytics' => $this->analytics($tenant),
            'sign_in' => $this->signIn($tenant),
            'home_screen' => $this->homeScreen($tenant),
        ];
    }

    /**
     * Card 8.8: the Home layout has published content, by the same rule that publishes a layout switch
     * (HomeLayoutSwitch::contentPublished()): one Home: the Home is published; a Home per top-level
     * category: every top-level category (TopLevelTabs, as the editor shows them) has a published tab.
     *
     * @return array{0: SetupStatus, 1: string}
     */
    private function homeScreen(Tenant $tenant): array
    {
        $mode = HomeLayoutMode::for($tenant, HomeLayoutChoice::theme($tenant));
        // The same top-level categories the editor shows (a collection removed from the store doesn't count).
        // Without calling the store: this runs after every save that can finish a step.
        $categories = $mode === HomeLayoutMode::PerCategory ? app(TopLevelTabs::class)->known($tenant) : [];
        $tabs = $categories !== [];

        return [
            app(HomeLayoutSwitch::class)->contentPublished($tenant, $mode, $categories) ? SetupStatus::Done : SetupStatus::ToDo,
            $tabs ? 'Publish the Home screen of each top-level category.' : 'Publish your Home screen.',
        ];
    }

    /** @return array{0: SetupStatus, 1: string} */
    private function shopify(Tenant $tenant): array
    {
        if (self::storeConnected($tenant->shopify_shop_domain, filled($tenant->shopify_admin_token))) {
            return [SetupStatus::Done, ''];
        }

        // The store was connected and its access is gone (removed in Shopify, or a reset).
        return filled($tenant->shopify_shop_domain)
            ? [SetupStatus::NeedsAttention, 'Your store is no longer connected. Connect it again.']
            : [SetupStatus::ToDo, 'Connect your Shopify store.'];
    }

    /**
     * Branding: app name, logo, both colours, and the app icon and splash screen. The icon and
     * splash files must pass the upload checks (card 6.1), not just be named.
     *
     * @return array{0: SetupStatus, 1: string}
     */
    private function branding(Tenant $tenant, array $config): array
    {
        $parts = [
            'app name' => self::filledText($config, 'basic.app_name'),
            'logo' => self::filledText($config, 'basic.logo'),
            'primary colour' => self::filledText($config, 'basic.primary_color'),
            'secondary colour' => self::filledText($config, 'basic.secondary_color'),
            'app icon' => AppImage::icon()->isValidStored($tenant, $tenant->app_icon),
            'splash screen' => AppImage::splash()->isValidStored($tenant, $tenant->app_splash),
        ];

        return self::partsStatus($parts, 'Add your app name, logo, colours, app icon and splash screen.');
    }

    /**
     * Store details: the store's name (the client's name), contact email and phone, and a privacy
     * policy link (cards 5.4, 6.2). Saving the wizard's Store info step without them leaves this
     * step needing attention.
     *
     * @return array{0: SetupStatus, 1: string}
     */
    private function storeDetails(Tenant $tenant, array $config): array
    {
        $parts = [
            'contact email' => self::filledText($config, 'contact.email'),
            'phone number' => self::filledText($config, 'contact.phone'),
            'privacy policy link' => self::filledText($config, 'static_pages.privacy_policy'),
        ];

        if (trim((string) $tenant->name) === '') {
            $parts = ['store name' => false, ...$parts];
        }

        [$status, $missing] = self::partsStatus($parts, 'Add your contact email, phone number and a link to your privacy policy.');

        // Passed the wizard's Store info step and left something out.
        if ($status === SetupStatus::ToDo && filled(Arr::get($config, 'onboarding.completed_at'))) {
            $status = SetupStatus::NeedsAttention;
        }

        return [$status, $missing];
    }

    /**
     * A payment provider switched on and passing Test connection with live keys (cards 5.4, 6.2).
     * A pass is cleared when Test Mode or the keys change, so a pass with Test Mode off was run
     * against the provider's live service.
     * Card 8.13 hook: paying through Shopify's own checkout will also complete this step.
     *
     * @return array{0: SetupStatus, 1: string}
     */
    private function payments(Tenant $tenant): array
    {
        $enabled = PaymentGateway::where('tenant_id', $tenant->id)->where('is_enabled', true);

        if ((clone $enabled)->where('is_test_mode', false)->whereNotNull('connection_tested_at')->exists()) {
            return [SetupStatus::Done, ''];
        }

        return $enabled->exists()
            ? [SetupStatus::NeedsAttention, 'Your payment provider hasn\'t passed "Test connection" with live keys yet. Turn Test Mode off and press "Test connection".']
            : [SetupStatus::ToDo, 'Add a payment provider\'s live keys, switch it on and press "Test connection".'];
    }

    /**
     * Push notifications: the client adds YottoCode to their Firebase project and says so ("I've
     * invited YottoCode", firebase_invited_at); staff then save its server key and the two app
     * files (card 3.20). Done only once staff have saved all three; until then, after the invite
     * (or once staff started), it waits for YottoCode and shows in the staff attention list.
     *
     * @return array{0: SetupStatus, 1: string}
     */
    private function firebase(Tenant $tenant): array
    {
        if (self::firebaseConnected($tenant)) {
            return [SetupStatus::Done, ''];
        }

        $started = $tenant->firebase_invited_at !== null
            || $tenant->hasFirebase()
            || filled($tenant->firebase_android_config)
            || filled($tenant->firebase_ios_config);

        return $started
            ? [SetupStatus::Waiting, 'Thanks. We\'re connecting your Firebase project to your app; this step ticks when we\'re done. Nothing to do unless we email you.']
            : [SetupStatus::ToDo, 'Add YottoCode to your Firebase project as the guide shows, then press "I\'ve invited YottoCode".'];
    }

    /**
     * Card 10.2: the client's Apple Developer and Google Play Console accounts, with YottoCode invited
     * to each. Done when staff accepted both invites; needs attention when staff sent one back (its
     * reason shows under the store); waiting for YottoCode once both are sent; to do otherwise.
     *
     * @return array{0: SetupStatus, 1: string}
     */
    private function appStores(Tenant $tenant): array
    {
        $statuses = array_map(fn (StoreAccount $store): SetupStatus => self::storeInvite($tenant, $store)['status'], StoreAccount::cases());

        return match (true) {
            $statuses === array_fill(0, count($statuses), SetupStatus::Done) => [SetupStatus::Done, ''],
            in_array(SetupStatus::NeedsAttention, $statuses, true) => [SetupStatus::NeedsAttention, 'We didn\'t receive an invite. Read our note under the store, send the invite again and press "I\'ve invited YottoCode".'],
            in_array(SetupStatus::ToDo, $statuses, true) => [SetupStatus::ToDo, 'Invite YottoCode to your Apple Developer and Google Play Console accounts as the guide shows, then press "I\'ve invited YottoCode" for each.'],
            default => [SetupStatus::Waiting, 'Thanks. We\'re accepting your invites; this step ticks when we\'re done. Nothing to do unless we email you.'],
        };
    }

    /**
     * Where the client's invite to one store account stands: accepted by staff (done), sent back by
     * staff with a reason (needs attention), sent and waiting for us to accept it, or not sent yet.
     *
     * @return array{status: SetupStatus, label: string, note: ?string}
     */
    public static function storeInvite(Tenant $tenant, StoreAccount $store): array
    {
        $problem = trim((string) $tenant->getAttribute($store->problemColumn()));

        return match (true) {
            $tenant->getAttribute($store->acceptedColumn()) !== null => ['status' => SetupStatus::Done, 'label' => 'Invite accepted', 'note' => null],
            $problem !== '' => ['status' => SetupStatus::NeedsAttention, 'label' => 'Invite not received', 'note' => $problem],
            $tenant->getAttribute($store->invitedColumn()) !== null => ['status' => SetupStatus::Waiting, 'label' => 'Waiting for YottoCode to accept', 'note' => null],
            default => ['status' => SetupStatus::ToDo, 'label' => 'To do', 'note' => null],
        };
    }

    /**
     * Card 8.11: analytics runs in the client's Firebase project, so it waits for the Firebase step.
     * Then it is done: on by default, and switching it off is a choice too.
     *
     * @return array{0: SetupStatus, 1: string}
     */
    private function analytics(Tenant $tenant): array
    {
        return self::firebaseConnected($tenant)
            ? [SetupStatus::Done, '']
            : [SetupStatus::NeedsFirebase, 'Analytics uses your Firebase project. This step is done once the Firebase step is; you can set it up already.'];
    }

    /**
     * Card 8.12: Sign-in options finished for the sign-in the store has: the store's own (its client id
     * saved), or ours (saved; Google with Apple and every id, or neither). Until the store has been
     * checked (on connect, nightly, or when the page opens) the step is to do.
     *
     * @return array{0: SetupStatus, 1: string}
     */
    private function signIn(Tenant $tenant): array
    {
        $settings = SignInSettings::where('tenant_id', $tenant->id)->first();

        return match ($settings?->path()) {
            null => [SetupStatus::ToDo, 'Open Sign-in options: we check how your store signs shoppers in.'],
            SignInSettings::PATH_STORE => filled($settings->store_client_id)
                ? [SetupStatus::Done, '']
                : [SetupStatus::ToDo, 'Add your store\'s Customer Account API client ID, as the guide shows.'],
            default => match (true) {
                $settings->saved_at === null => [SetupStatus::ToDo, 'Choose Google and Apple sign-in, or neither, and save.'],
                ($missing = OwnSignIn::missing($settings)) !== [] => [SetupStatus::NeedsAttention, 'Still missing: '.implode(', ', $missing).'.'],
                default => [SetupStatus::Done, ''],
            },
        };
    }

    /** Staff saved the Firebase server key and both app files: pushes can be sent and the app built. */
    public static function firebaseConnected(Tenant $tenant): bool
    {
        return $tenant->hasFirebase() && filled($tenant->firebase_android_config) && filled($tenant->firebase_ios_config);
    }

    /**
     * Done when every part is there; needs attention when some are; to do when none are.
     *
     * @param  array<string, bool>  $parts  plain name => present
     * @return array{0: SetupStatus, 1: string}
     */
    private static function partsStatus(array $parts, string $whenNone): array
    {
        $missing = array_keys(array_filter($parts, fn (bool $present): bool => ! $present));

        if ($missing === []) {
            return [SetupStatus::Done, ''];
        }

        if (count($missing) === count($parts)) {
            return [SetupStatus::ToDo, $whenNone];
        }

        return [SetupStatus::NeedsAttention, 'Still missing: '.implode(', ', $missing).'.'];
    }

    private static function filledText(array $config, string $path): bool
    {
        $value = Arr::get($config, $path);

        return is_string($value) && trim($value) !== '';
    }

    /**
     * @param  array<string, array{0: SetupStatus, 1: string}>  $statuses
     * @param  list<string>  $keys
     */
    private function allDone(array $statuses, array $keys): bool
    {
        foreach ($keys as $key) {
            if ($statuses[$key][0] !== SetupStatus::Done) {
                return false;
            }
        }

        return true;
    }

    /** What each step is, why it matters and about how long it takes, in the client's words. */
    private const WORDS = [
        'shopify' => [
            'title' => 'Connect your store',
            'what' => 'Link your Shopify store so your app shows your products, prices and stock.',
            'why' => 'Every other step uses your store\'s products and collections.',
            'minutes' => 2,
        ],
        'template' => [
            'title' => 'Industry and template',
            'what' => 'Pick the kind of store you run and a template for your Home screen.',
            'why' => 'Your industry sets your app\'s fonts and layout, and the template fills your Home screen so you never start from a blank page.',
            'minutes' => 3,
        ],
        'branding' => [
            'title' => 'Branding',
            'what' => 'Your app name, logo, colours, app icon and splash screen.',
            'why' => 'This is how shoppers recognise your app, in the stores and on their phone.',
            'minutes' => 10,
        ],
        'categories' => [
            'title' => 'Top-level categories',
            'what' => 'Pick and order the first groups shoppers browse from, then choose one Home screen for everyone or one for each.',
            'why' => 'They are how shoppers find their way around your app.',
            'minutes' => 3,
        ],
        'store_details' => [
            'title' => 'Store details',
            'what' => 'Your contact email, phone number and a link to your privacy policy.',
            'why' => 'Shoppers need a way to reach you, and Apple and Google require a privacy policy.',
            'minutes' => 5,
        ],
        'payments' => [
            'title' => 'Payments',
            'what' => 'Switch on your payment provider with its live keys and pass "Test connection".',
            'why' => 'So shoppers can pay in your app. We check the connection works before we publish.',
            'minutes' => 10,
        ],
        'firebase' => [
            'title' => 'Add YottoCode to your Firebase project',
            'what' => 'Create a Firebase project, or use one you have, add YottoCode to it as the guide shows, and tell us. We connect it to your app.',
            'why' => 'Firebase delivers your push notifications. We need it before we build your app.',
            'minutes' => 15,
        ],
        'app_stores' => [
            'title' => 'App store accounts',
            'what' => 'Open your Apple Developer and Google Play Console accounts in your business\'s name, invite YottoCode to each as the guide shows, and tell us.',
            'why' => 'Your app is published from your own accounts, under your business\'s name. We need access to build and publish it.',
            'minutes' => 20,
        ],
        'analytics' => [
            'title' => 'Analytics',
            'what' => 'Link your Firebase project to Google Analytics and choose whether your app collects analytics.',
            'why' => 'See what shoppers view, add to their bag and buy, in your own Google Analytics.',
            'minutes' => 5,
        ],
        'sign_in' => [
            'title' => 'Google and Apple sign-in',
            'what' => 'Choose how shoppers sign in: your store\'s own sign-in, or Google and Apple in your app.',
            'why' => 'Shoppers sign in in one tap. Apple requires Sign in with Apple when an app offers Google.',
            'minutes' => 15,
        ],
        'home_screen' => [
            'title' => 'Publish your Home screen',
            'what' => 'Check the Home screen your template started and publish it.',
            'why' => 'It is the first screen shoppers see when they open your app.',
            'minutes' => 10,
        ],
    ];
}
