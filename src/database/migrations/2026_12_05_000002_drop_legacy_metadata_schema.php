<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const NOVEL_RELATIONS = [
        'audience_id' => 'audiences',
        'novel_type_id' => 'novel_types',
        'language_id' => 'languages',
    ];

    private const OBSOLETE_MODULES = ['Genre', 'Audience', 'Novel Type', 'Language', 'Novel Generator Step'];

    public function up(): void
    {
        $this->changeSchema(function (): void {
            Schema::dropIfExists('genre_novel');
            Schema::dropIfExists('genre_audience');
            Schema::dropIfExists('novel_generator_steps');

            $this->dropLegacyColumns('novels', [...array_keys(self::NOVEL_RELATIONS), 'additional_information', 'generation_steps']);

            foreach (['genres', ...array_values(self::NOVEL_RELATIONS)] as $table) {
                Schema::dropIfExists($table);
            }

            $this->dropLegacyColumns('ai_prompts', ['step_number', 'depend_on_prompt_ids']);
            $this->removeObsoletePermissions();
        });
    }

    public function down(): void
    {
        $this->changeSchema(function (): void {
            $this->restoreEmptyTable('genres', '2026_08_29_202637_create_genres_table.php');
            $this->restoreEmptyTable('languages', '2026_08_30_162017_create_languages_table.php');
            $this->restoreEmptyTable('novel_types', '2026_09_07_131420_create_novel_types_table.php');
            $this->restoreEmptyTable('audiences', '2026_09_07_131421_create_audiences_table.php');
            $this->restoreEmptyTable('genre_audience', '2026_09_07_131423_create_genre_audience_table.php');
            $this->restoreEmptyTable('genre_novel', '2026_09_11_144707_create_genre_novel_table.php');
            $this->restoreEmptyTable('novel_generator_steps', '2026_09_21_000001_create_novel_generator_steps_table.php');

            Schema::table('novels', function (Blueprint $table): void {
                foreach (self::NOVEL_RELATIONS as $column => $relatedTable) {
                    $table->foreignId($column)->nullable()->constrained($relatedTable)->cascadeOnDelete();
                }

                $table->longText('additional_information')->nullable();
                $table->jsonb('generation_steps')->nullable();
            });

            Schema::table('ai_prompts', function (Blueprint $table): void {
                $table->unsignedInteger('step_number')->nullable();
                $table->json('depend_on_prompt_ids')->nullable();
            });
        });
    }

    private function changeSchema(Closure $operation): void
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() !== 'sqlite') {
            $operation();

            return;
        }

        if ($connection->getPdo()->inTransaction()) {
            throw new RuntimeException('The legacy schema migration requires control of the SQLite transaction.');
        }

        $enforcementEnabled = (bool) $connection->scalar('PRAGMA foreign_keys');

        if ($enforcementEnabled) {
            Schema::disableForeignKeyConstraints();
        }

        try {
            $connection->transaction($operation);
        } finally {
            if ($enforcementEnabled) {
                Schema::enableForeignKeyConstraints();
            }
        }
    }

    private function dropLegacyColumns(string $table, array $columns): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $columns = array_values(array_filter($columns, fn (string $column): bool => Schema::hasColumn($table, $column)));

        if ($columns === []) {
            return;
        }

        $isSqlite = Schema::getConnection()->getDriverName() === 'sqlite';
        $foreignKeys = Schema::getForeignKeys($table);
        $indexes = $isSqlite ? Schema::getIndexes($table) : [];

        Schema::table($table, function (Blueprint $blueprint) use ($columns, $foreignKeys, $indexes, $isSqlite): void {
            foreach ($foreignKeys as $key) {
                if (array_intersect($key['columns'], $columns) !== []) {
                    $blueprint->dropForeign($isSqlite ? $key['columns'] : $key['name']);
                }
            }

            foreach ($indexes as $index) {
                if (! $index['primary'] && array_intersect($index['columns'], $columns) !== []) {
                    $blueprint->dropIndex($index['name']);
                }
            }

            $blueprint->dropColumn($columns);
        });
    }

    private function removeObsoletePermissions(): void
    {
        if (! Schema::hasTable('user_permissions')) {
            return;
        }

        $permissions = DB::table('user_permissions')->whereIn('module', self::OBSOLETE_MODULES);

        if (Schema::hasTable('user_user_permission')) {
            DB::table('user_user_permission')
                ->whereIn('user_permission_id', (clone $permissions)->select('id'))
                ->delete();
        }

        $permissions->delete();
    }

    private function restoreEmptyTable(string $table, string $migration): void
    {
        if (! Schema::hasTable($table)) {
            (require __DIR__.'/'.$migration)->up();
        }
    }
};
