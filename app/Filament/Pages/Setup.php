<?php

namespace App\Filament\Pages;

use App\Enums\AppStatus;
use App\Enums\StoreAccount;
use App\Filament\Concerns\SubmitsApp;
use App\Filament\Guides\Guide;
use App\Filament\Guides\GuideLink;
use App\Filament\Navigation\NavigationGroups;
use App\Filament\Pages\Settings\Analytics;
use App\Filament\Pages\Settings\Branding;
use App\Filament\Pages\Settings\SignInOptions;
use App\Filament\Pages\Settings\StoreDetails;
use App\Filament\Resources\PaymentGatewayResource;
use App\Filament\Resources\TenantResource;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Models\ClientRequest;
use App\Models\Tenant;
use App\Services\AppSubmitter;
use App\Services\Overview\StaffOverview;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupEditing;
use App\Services\Setup\SetupLock;
use App\Services\Setup\SetupRules;
use App\Services\Setup\SetupStatus;
use App\Services\Setup\SetupStepAccess;
use App\Services\Setup\SetupStepClosed;
use App\Services\StaffAlerts;
use App\Services\StoreListing\StoreListings;
use App\Support\ClientTime;
use App\Support\Onboarding\OnboardingLink;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Navigation\NavigationItem;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use UnitEnum;

/**
 * Setup (card 8.2): the client's numbered list from a new account to an app we can publish
 * (SetupChecklist), with one button per step. A client who hasn't done the critical steps lands
 * here after signing in (PortalLoginResponse). While the onboarding wizard is open its steps are
 * what the critical steps' buttons open, so the wizard links and emails keep working; afterwards
 * the buttons open the portal pages. Client users only, until the app is live.
 */
class Setup extends Page
{
    use SubmitsApp;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?string $navigationLabel = 'Setup';

    protected static ?string $title = 'Set up your app';

    protected static ?string $slug = 'setup';

    /** Card 10.12: first in the "Your app" group, above Progress and Store listing. */
    protected static string|UnitEnum|null $navigationGroup = NavigationGroups::YOUR_APP;

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.setup';

    /** A client user whose app isn't live yet: the Setup page, its sidebar item and its Overview progress. */
    public static function shownToClient(): bool
    {
        return OverviewAccess::canSeeLiveContent() && OverviewAccess::tenant()->appStatus() !== AppStatus::Live;
    }

    /** Staff open it too, to be sent to the Clients list (as on every client page); they never see it. */
    public static function canAccess(): bool
    {
        return NavigationGroups::isStaff() || self::shownToClient();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::shownToClient();
    }

    public function mount(): void
    {
        if (NavigationGroups::isStaff()) {
            $this->redirect(TenantResource::getUrl());
        }
    }

    public function getSubheading(): ?string
    {
        // Card 10.10: staff may have made some of the later steps optional.
        return app(SetupRules::class)->optional() === []
            ? 'Do these steps in order. The first five get your app ready to edit; the rest are needed before we publish it.'
            : 'Do these steps in order. The first five get your app ready to edit; the rest are needed before we publish it, unless marked Optional.';
    }

