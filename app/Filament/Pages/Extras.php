<?php

namespace App\Filament\Pages;

use App\Filament\Navigation\NavigationGroups;
use App\Models\Addon;
use App\Models\Tenant;
use App\Services\Billing\ExtraNotBuyable;
use App\Services\Billing\ExtraPurchases;
use App\Services\Billing\StripeBilling;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Card 7.2: the client buys one-time extras (again, as often as needed; hours for hourly ones)
 * through Stripe Checkout, and sees what they bought. Replaces the dummy Add-ons page.
 * Owners and admins of a client may buy, as on the other billing-related client pages.
 */
class Extras extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-sparkles';

    protected static string|\UnitEnum|null $navigationGroup = NavigationGroups::SETTINGS;

    protected static ?string $navigationLabel = 'Extras';

    protected static ?int $navigationSort = 6;

    protected static ?string $title = 'Extras';

    protected static ?string $slug = 'extras';

    protected string $view = 'filament.pages.extras';

    /** @var array<int, int|string> addon id => hours, for hourly extras */
    public array $hours = [];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->tenant_id !== null && $user->hasAnyRole(['owner', 'admin']);
    }

    public function mount(ExtraPurchases $extras, StripeBilling $stripe): void
    {
        abort_unless(static::canAccess(), 403);

        foreach ($extras->offers($this->tenant()) as $offer) {
            if ($offer['addon']->isHourly()) {
                $this->hours[$offer['addon']->id] = 1;
            }
        }

        if (request()->boolean('cancelled')) {
            Notification::make()->info()->title('Payment cancelled. Nothing was charged.')->send();
        } elseif (is_string($sessionId = request()->query('session_id')) && $sessionId !== '') {
            $this->returnedFromStripe($sessionId, $extras, $stripe);
        }
    }

    public function buy(int $addonId, ExtraPurchases $extras): void
    {
        $addon = Addon::where('is_active', true)->find($addonId);

        if (! $addon) {
            Notification::make()->danger()->title('This extra is no longer available.')->send();

            return;
        }

        try {
            $this->redirect($extras->checkoutUrl($this->tenant(), Auth::user(), $addon, $this->hours[$addonId] ?? 1, static::getUrl()));
        } catch (ExtraNotBuyable $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        } catch (\Throwable $e) {
            Log::error('Extras: Stripe checkout session could not be created', ['tenant_id' => $this->tenant()->id, 'addon_id' => $addonId, 'error' => $e->getMessage()]);

            Notification::make()->danger()->title('We couldn\'t open the payment page. Please try again or contact us.')->send();
        }
    }

    protected function getViewData(): array
    {
        $extras = app(ExtraPurchases::class);
        $tenant = $this->tenant();

        return [
            'offers' => $extras->offers($tenant),
            'purchases' => $tenant->addonPurchases()->latest('paid_at')->latest('id')->limit(50)->get(),
            'tenant' => $tenant,
            'supportEmail' => (string) config('yottocode.support_email'),
        ];
    }

    /** Stripe's return: record the purchase now if the webhook hasn't (it's recorded once). */
    private function returnedFromStripe(string $sessionId, ExtraPurchases $extras, StripeBilling $stripe): void
    {
        try {
            $session = $stripe->checkoutSession($sessionId);
        } catch (\Throwable $e) {
            Log::warning('Extras: checkout session not found', ['error' => $e->getMessage()]);

            return;
        }

        if (! ExtraPurchases::isExtraPurchase($session) || (int) ($session->metadata->tenant_id ?? 0) !== $this->tenant()->id) {
            return;
        }

        if (! StripeBilling::isPaid($session)) {
            Notification::make()->warning()->title('Your payment isn\'t complete. Nothing was charged.')->send();

            return;
        }

        $extras->record($session);

        Notification::make()->success()->title('Thank you. Your payment is received, and we\'ll be in touch to get it done.')->send();
    }

    private function tenant(): Tenant
    {
        return Auth::user()->tenant;
    }
}
