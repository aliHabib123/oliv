<?php

namespace App\Filament\Navigation;

use App\Filament\Pages\Setup;
use App\Services\Setup\SetupLock;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Navigation\NavigationManager;

/**
 * Card 8.2: while a client's setup is locked (SetupLock), every sidebar item except the ones that
 * stay open is shown disabled, with a lock and the tooltip "Finish setup first". Its link goes to
 * Setup, which is also where the server sends a direct visit (RequireSetupFirst).
 */
class SetupLockedNavigation extends NavigationManager
{
    /**
     * @return array<NavigationGroup>
     */
    public function get(): array
    {
        $groups = parent::get();

        if (! SetupLock::isLocked()) {
            return $groups;
        }

        foreach ($groups as $group) {
            foreach ($group->getItems() as $item) {
                $this->lock($item);

                foreach ($item->getChildItems() as $child) {
                    $this->lock($child);
                }
            }
        }

        return $groups;
    }

    private function lock(NavigationItem $item): void
    {
        if (SetupLock::opensWhileLocked($item->getUrl())) {
            return;
        }

        $item
            ->url(Setup::getUrl())
            ->icon('heroicon-o-lock-closed')
            ->extraAttributes([
                'data-setup-locked' => 'true',
                'aria-disabled' => 'true',
                'title' => SetupLock::MESSAGE,
            ], merge: true);
    }
}
