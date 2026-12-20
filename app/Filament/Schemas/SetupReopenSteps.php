<?php

namespace App\Filament\Schemas;

use App\Filament\Resources\TenantResource;
use App\Models\SetupReopening;
use App\Models\Tenant;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupEditing;
use App\Support\ClientTime;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\View;

/**
 * Card 10.12, staff only: which Setup steps a client may change after submitting (SetupEditing).
 * The steps to tick on "Ask for information" and on "Needs your action", and on the Client form the
 * steps reopened now, the latest reopenings and "Close reopened steps".
 */
final class SetupReopenSteps
{
    /** The checkboxes on "Ask for information" and on "Change status" (Needs your action). */
    public static function field(): CheckboxList
    {
        return CheckboxList::make('reopen_steps')
            ->label('Setup steps the client may change (optional)')
            ->helperText('After the client submits, Setup is closed. Ticked steps open for this client only, with your text as the reason, until they answer or press "Send changes to YottoCode".')
            ->options(SetupEditing::reopenOptions())
            ->columns(2)
            ->bulkToggleable();
    }

    /** The Client form's list: steps reopened now, and the latest reopenings with how they closed. */
    public static function view(): View
    {
        return View::make('filament.partials.setup-reopenings')
            ->key('setup-reopenings')
            ->viewData(fn (Tenant $record): array => self::viewData($record))
            ->visible(fn (Tenant $record): bool => SetupReopening::where('tenant_id', $record->id)->exists());
    }

    /** "Close reopened steps": the client's open reopenings close (no bell; it was staff). */
    public static function closeAction(): Action
    {
        return Action::make('closeReopenedSteps')
            ->label('Close reopened steps')
            ->icon('heroicon-o-lock-closed')
            ->color('gray')
            ->visible(fn (Tenant $record): bool => TenantResource::isStaff() && SetupReopening::open()->where('tenant_id', $record->id)->exists())
            ->authorize(fn (): bool => TenantResource::isStaff())
            ->requiresConfirmation()
            ->modalHeading('Close the reopened Setup steps?')
            ->modalDescription('The client can no longer change them. Open requests stay open.')
            ->modalSubmitActionLabel('Close steps')
            ->action(function (Tenant $record): void {
                $closed = app(SetupEditing::class)->close($record, SetupReopening::CLOSED_STAFF, auth()->user());

                $closed === []
                    ? Notification::make()->info()->title('Nothing to close')->body('No steps are reopened any more.')->send()
                    : Notification::make()->success()->title('Reopened steps closed')->send();
            });
    }

    /** @return array{rows: list<array<string, mixed>>} */
    private static function viewData(Tenant $tenant): array
    {
        $timezone = $tenant->timezoneName();
        $titles = fn (?array $steps): string => implode(', ', array_map(fn (string $step): string => SetupChecklist::title($step), $steps ?? []));

        return ['rows' => SetupReopening::with(['opener', 'closer'])
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(fn (SetupReopening $reopening): array => [
                'open' => $reopening->isOpen(),
                'steps' => $titles($reopening->steps),
                'changed' => $reopening->changed_steps ? $titles($reopening->changed_steps) : null,
                'reason' => $reopening->reason,
                'request' => $reopening->client_request_id !== null,
                'opened' => ClientTime::format($reopening->created_at, $timezone).($reopening->opener ? ' by '.$reopening->opener->name : ''),
                'closed' => $reopening->closed_at
                    ? ClientTime::format($reopening->closed_at, $timezone).' · '.self::closedWords($reopening->closed_reason).($reopening->closer ? ' ('.$reopening->closer->name.')' : '')
                    : null,
            ])
            ->all()];
    }

    public static function closedWords(?string $reason): string
    {
        return match ($reason) {
            SetupReopening::CLOSED_ANSWERED => 'client answered the request',
            SetupReopening::CLOSED_CANCELLED => 'request closed by staff',
            SetupReopening::CLOSED_SENT => 'client sent their changes',
            SetupReopening::CLOSED_STAFF => 'closed by staff',
            SetupReopening::CLOSED_SUBMITTED => 'client submitted their app',
            SetupReopening::CLOSED_RESET => 'store reset',
            default => 'closed',
        };
    }
}
