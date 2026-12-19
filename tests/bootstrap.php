<?php

/*
 * Every test process gets its own storage folder, so two runs at the same time (or two ParaTest
 * workers with the same token) never share fake disks, uploads, compiled views or logs.
 */

require __DIR__.'/../vendor/autoload.php';

$storage = sys_get_temp_dir().'/yottocode-tests/'.getmypid();

$removeTree = function (string $path) use (&$removeTree): void {
    if (is_link($path) || is_file($path)) {
        @unlink($path);

        return;
    }

    if (! is_dir($path)) {
        return;
    }

    foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
        $removeTree($path.'/'.$entry);
    }

    @rmdir($path);
};

$removeTree($storage);

foreach (['app/public', 'app/private', 'framework/cache/data', 'framework/sessions', 'framework/views', 'framework/testing', 'logs'] as $folder) {
    @mkdir($storage.'/'.$folder, 0777, true);
}

// The generated OpenAPI document is read, not written, by the tests.
@symlink(dirname(__DIR__).'/storage/api-docs', $storage.'/api-docs');

$_ENV['LARAVEL_STORAGE_PATH'] = $_SERVER['LARAVEL_STORAGE_PATH'] = $storage;
putenv('LARAVEL_STORAGE_PATH='.$storage);

$pid = getmypid();
register_shutdown_function(function () use ($removeTree, $storage, $pid): void {
    if (getmypid() === $pid) {
        $removeTree($storage);
    }
});
