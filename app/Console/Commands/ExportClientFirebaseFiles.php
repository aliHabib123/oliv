<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Push\Firebase\FirebaseFiles;
use Illuminate\Console\Command;

/**
 * Card 3.20: writes a client's Firebase app files for its app build (scripts/build_client.sh in
 * the app repo reads their paths from the client config). The files are written owner-only and
 * never into a git checkout, so they can't be committed to either repo.
 */
class ExportClientFirebaseFiles extends Command
{
    protected $signature = 'client:firebase-files
        {client : The client\'s id or app key}
        {--out= : Folder to write the files to, outside any git repository}';

    protected $description = 'Export a client\'s Firebase app files (google-services.json, GoogleService-Info.plist) for its app build';

    public function handle(): int
    {
        $client = (string) $this->argument('client');
        $tenant = ctype_digit($client) ? Tenant::find((int) $client) : Tenant::where('app_key', $client)->first();

        if (! $tenant) {
            $this->error("No client with id or app key \"{$client}\".");

            return self::FAILURE;
        }

        $out = (string) $this->option('out');

        if ($out === '') {
            $this->error('Pass --out=<folder> (outside any git repository).');

            return self::FAILURE;
        }

        $files = FirebaseFiles::appFiles($tenant);

        if ($files === []) {
            $this->error("{$tenant->name} has no Firebase app files yet. Upload them in the Firebase section of the Client form.");

            return self::FAILURE;
        }

        $out = self::absolute($out);

        if ($repository = self::gitRepository($out)) {
            $this->error("{$out} is inside the git repository {$repository}. Write the files outside any repository so they are never committed.");

            return self::FAILURE;
        }

        if (! is_dir($out) && ! mkdir($out, 0700, true)) {
            $this->error("Could not create {$out}.");

            return self::FAILURE;
        }

        $paths = [];

        foreach ($files as $name => $contents) {
            $paths[$name] = self::write($out.DIRECTORY_SEPARATOR.$name, $contents);
            $this->info("Wrote {$paths[$name]}");
        }

        foreach (array_diff([FirebaseFiles::ANDROID_FILE, FirebaseFiles::IOS_FILE], array_keys($files)) as $missing) {
            $this->warn("{$tenant->name} has no {$missing} yet: that platform can't be built with Firebase until it is uploaded.");
        }

        $this->newLine();
        $this->line('Add to the client config:');
        $this->line(json_encode(['firebase' => array_filter([
            'android' => $paths[FirebaseFiles::ANDROID_FILE] ?? null,
            'ios' => $paths[FirebaseFiles::IOS_FILE] ?? null,
        ])], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    /**
     * Written owner-only (0600) through a temporary file, so the contents are never readable by others.
     */
    private static function write(string $path, string $contents): string
    {
        $temporary = tempnam(dirname($path), '.firebase-');
        chmod($temporary, 0600);
        file_put_contents($temporary, $contents);
        rename($temporary, $path);
        chmod($path, 0600);

        return realpath($path) ?: $path;
    }

    private static function absolute(string $path): string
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

    /**
     * The git checkout (folder holding .git, also a worktree's .git file) the folder is in, if any.
     */
    public static function gitRepository(string $folder): ?string
    {
        $dir = $folder;

        while (! is_dir($dir) && dirname($dir) !== $dir) {
            $dir = dirname($dir);
        }

        $dir = realpath($dir) ?: $dir;

        while (true) {
            if (file_exists($dir.DIRECTORY_SEPARATOR.'.git')) {
                return $dir;
            }

            if (dirname($dir) === $dir) {
                return null;
            }

            $dir = dirname($dir);
        }
    }
}