    /**
     * The button that opens a step for the signed-in user, or null when their role can't open it.
     *
     * A `wire` action is a button on this page (a Livewire method) instead of a link.
     *
     * @return array{url: ?string, label: string, external: bool, wire?: string}|null
     */
    public static function action(string $key, Tenant $tenant, SetupStatus $status): ?array
    {
        $user = auth()->user();
        // The wizard's steps are open until it is finished (and while the sign-up is paid for);
        // owners and admins use them, as they use the settings pages.
        $wizard = ! OnboardingLink::isCompleted($tenant) && $tenant->mayOnboard() && Branding::canAccess();
        $done = $status === SetupStatus::Done;
        $link = fn (string $url, string $label, bool $external = false): array => ['url' => $url, 'label' => $label, 'external' => $external];

        return match ($key) {
            // Once onboarding is finished only the owner may connect a different store.
            'shopify' => $wizard || OnboardingLink::isOwner($user, $tenant)
                ? $link(OnboardingLink::start($tenant), $status === SetupStatus::ToDo ? 'Connect your store' : 'Reconnect your store')
                : null,
            'template' => match (true) {
                $wizard => $link(OnboardingLink::to('onboarding.template.show', $tenant), $done ? 'Change template' : 'Choose a template'),
                // Branding's "Industry and template" picker saves the template as sign-up does.
                Branding::canAccess() => $link(Branding::getUrl(), $done ? 'Change template' : 'Choose a template'),
                default => null,
            },
            // The wizard's Branding step has every part (name, logo, colours, icon, splash, card 8.2).
            'branding' => match (true) {
                $wizard && ! $done => $link(OnboardingLink::to('onboarding.branding.show', $tenant), $status === SetupStatus::NeedsAttention ? 'Finish branding' : 'Add your branding'),
                Branding::canAccess() => $link(Branding::getUrl(), $done ? 'Edit branding' : ($status === SetupStatus::NeedsAttention ? 'Finish branding' : 'Add your branding')),
                default => null,
            },
            'categories' => match (true) {
                $wizard => $link(OnboardingLink::to('onboarding.categories.show', $tenant), $done ? 'Change categories' : 'Choose categories'),
                StoreDetails::canAccess() => $link(StoreDetails::getUrl(), $done ? 'Change categories' : 'Choose categories'),
                default => null,
            },
            'store_details' => match (true) {
                $wizard => $link(OnboardingLink::to('onboarding.store-info.show', $tenant), $done ? 'Edit store details' : 'Add store details'),
                StoreDetails::canAccess() => $link(StoreDetails::getUrl(), $done ? 'Edit store details' : 'Add store details'),
                default => null,
            },
            'payments' => PaymentGatewayResource::canViewAny()
                ? $link(PaymentGatewayResource::getUrl('index'), $done ? 'View payments' : 'Set up payments')
                : null,
            // The client's part is the invite; staff save the key and files, which ticks the step.
            'firebase' => match (true) {
                ! Guide::Firebase->canRead() => null,
                $status === SetupStatus::ToDo => ['url' => null, 'label' => 'I\'ve invited YottoCode', 'external' => false, 'wire' => 'markFirebaseInvited'],
                default => $link(Guide::Firebase->url(), 'Open the guide', true),
            },
            // Card 10.2: each store has its own "I've invited YottoCode" button (stores()); this is the guide.
            'app_stores' => Guide::DeveloperAccounts->canRead()
                ? $link(Guide::DeveloperAccounts->url(), 'Open the guide', true)
                : null,
            'analytics' => Analytics::canAccess()
                ? $link(Analytics::getUrl(), $done ? 'Edit analytics' : 'Set up analytics')
                : null,
            'sign_in' => SignInOptions::canAccess()
                ? $link(SignInOptions::getUrl(), $done ? 'Edit sign-in options' : 'Set up sign-in')
                : null,
            'home_screen' => HomeScreen::canAccess()
                ? $link(HomeScreen::getUrl(), $done ? 'Edit Home screen' : 'Open Home screen')
                : null,
            default => null,
        };
    }

    /**
     * Every step with its button (none while locked) and its guide, for the signed-in client user.
     *
     * @return list<array<string, mixed>>
     */
    public static function stepsFor(Tenant $tenant): array
    {
        $editing = app(SetupEditing::class);

        return array_map(fn (array $step): array => [
            ...$step,
            // Card 10.12: closed after submitting ("Sent to YottoCode"), or reopened by YottoCode.
            'access' => $access = $editing->access($tenant, $step['key']),
            'action' => $step['locked'] || ! self::opens($access, $step) ? null : self::action($step['key'], $tenant, $step['status']),
            // Guides can be read ahead, even for a locked step. Firebase's guide sits next to its
            // "I've invited YottoCode" button (later its button is the guide).
            'guide' => $step['key'] === 'firebase'
                ? ($step['status'] === SetupStatus::ToDo && Guide::Firebase->canRead() ? ['url' => Guide::Firebase->url(), 'label' => 'Guide'] : null)
                : GuideLink::forChecklistLine($step['key']),
            ...($step['key'] === 'app_stores' ? ['stores' => self::stores($tenant, ! $step['locked'] && $access->open)] : []),
        ], app(SetupChecklist::class)->steps($tenant));
    }

    /**
     * Card 10.12: whether a step's button shows: while it is open, and for a closed store step only
     * to fix a broken connection (the same store; ShopifyConnectFlow refuses another).
     *
     * @param  array{key: string, status: SetupStatus}  $step
     */
    public static function opens(SetupStepAccess $access, array $step): bool
    {
        return $access->open || ($step['key'] === 'shopify' && $step['status'] === SetupStatus::NeedsAttention);
    }

