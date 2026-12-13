<?php

namespace App\Filament\Pages;

use App\Filament\Navigation\NavigationGroups;
use BackedEnum;
use Filament\Pages\Page;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\File;

class ApsLogs extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static string|\UnitEnum|null $navigationGroup = NavigationGroups::SYSTEM;

    protected static ?string $navigationLabel = 'APS logs';

    protected static ?int $navigationSort = 99;

    protected static ?string $title = 'Amazon Payment Services Logs';

    protected string $view = 'filament.pages.aps-logs';

    public string $logContent = '';

    public int $lines = 100;

    public function mount(): void
    {
        $this->loadLogs();
    }

    public static function canAccess(): bool
    {
        /** @var Authenticatable|null $user */
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        // Staff only: aps.log is one file for every client (card 2.3 moved it out of client sidebars).
        if (method_exists($user, 'hasRole')) {
            return $user->hasRole('super_admin');
        }

        return false;
    }

    public function loadLogs(): void
    {
        $logPath = storage_path('logs/aps.log');

        if (! File::exists($logPath)) {
            $this->logContent = 'No APS logs found yet.';

            return;
        }

        $content = File::get($logPath);
        $allLines = explode("\n", $content);
        $lastLines = array_slice($allLines, -$this->lines);
        $this->logContent = implode("\n", array_reverse($lastLines));
    }

    public function refresh(): void
    {
        $this->loadLogs();
    }

    public function clearLogs(): void
    {
        $logPath = storage_path('logs/aps.log');

        if (File::exists($logPath)) {
            File::put($logPath, '');
        }

        $this->logContent = 'Logs cleared.';
    }
}
