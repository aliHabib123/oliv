<?php

namespace App\Services\Setup;

use App\Filament\Pages\Messages;
use App\Models\SetupReopening;

/**
 * Card 10.12: whether the client may change one Setup step now, and why not (SetupEditing). Read
 * by the Setup page, the pages behind each step (banner, read-only form, refused saves) and the
 * routes outside the panel.
 */
final class SetupStepAccess
{
    public function __construct(
        public readonly string $step,
        public readonly bool $open,
        /** SetupEditing::CLOSED_SUBMITTED or CLOSED_LIVE while closed; null while open. */
        public readonly ?string $closedBecause = null,
        /** The open reopening that lets the client change this step, if any. */
        public readonly ?SetupReopening $reopening = null,
    ) {}

    public function closed(): bool
    {
        return ! $this->open;
    }

    public function reopened(): bool
    {
        return $this->open && $this->reopening !== null;
    }

    /** The step's badge on Setup while closed or reopened. */
    public function label(): ?string
    {
        return match (true) {
            $this->reopened() => 'Reopened by YottoCode',
            $this->closedBecause === SetupEditing::CLOSED_LIVE => 'Locked after your app went live',
            $this->closed() => 'Sent to YottoCode',
            default => null,
        };
    }

    /** What the client reads on Setup and on the step's page while closed or reopened. */
    public function message(): ?string
    {
        return match (true) {
            $this->reopened() => 'Reopened by YottoCode: '.$this->reopening->reason,
            $this->closedBecause === SetupEditing::CLOSED_LIVE => 'Your app is live with these settings, so they can\'t be changed here. Need a change? Ask us and we\'ll open it for you.',
            $this->closed() => 'You sent your app to YottoCode, so this can\'t be changed while we build it. Need a change? Ask us and we\'ll open it for you.',
            default => null,
        };
    }

    /** The message to YottoCode that "Ask for a change" opens, with the step named. */
    public function askUrl(): string
    {
        return Messages::getUrl(['change' => $this->step]);
    }

    /** The line "Ask for a change" puts in the message box. */
    public static function askLine(string $step): string
    {
        return 'I\'d like to change "'.SetupChecklist::title($step).'" in Setup: ';
    }
}
