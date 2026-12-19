<?php

namespace App\Services\Apps;

use App\Models\Tenant;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupStatus;

/**
 * Card 10.5: each client's Setup progress (SetupChecklist: steps done and what is missing) for the
 * staff Apps page. Working one out reads several tables and the icon files, so each client's answer
 * is cached and read for a whole page of clients with one cache read; SetupChecklist::forget() (on
 * every save a step reads) forgets it, and TTL is the safety net for what is not saved through a
 * model (a stored icon file that went missing).
 */
class SetupProgress
{
    public const TTL = 3600;

    public static function key(int $tenantId): string
    {
        return "setup-progress:{$tenantId}";
    }

    public static function forget(int $tenantId): void
    {
        cache()->forget(self::key($tenantId));
    }

    /**
     * @param  iterable<Tenant>  $tenants
     * @return array<int, array{done: int, total: int, percent: int, missing: list<string>}> client id => progress
     */
    public function forTenants(iterable $tenants): array
    {
        $tenants = collect($tenants)->keyBy('id');

        if ($tenants->isEmpty()) {
            return [];
        }

        $cached = cache()->many($tenants->keys()->map(fn (int $id): string => self::key($id))->all());
        $progress = [];
        $fresh = [];

        foreach ($tenants as $id => $tenant) {
            $hit = $cached[self::key($id)] ?? null;
            $progress[$id] = is_array($hit) ? $hit : ($fresh[self::key($id)] = $this->compute($tenant));
        }

        if ($fresh !== []) {
            cache()->putMany($fresh, self::TTL);
        }

        return $progress;
    }

    /** @return array{done: int, total: int, percent: int, missing: list<string>} */
    private function compute(Tenant $tenant): array
    {
        $steps = app(SetupChecklist::class)->steps($tenant);
        $missing = array_values(array_map(
            fn (array $step): string => $step['title'],
            array_filter($steps, fn (array $step): bool => $step['status'] !== SetupStatus::Done),
        ));
        $total = count($steps);
        $done = $total - count($missing);

        return [
            'done' => $done,
            'total' => $total,
            'percent' => $total === 0 ? 100 : (int) floor($done * 100 / $total),
            'missing' => $missing,
        ];
    }
}
