<?php

namespace Tests\Feature;

use App\Models\AiBrain;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DropLegacyMetadataSchemaMigrationTest extends TestCase
{
    private const MIGRATION = '2026_12_05_000002_drop_legacy_metadata_schema.php';

    private const LEGACY_TABLES = ['genres', 'audiences', 'languages', 'novel_types', 'novel_generator_steps', 'genre_novel', 'genre_audience'];

    private const NOVEL_COLUMNS = ['audience_id', 'novel_type_id', 'language_id', 'additional_information', 'generation_steps'];

    private const PROMPT_COLUMNS = ['step_number', 'depend_on_prompt_ids'];

    private const LEGACY_MODULES = ['Genre', 'Audience', 'Novel Type', 'Language', 'Novel Generator Step'];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');
        Http::preventStrayRequests();
        Http::fake([]);

        $paths = array_filter(glob(database_path('migrations/*.php')), fn (string $file): bool => basename($file) < self::MIGRATION);

        $this->artisan('migrate', ['--path' => array_values($paths), '--realpath' => true])->assertSuccessful();
    }

    public function test_legacy_schema_and_permissions_are_removed_without_losing_retained_data(): void
    {
        $author = User::factory()->create();
        $brain = AiBrain::factory()->create(['created_by_id' => $author->id]);
        foreach (['genres', 'audiences', 'languages', 'novel_types'] as $table) {
            DB::table($table)->insert(['id' => 9, 'name' => $table, 'slug' => $table, 'created_by_id' => $author->id]);
        }

        $novel = [
            'id' => 17,
            'title' => 'The Observatory',
            'sub_title' => 'After midnight',
            'idea' => 'A cartographer tracks stars that disappear from her charts.',
            'generation_stage' => 'chapters',
            'slug' => 'the-observatory',
            'ai_brain_id' => $brain->id,
            'created_by_id' => $author->id,
        ];
        DB::table('novels')->insert($novel + [
            'audience_id' => 9,
            'novel_type_id' => 9,
            'language_id' => 9,
            'additional_information' => 'Earlier brief.',
            'generation_steps' => '{}',
        ]);
        DB::table('genre_novel')->insert(['genre_id' => 9, 'novel_id' => 17]);
        DB::table('genre_audience')->insert(['genre_id' => 9, 'audience_id' => 9]);

        $chapter = ['id' => 23, 'novel_id' => 17, 'no' => '1', 'title' => 'First Light', 'content' => 'The first star went dark.', 'slug' => 'first-light', 'created_by_id' => $author->id];
        DB::table('novel_chapters')->insert($chapter);

        $prompt = ['id' => 31, 'name' => 'Foundation', 'code' => 'Foundation', 'prompt' => 'Custom prompt', 'slug' => 'foundation', 'created_by_id' => $author->id];
        DB::table('ai_prompts')->insert($prompt + ['step_number' => 1, 'depend_on_prompt_ids' => '[]']);
        DB::table('novel_generator_steps')->insert(['name' => 'Foundation', 'slug' => 'foundation', 'ai_prompt_id' => 31, 'created_by_id' => $author->id]);

        $activity = ['id' => 37, 'description' => 'Historical genre event', 'subject_type' => 'App\\Models\\Genre', 'subject_id' => 9];
        DB::table('activity_log')->insert($activity);

        foreach (['Novel', ...self::LEGACY_MODULES] as $id => $module) {
            DB::table('user_permissions')->insert(['id' => $id + 1, 'module' => $module, 'access' => 'View', 'slug' => str($module)->slug()->append('-view')->toString()]);
            DB::table('user_user_permission')->insert(['user_id' => $author->id, 'user_permission_id' => $id + 1]);
        }

        Schema::table('novels', fn (Blueprint $table) => $table->index('language_id', 'legacy_novel_language'));
        $migration = $this->migration();
        $migration->up();
        $migration->up();

        $this->assertLegacySchemaAbsent();
        $this->assertDatabaseCount('user_permissions', 1);
        $this->assertDatabaseHas('user_permissions', ['id' => 1, 'module' => 'Novel', 'access' => 'View', 'slug' => 'novel-view']);
        $this->assertDatabaseCount('user_user_permission', 1);
        $this->assertDatabaseHas('user_user_permission', ['user_id' => $author->id, 'user_permission_id' => 1]);
        $this->assertDatabaseHas('novels', $novel);
        $this->assertDatabaseHas('novel_chapters', $chapter);
        $this->assertDatabaseHas('ai_prompts', $prompt);
        $this->assertDatabaseHas('activity_log', $activity);
        $this->assertDatabaseHas('users', ['id' => $author->id]);
        $this->assertDatabaseHas('ai_brains', ['id' => $brain->id]);
        $this->assertTrue(Schema::hasIndex('novels', ['slug'], 'unique'));
        $this->assertSame(1, (int) DB::scalar('PRAGMA foreign_keys'));
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        Http::assertNothingSent();
    }

    public function test_partially_migrated_schema_and_disabled_foreign_keys_are_supported(): void
    {
        Schema::drop('genre_novel');
        Schema::drop('novel_generator_steps');
        Schema::table('novels', fn (Blueprint $table) => $table->dropColumn('generation_steps'));
        Schema::table('ai_prompts', fn (Blueprint $table) => $table->dropColumn('step_number'));
        Schema::disableForeignKeyConstraints();

        $this->migration()->up();

        $this->assertLegacySchemaAbsent();
        $this->assertSame(0, (int) DB::scalar('PRAGMA foreign_keys'));
    }

    public function test_rollback_recreates_empty_legacy_tables_and_nullable_columns(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->down();

        foreach (self::LEGACY_TABLES as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertTrue(Schema::hasColumns('novels', self::NOVEL_COLUMNS));
        $this->assertTrue(Schema::hasColumns('ai_prompts', self::PROMPT_COLUMNS));
        $this->assertTrue(collect(Schema::getColumns('novels'))->whereIn('name', self::NOVEL_COLUMNS)->every('nullable'));
        $this->assertTrue(collect(Schema::getColumns('ai_prompts'))->whereIn('name', self::PROMPT_COLUMNS)->every('nullable'));
        $this->assertSame(1, (int) DB::scalar('PRAGMA foreign_keys'));
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_sqlite_schema_and_foreign_key_setting_survive_a_failed_cleanup(): void
    {
        DB::table('user_permissions')->insert(['module' => 'Genre', 'access' => 'View', 'slug' => 'genre-view']);
        DB::unprepared("CREATE TRIGGER reject_cleanup BEFORE DELETE ON user_permissions BEGIN SELECT RAISE(ABORT, 'cleanup blocked'); END");

        try {
            $this->migration()->up();
            $this->fail('The cleanup should have failed.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('cleanup blocked', $exception->getMessage());
        }

        $this->assertSame(1, (int) DB::scalar('PRAGMA foreign_keys'));
        $this->assertTrue(Schema::hasTable('genre_novel'));
        $this->assertTrue(Schema::hasColumns('novels', self::NOVEL_COLUMNS));
        $this->assertDatabaseHas('user_permissions', ['module' => 'Genre']);
    }

    private function migration(): Migration
    {
        return require database_path('migrations/'.self::MIGRATION);
    }

    private function assertLegacySchemaAbsent(): void
    {
        foreach (self::LEGACY_TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }
        foreach (['novels' => self::NOVEL_COLUMNS, 'ai_prompts' => self::PROMPT_COLUMNS] as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertFalse(Schema::hasColumn($table, $column), "$table.$column");
            }
        }
    }
}
