<?php

namespace App\Filament\Widgets;

use App\Enums\AppStatus;
use App\Filament\Guides\GuideLink;
use App\Filament\Pages\HomeScreen;
use App\Filament\Pages\Settings\Branding;
use App\Filament\Pages\Settings\StoreDetails;
use App\Filament\Resources\PaymentGatewayResource;
use App\Filament\Widgets\Concerns\ChecksWidgetAccess;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Models\Tenant;
use App\Services\PublishChecklist;
use App\Support\Onboarding\OnboardingLink;
use Filament\Widgets\Widget;

/**
 * Client Overview "Ready to publish" checklist (card 5.4), under "Your app": what is done and what
 * is missing before we build the app, each line linking to the page where the client fixes it (when
 * their role may open it). Shown to every client role until the app is Live. Staff see the same
 * lines on the Client form (AppStatusSettings).
 */
class ClientPublishChecklist extends Widget
{
    use ChecksWidgetAccess;

    protected static ?int $sort = 0;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.client-publish-checklist';

    public static function canView(): bool
    {
        return OverviewAccess::canSeeLiveContent() && OverviewAccess::tenant()->appStatus() !== AppStatus::Live;
    }

    /**
     * Where the signed-in client user fixes a line, or null when there is no page they may open
     * (the app icon and splash are added by staff).
     *
     * @return array{url: string, label: string}|null
     */
    public static function link(string $line, Tenant $tenant): ?array
    {
        $user = auth()->user();

        return match ($line) {
            // Onboarding's first step; once onboarding is complete only the owner may reconnect.
            'shopify' => ! OnboardingLink::isCompleted($tenant) || OnboardingLink::isOwner($user, $tenant)
                ? ['url' => OnboardingLink::start($tenant), 'label' => filled($tenant->shopify_admin_token) ? 'Reconnect Shopify' : 'Connect Shopify']
                : null,
            'payments' => PaymentGatewayResource::canViewAny() ? ['url' => PaymentGatewayResource::getUrl('index'), 'label' => 'Go to Payments'] : null,
            'home_screen' => HomeScreen::canAccess() ? ['url' => HomeScreen::getUrl(), 'label' => 'Go to Home screen'] : null,
            'branding' => Branding::canAccess() ? ['url' => Branding::getUrl(), 'label' => 'Go to Branding'] : null,
            'store_details' => StoreDetails::canAccess() ? ['url' => StoreDetails::getUrl(), 'label' => 'Go to Store details'] : null,
            default => null,
        };
    }

    protected function getViewData(): array
    {
        $tenant = OverviewAccess::tenant();
        $lines = array_map(
            fn (array $line): array => [...$line, 'link' => self::link($line['key'], $tenant), 'guide' => GuideLink::forChecklistLine($line['key'])],
            app(PublishChecklist::class)->lines($tenant),
        );

        return [
            'lines' => $lines,
            'done' => count(array_filter($lines, fn (array $line): bool => $line['done'])),
        ];
    }
}
