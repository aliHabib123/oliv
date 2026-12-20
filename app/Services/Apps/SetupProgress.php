<?php

namespace App\Services\Apps;

use App\Models\Tenant;
use App\Services\Setup\SetupChecklist;

/**
 * Card 10.5: each client's Setup progress (SetupChecklist: steps done and what is missing) for the
 * staff Apps page. Working one out reads several tables and the icon files, so each client's answer
 * is cached and read for a whole page of clients with one cache read; SetupChecklist::forget() (on
 * every save a step reads) forgets it, and TTL is the safety net for what is not saved through a
 * model (a stored icon file that went missing).
 *
 * Card 10.10: which steps count is the staff's Setup rules, the same for every client, so every key
 * carries a generation that a rule save replaces (forgetAll()) instead of forgetting each client.
 */
class SetupProgress
{
    public const TTL = 3600;

    private const GENERATION = 'setup-progress:generation';

    public static function key(int $tenantId, ?string $generation = null): string
    {
        $generation ??= self::generation();

        return "setup-progress:{$generation}:{$tenantId}";
    }

    public static function forget(int $tenantId): void
    {
        cache()->forget(self::key($tenantId));
    }

    /** Every client's progress is worked out again on its next read (the Setup rules changed). */
    public static function forgetAll(): void
    {
        cache()->forever(self::GENERATION, bin2hex(random_bytes(8)));
    }

    private static function generation(): string
    {
        return (string) cache()->get(self::GENERATION, '0');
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

        $generation = self::generation();
        $cached = cache()->many($tenants->keys()->map(fn (int $id): string => self::key($id, $generation))->all());
        $progress = [];
        $fresh = [];

        foreach ($tenants as $id => $tenant) {
            $hit = $cached[self::key($id, $generation)] ?? null;
            $progress[$id] = is_array($hit) ? $hit : ($fresh[self::key($id, $generation)] = $this->compute($tenant));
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
        // Card 10.10: an optional step is never missing and not counted.
        $missing = SetupChecklist::left($steps);
        ['done' => $done, 'total' => $total] = SetupChecklist::count($steps);

        return [
            'done' => $done,
            'total' => $total,
            'percent' => $total === 0 ? 100 : (int) floor($done * 100 / $total),
            'missing' => $missing,
        ];
    }
}
