<?php

namespace Tests\Support;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Models\Tenant;
use App\Services\AppStatusChanger;

/**
 * Card 10.4: a platform goes to the store (Submitted to the store, In store review, Live) only after
 * the client approved its latest test version. Tests that need an app in the store go through that.
 */
trait MovesAppToStore
{
    /**
     * @param  list<AppPlatform>|null  $platforms  null: both
     */
    protected function moveToStore(Tenant $tenant, AppStatus $status, ?array $platforms = null, ?string $reason = null): void
    {
        $changer = app(AppStatusChanger::class);
        $platforms ??= AppPlatform::cases();

        $changer->change($tenant, AppStatus::TestReady, platforms: $platforms, testLink: 'https://testflight.apple.com/join/test');
        $changer->change($tenant, AppStatus::Approved, platforms: $platforms);
        $changer->change($tenant, $status, $reason, platforms: $platforms);
    }
}
