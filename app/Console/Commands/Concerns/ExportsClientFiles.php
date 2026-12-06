<?php

namespace App\Console\Commands\Concerns;

use App\Models\Tenant;

/**
 * Shared by the commands that write a client's files for its app build
 * (`client:firebase-files`, `client:app-assets`).
 */
trait ExportsClientFiles
{
    /** The client by id or app key; reports and returns null when there is none. */
    protected function findClient(string $client): ?Tenant
    {
        $tenant = ctype_digit($client) ? Tenant::find((int) $client) : Tenant::where('app_key', $client)->first();

        if (! $tenant) {
            $this->error("No client with id or app key \"{$client}\".");
        }

        return $tenant;
    }

    /** The folder as an absolute path: `~/` is the home folder, `.` and `..` are resolved. */
    protected static function absolute(string $path): string
    {
        if (str_starts_with($path, '~/')) {
            $path = rtrim((string) getenv('HOME'), '/').substr($path, 1);
        }

        $path = str_starts_with($path, DIRECTORY_SEPARATOR) ? $path : getcwd().DIRECTORY_SEPARATOR.$path;
        $parts = [];

        foreach (explode(DIRECTORY_SEPARATOR, $path) as $part) {
            match ($part) {
                '', '.' => null,
                '..' => array_pop($parts),
                default => $parts[] = $part,
            };
        }

        return DIRECTORY_SEPARATOR.implode(DIRECTORY_SEPARATOR, $parts);
    }
}