    /**
     * Card 10.2: the App store accounts step's two stores, each with its own status, staff's note when
     * they sent the invite back, and (when $buttons) an "I've invited YottoCode" button while it is
     * the client's turn. The staff Client form shows the same list without buttons.
     *
     * @return list<array{key: string, name: string, status: SetupStatus, label: string, note: ?string, wire: ?string, guide: ?string}>
     */
    public static function stores(Tenant $tenant, bool $buttons): array
    {
        $guide = Guide::DeveloperAccounts->canRead();

        return array_map(function (StoreAccount $store) use ($tenant, $buttons, $guide): array {
            $invite = SetupChecklist::storeInvite($tenant, $store);
            $yourTurn = in_array($invite['status'], [SetupStatus::ToDo, SetupStatus::NeedsAttention], true);

            return [
                'key' => $store->value,
                'name' => $store->label(),
                ...$invite,
                'wire' => $buttons && $guide && $yourTurn ? "markStoreInvited('{$store->value}')" : null,
                'guide' => $guide ? Guide::DeveloperAccounts->url($store->guideSection()) : null,
            ];
        }, StoreAccount::cases());
    }

    /**
     * "I've invited YottoCode" for one store account (card 10.2): recorded with the date, and any note
     * staff left when they sent it back is cleared. Staff get a bell notification and accept it on
     * the client.
     */
    public function markStoreInvited(string $store): void
    {
        abort_unless(self::shownToClient() && Guide::DeveloperAccounts->canRead(), 403);
        $store = StoreAccount::tryFrom($store) ?? abort(404);

        $tenant = OverviewAccess::tenant();
        $step = collect(app(SetupChecklist::class)->steps($tenant))->firstWhere('key', 'app_stores');

        // The button only shows on an open step while it is the client's turn; anything else is a stale page.
        if ($step['locked'] || $this->refuseClosed($tenant, 'app_stores') || ! in_array(SetupChecklist::storeInvite($tenant, $store)['status'], [SetupStatus::ToDo, SetupStatus::NeedsAttention], true)) {
            return;
        }

        // One write wins when the button is pressed twice at once; only that one tells staff. Card
        // 10.12: checked again with the write, so staff closing the step meanwhile wins.
        $changed = $this->savingStep($tenant, 'app_stores', fn (): int => Tenant::whereKey($tenant->id)
            ->whereNull($store->invitedColumn())
            ->whereNull($store->acceptedColumn())
            ->update([$store->invitedColumn() => now(), $store->problemColumn() => null]));

        if ($changed === 0) {
            return;
        }

        SetupChecklist::forget($tenant->id);
        StaffOverview::forget();
        app(StaffAlerts::class)->clientInvitedToStoreAccount($tenant, $store);

        Notification::make()
            ->title('Thanks, we\'ll take it from here')
            ->body('We accept your '.$store->label().' invite and tick it off here when it\'s done.')
            ->success()
            ->send();
    }

    /** Card 10.12: a step sent to YottoCode is refused on the server, with a notice; true when refused. */
    /**
     * Card 10.12: the write, only while the step is open (SetupEditing::saving()); 0 rows when refused.
     *
     * @param  callable(): int  $write
     */
    private function savingStep(Tenant $tenant, string $step, callable $write): int
    {
        try {
            return app(SetupEditing::class)->saving(auth()->user(), $tenant, $step, $write);
        } catch (SetupStepClosed $e) {
            Notification::make()->danger()->title(SetupStepClosed::TITLE)->body($e->getMessage())->send();

            return 0;
        }
    }

    private function refuseClosed(Tenant $tenant, string $step): bool
    {
        try {
            app(SetupEditing::class)->guard(auth()->user(), $tenant, $step);
        } catch (SetupStepClosed $e) {
            Notification::make()->danger()->title(SetupStepClosed::TITLE)->body($e->getMessage())->send();

            return true;
        }

        return false;
    }

    /**
     * Card 10.12: "Send changes to YottoCode", while YottoCode has reopened steps: they close again
     * and staff get a bell listing what changed. The owner and admins send them, as they submit.
     */
    public function sendChangesAction(): Action
    {
        return Action::make('sendChanges')
            ->label('Send changes to YottoCode')
            ->icon('heroicon-m-paper-airplane')
            ->visible(fn (): bool => self::shownToClient() && AppSubmitter::maySubmit(auth()->user(), OverviewAccess::tenant())
                && app(SetupEditing::class)->openReopenings(OverviewAccess::tenant())->isNotEmpty())
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-paper-airplane')
            ->modalHeading('Send your changes to YottoCode?')
            ->modalDescription('The reopened steps close again and we take it from here. We email you as your app moves on.')
            ->modalSubmitActionLabel('Send changes')
            ->action(function (): void {
                try {
                    app(SetupEditing::class)->sendChanges(OverviewAccess::tenant(), auth()->user());
                } catch (InvalidArgumentException $e) {
                    Notification::make()->warning()->title('Nothing sent')->body($e->getMessage())->send();

                    return;
                }

                Notification::make()->success()->title('Changes sent')->body('Thanks. We take it from here.')->send();
            });
    }

