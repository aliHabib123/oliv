<?php

namespace App\Services\Setup;

/** Card 8.2: where one step of the client's Setup list stands. */
enum SetupStatus: string
{
    case ToDo = 'to_do';
    case Done = 'done';
    /** Started but not finished, or finished and then broken (a disconnected store, a failed payment test). */
    case NeedsAttention = 'needs_attention';
    /** The client did their part; YottoCode staff finish it (Firebase: we save the key and app files). */
    case Waiting = 'waiting';
    /** Card 8.11: the step runs in the client's Firebase project, which isn't connected yet. */
    case NeedsFirebase = 'needs_firebase';

    public function label(): string
    {
        return match ($this) {
            self::ToDo => 'To do',
            self::Done => 'Done',
            self::NeedsAttention => 'Needs attention',
            self::Waiting => 'Waiting for YottoCode',
            self::NeedsFirebase => 'Needs your Firebase project',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::ToDo => 'gray',
            self::Done => 'success',
            self::NeedsAttention => 'warning',
            self::Waiting => 'info',
            self::NeedsFirebase => 'gray',
        };
    }
}
