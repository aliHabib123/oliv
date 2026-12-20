<?php

namespace App\Services\Setup;

use RuntimeException;

/** Card 10.12: a change to a Setup step the client may not change now (SetupEditing::guard()). */
class SetupStepClosed extends RuntimeException
{
    public function __construct(public readonly SetupStepAccess $access)
    {
        parent::__construct(self::text($access));
    }

    public const TITLE = 'Not saved';

    private static function text(SetupStepAccess $access): string
    {
        return $access->closedBecause === SetupEditing::CLOSED_LIVE
            ? '"'.SetupChecklist::title($access->step).'" is locked after your app went live. Ask us in Messages if you need a change.'
            : '"'.SetupChecklist::title($access->step).'" was sent to YottoCode with your app. Ask us in Messages if you need a change.';
    }
}