    /**
     * "I've invited YottoCode": the client added us to their Firebase project. Recorded once (the
     * first date counts); staff get a bell notification and see the client in their attention list.
     */
    public function markFirebaseInvited(): void
    {
        abort_unless(self::shownToClient() && Guide::Firebase->canRead(), 403);

        $tenant = OverviewAccess::tenant();
        $step = collect(app(SetupChecklist::class)->steps($tenant))->firstWhere('key', 'firebase');

        // The button only shows on an open, to-do step; anything else is a stale page.
        if ($step['locked'] || $this->refuseClosed($tenant, 'firebase') || $step['status'] !== SetupStatus::ToDo) {
            return;
        }

        // One write wins when the button is pressed twice at once; only that one tells staff.
        $changed = $this->savingStep($tenant, 'firebase', fn (): int => Tenant::whereKey($tenant->id)->whereNull('firebase_invited_at')->update(['firebase_invited_at' => now()]));

        if ($changed === 0) {
            return;
        }

        SetupChecklist::forget($tenant->id);
        StaffOverview::forget();
        app(StaffAlerts::class)->clientInvitedToFirebase($tenant);

        Notification::make()
            ->title('Thanks, we\'ll take it from here')
            ->body('We connect your Firebase project to your app and tick this step when it\'s done.')
            ->success()
            ->send();
    }

    /**
     * The sidebar item carries a progress ring and "x/y" (card 8.2), until the app is live.
     *
     * @return array<NavigationItem>
     */
    public static function getNavigationItems(): array
    {
        $items = parent::getNavigationItems();

        if (! self::shownToClient()) {
            return $items;
        }

        $progress = app(SetupChecklist::class)->progress(OverviewAccess::tenant());

        $ring = new HtmlString(view('filament.partials.setup-ring', $progress)->render());

        return array_map(fn (NavigationItem $item): NavigationItem => $item
            ->icon($ring)
            ->activeIcon($ring)
            ->badge($progress['done'].'/'.$progress['total'], 'gray')
            ->badgeTooltip($progress['done'].' of '.$progress['total'].' setup steps done'), $items);
    }

    protected function getViewData(): array
    {
        if (NavigationGroups::isStaff()) {
            return ['steps' => [], 'done' => 0, 'total' => 0, 'criticalLeft' => 0, 'notices' => [], 'requests' => collect(), 'storeListing' => null, 'reopenings' => collect()];
        }

        $steps = self::stepsFor(OverviewAccess::tenant());

        return [
            'steps' => $steps,
            // Card 10.10: required steps only.
            ...SetupChecklist::count($steps),
            'criticalLeft' => count(array_filter($steps, fn (array $step): bool => $step['critical'] && $step['status'] !== SetupStatus::Done)),
            'notices' => PaymentGatewayResource::countryNotices(OverviewAccess::tenant()),
            // Card 10.6: staff's open requests, answered on Messages.
            'requests' => ClientRequest::open()->where('tenant_id', OverviewAccess::tenant()->id)->orderBy('id')->get(),
            'storeListing' => self::storeListing(OverviewAccess::tenant()),
            // Card 10.12: steps YottoCode reopened, with the reason; "Send changes to YottoCode" closes them.
            'reopenings' => app(SetupEditing::class)->openReopenings(OverviewAccess::tenant()),
        ];
    }

    /**
     * Card 10.9: the optional Store listing, shown under the steps with an "Optional" badge. It is not
     * a step: never counted in steps left or readiness and never in the way of "Submit my app". Like
     * the before-publish steps it opens once the first steps are done.
     *
     * @return array{updated: ?string, locked: bool, action: ?array{url: string, label: string}, guide: ?string}
     */
    public static function storeListing(Tenant $tenant): array
    {
        $listing = StoreListings::of($tenant);
        $locked = SetupLock::isLocked();

        return [
            'updated' => $listing?->updated_at ? ClientTime::format($listing->updated_at, $tenant->timezoneName()) : null,
            'locked' => $locked,
            'action' => ! $locked && StoreListings::mayEdit(auth()->user(), $tenant)
                ? ['url' => StoreListing::getUrl(), 'label' => $listing ? 'Edit store listing' : 'Open store listing']
                : null,
            'guide' => Guide::StoreListing->canRead() ? Guide::StoreListing->url() : null,
        ];
    }
}
