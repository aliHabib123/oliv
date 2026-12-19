<?php

namespace App\Filament\Schemas;

use App\Enums\AppStatus;
use App\Models\AppSubmission;
use App\Models\Tenant;
use Closure;
use Filament\Schemas\Components\View;

/**
 * Card 10.3: on pages whose changes go into the app build (app name, icon and splash on Branding,
 * Firebase, sign-in), once the app has been submitted (applies()): changes there reach shoppers
 * only with the next app version.
 */
final class NewBuildNotice
{
    public const TEXT = 'Changes here need a new app version. They reach your shoppers after the next update.';

    public const STAFF_TEXT = 'This client\'s app has been submitted for building. Changes here need a new app version: they reach shoppers after the next update.';

    /**
     * @param  Closure(): ?Tenant  $tenant  closures get Filament's usual injections ($record)
     */
    public static function make(Closure $tenant, string $key = 'new-build-notice', bool $staff = false): View
    {
        return View::make('filament.partials.new-build-notice')
            ->key($key)
            ->viewData(['text' => $staff ? self::STAFF_TEXT : self::TEXT])
            ->visible(function (View $component) use ($tenant): bool {
                $tenant = $component->evaluate($tenant);

                return $tenant instanceof Tenant && self::applies($tenant);
            })
            ->columnSpanFull();
    }

    /**
     * The client has submitted their app (now or before), or a platform is past it (in review by
     * YottoCode, building, testing, in the store or live; card 10.4). "Needs your action" alone
     * (staff may ask for something before any submission) is not enough.
     */
    public static function applies(Tenant $tenant): bool
    {
        foreach ($tenant->platforms() as $row) {
            if (! in_array($row->status, [AppStatus::SettingUp, AppStatus::Submitted, AppStatus::NeedsAction], true)) {
                return true;
            }
        }

        return AppSubmission::where('tenant_id', $tenant->id)->exists();
    }
}
