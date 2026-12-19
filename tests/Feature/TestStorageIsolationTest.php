<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** tests/bootstrap.php: each test process writes to its own storage folder, never the project's. */
class TestStorageIsolationTest extends TestCase
{
    public function test_storage_is_a_folder_of_this_process(): void
    {
        $this->assertSame(sys_get_temp_dir().'/yottocode-tests/'.getmypid(), storage_path());
        $this->assertStringStartsWith(storage_path('framework/testing/disks/public'), Storage::fake('public')->path(''));
        $this->assertFileExists(storage_path('api-docs/api-docs.json'));
    }
}
