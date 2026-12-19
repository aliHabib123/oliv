<?php

namespace App\Http\Middleware;

use App\Filament\Pages\Setup;
use App\Services\Setup\SetupLock;
use Closure;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page as ResourcePage;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Card 8.2: a client whose critical setup steps aren't done is sent to Setup from every other
 * portal page, with a short notice. Livewire calls to a locked page are refused (they run this
 * middleware too, as persistent middleware). Staff are never held. See SetupLock.
 */
class RequireSetupFirst
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs(SetupLock::OPEN_ROUTES) || ! SetupLock::isLocked() || ! self::mayOpen($request)) {
            return $next($request);
        }

        // A Livewire call to a component on a locked page: no page to send back to.
        abort_if($request->hasHeader('X-Livewire'), 403, SetupLock::MESSAGE);

        Notification::make()
            ->title(SetupLock::MESSAGE)
            ->body('That page opens once the first steps below are done.')
            ->warning()
            ->send();

        return redirect()->to(Setup::getUrl());
    }

    /**
     * Only pages the client could open anyway wait for setup; anything else (a staff page) keeps
     * its own answer (403), so the lock never hides that a page doesn't exist for them.
     */
    private static function mayOpen(Request $request): bool
    {
        $page = $request->route()?->getActionName();

        if (! is_string($page) || ! class_exists($page) || ! method_exists($page, 'canAccess')) {
            return true;
        }

        // A resource's pages leave the resource check to mount(); ask the resource here.
        if (is_subclass_of($page, ResourcePage::class) && ! $page::getResource()::canAccess()) {
            return false;
        }

        return $page::canAccess();
    }
}
