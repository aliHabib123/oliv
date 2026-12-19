<?php

namespace App\Services\Setup;

use Closure;
use Illuminate\Http\Request;
use WeakMap;

/**
 * Card 8.2: SetupChecklist's statuses, kept for one request. Bound scoped, so a queue worker
 * (which forgets scoped instances between jobs) and Octane start every job or request empty;
 * keyed by the request too, so each HTTP request (also in tests, where the container lives on)
 * works the list out afresh. Nothing outlives the request it was worked out for.
 */
class SetupStatusMemo
{
    /** @var WeakMap<Request, array<int, mixed>> */
    private WeakMap $byRequest;

    public function __construct()
    {
        $this->byRequest = new WeakMap;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $compute
     * @return T
     */
    public function remember(int $tenantId, Closure $compute): mixed
    {
        $request = request();
        $memo = $this->byRequest[$request] ?? [];

        if (! array_key_exists($tenantId, $memo)) {
            $memo[$tenantId] = $compute();
            $this->byRequest[$request] = $memo;
        }

        return $memo[$tenantId];
    }

    public function forget(int $tenantId): void
    {
        $request = request();

        if (isset($this->byRequest[$request])) {
            $memo = $this->byRequest[$request];
            unset($memo[$tenantId]);
            $this->byRequest[$request] = $memo;
        }
    }
}
