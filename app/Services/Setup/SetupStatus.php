<?php

namespace App\Services\Setup;

/** Card 8.2: where one step of the client's Setup list stands. */
enum SetupStatus: string
{
    case ToDo = 'to_do';
    case Done = 'done';
    /** Started but not finished, or finished and then broken (a disconnected store, a failed payment test). */
    case NeedsAttention = 'needs_attention';

    public function label(): string
    {
        return match ($this) {
            self::ToDo => 'To do',
            self::Done => 'Done',
            self::NeedsAttention => 'Needs attention',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::ToDo => 'gray',
            self::Done => 'success',
            self::NeedsAttention => 'warning',
        };
    }
}
