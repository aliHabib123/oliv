<?php

namespace App\Filament\Widgets\Concerns;

/**
 * Overview widgets hold one client's numbers (or every client's, for staff): check canView()
 * on every Livewire request, not only when the dashboard decides what to render.
 */
trait ChecksWidgetAccess
{
    public function bootChecksWidgetAccess(): void
    {
        abort_unless(static::canView(), 403);
    }
}
