<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 2.3: templates -> presets, data kept. The created_by foreign key (and the index
 * MySQL keeps under the same name) are renamed to match the new table. SQLite has no
 * named foreign keys, so there only the table is renamed.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->move('templates', 'presets');
    }

    public function down(): void
    {
        $this->move('presets', 'templates');
    }

    /**
     * Safe to re-run after a partial failure (MySQL has no transactional DDL): each step
     * checks the current state first, so running the migration again finishes the job.
     */
    private function move(string $from, string $to): void
    {
        if (Schema::hasTable($from) && ! Schema::hasTable($to)) {
            Schema::rename($from, $to);
        }

        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            return;
        }

        if ($this->foreignKeyExists($to, "{$from}_created_by_foreign")) {
            Schema::table($to, fn (Blueprint $table) => $table->dropForeign("{$from}_created_by_foreign"));
        }

        if (Schema::hasIndex($to, "{$from}_created_by_foreign") && ! Schema::hasIndex($to, "{$to}_created_by_foreign")) {
            Schema::table($to, fn (Blueprint $table) => $table->renameIndex("{$from}_created_by_foreign", "{$to}_created_by_foreign"));
        }

        if (! $this->foreignKeyExists($to, "{$to}_created_by_foreign")) {
            Schema::table($to, fn (Blueprint $table) => $table->foreign('created_by', "{$to}_created_by_foreign")->references('id')->on('users')->nullOnDelete());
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
