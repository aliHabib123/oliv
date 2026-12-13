<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 2.3: home_layouts -> home_tabs, data kept. The tenant_id foreign key and the
 * Laravel-named indexes are renamed to match the new table so later migrations can
 * use the default names. The idx_* indexes have table-neutral names and stay.
 *
 * SQLite has no named foreign keys and rewrites references on rename, so there only
 * the table and index names change.
 */
return new class extends Migration
{
    /** @var array<string, string> old index name => new index name */
    private const INDEXES = [
        'home_layouts_tenant_id_category_handle_unique' => 'home_tabs_tenant_id_category_handle_unique',
        'home_layouts_tenant_id_is_default_index' => 'home_tabs_tenant_id_is_default_index',
    ];

    public function up(): void
    {
        $this->move('home_layouts', 'home_tabs', self::INDEXES);
    }

    public function down(): void
    {
        $this->move('home_tabs', 'home_layouts', array_flip(self::INDEXES));
    }

    /**
     * Safe to re-run after a partial failure (MySQL has no transactional DDL): each step
     * checks the current state first, so running the migration again finishes the job.
     *
     * @param  array<string, string>  $indexes
     */
    private function move(string $from, string $to, array $indexes): void
    {
        if (Schema::hasTable($from) && ! Schema::hasTable($to)) {
            Schema::rename($from, $to);
        }

        $namedForeignKeys = Schema::getConnection()->getDriverName() !== 'sqlite';

        if ($namedForeignKeys && $this->foreignKeyExists($to, "{$from}_tenant_id_foreign")) {
            Schema::table($to, fn (Blueprint $table) => $table->dropForeign("{$from}_tenant_id_foreign"));
        }

        foreach ($indexes as $old => $new) {
            if (Schema::hasIndex($to, $old) && ! Schema::hasIndex($to, $new)) {
                Schema::table($to, fn (Blueprint $table) => $table->renameIndex($old, $new));
            }
        }

        if (! $namedForeignKeys) {
            return;
        }

        // MySQL may have created a plain index for the foreign key under the constraint name.
        if (Schema::hasIndex($to, "{$from}_tenant_id_foreign") && ! Schema::hasIndex($to, "{$to}_tenant_id_foreign")) {
            Schema::table($to, fn (Blueprint $table) => $table->renameIndex("{$from}_tenant_id_foreign", "{$to}_tenant_id_foreign"));
        }

        if (! $this->foreignKeyExists($to, "{$to}_tenant_id_foreign")) {
            Schema::table($to, fn (Blueprint $table) => $table->foreign('tenant_id', "{$to}_tenant_id_foreign")->references('id')->on('tenants')->cascadeOnDelete());
        }
    }

    private function foreignKeyExists(string $table, string $name): bool
    {
        $connection = Schema::getConnection();

        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $connection->table('information_schema.TABLE_CONSTRAINTS')
                ->where('TABLE_SCHEMA', $connection->getDatabaseName())
                ->where('TABLE_NAME', $connection->getTablePrefix().$table)
                ->where('CONSTRAINT_NAME', $name)
                ->where('CONSTRAINT_TYPE', 'FOREIGN KEY')
                ->exists();
        }

        return collect(Schema::getForeignKeys($table))->contains('name', $name);
    }
};
