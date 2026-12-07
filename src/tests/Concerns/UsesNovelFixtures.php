<?php

namespace Tests\Concerns;

use App\Models\AiBrain;
use App\Models\User;
use Database\Seeders\AiPromptSyncSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

trait UsesNovelFixtures
{
    protected function setUpNovelFixtures(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');

        $this->loadTestSchema();
        Http::preventStrayRequests();
        Http::fake([]);
    }

    protected function createNovelGenerationOperator(string $endpoint): User
    {
        $user = User::factory()->create(['is_super_admin' => true]);
        $user->setRelation('userPermissions', collect());
        $user->setRelation('profileImage', null);

        AiBrain::factory()->create([
            'api_url' => $endpoint,
            'created_by_id' => $user->id,
        ]);
        $this->seed(AiPromptSyncSeeder::class);
        $this->primeAiBrainAvailability();

        return $user;
    }

    private function loadTestSchema(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE users (
                id INTEGER PRIMARY KEY, name TEXT, slug TEXT, email TEXT, email_verified_at TEXT,
                password TEXT, remember_token TEXT, is_default INTEGER, is_super_admin INTEGER,
                birth_date TEXT, marital_status TEXT, religion TEXT, gender TEXT, mobile TEXT,
                address TEXT, created_by_id INTEGER, created_at TEXT, updated_at TEXT, deleted_at TEXT
            );
            CREATE TABLE user_permissions (
                id INTEGER PRIMARY KEY, module TEXT NOT NULL, access TEXT NOT NULL, slug TEXT NOT NULL,
                created_at TEXT, updated_at TEXT, UNIQUE(module, access)
            );
            CREATE TABLE user_user_permission (
                user_id INTEGER REFERENCES users(id), user_permission_id INTEGER REFERENCES user_permissions(id),
                PRIMARY KEY(user_id, user_permission_id)
            );
            CREATE TABLE ai_brains (
                id INTEGER PRIMARY KEY, name TEXT, model TEXT, slug TEXT, api_url TEXT, provider TEXT,
                brief TEXT, focus TEXT, context_window INTEGER, average_latency REAL,
                minimum_wait_time INTEGER, timeout_seconds INTEGER, max_output_tokens INTEGER,
                created_by_id INTEGER REFERENCES users(id), created_at TEXT, updated_at TEXT
            );
            CREATE TABLE ai_prompts (
                id INTEGER PRIMARY KEY, name TEXT NOT NULL UNIQUE, code TEXT NOT NULL UNIQUE, prompt TEXT NOT NULL, slug TEXT NOT NULL UNIQUE,
                created_by_id INTEGER REFERENCES users(id), created_at TEXT, updated_at TEXT
            );
            CREATE TABLE novels (
                id INTEGER PRIMARY KEY, title TEXT NOT NULL, sub_title TEXT NOT NULL, slug TEXT UNIQUE,
                datetime TEXT, status TEXT, ai_brain_id INTEGER REFERENCES ai_brains(id), idea TEXT,
                generation_stage TEXT, generation_error TEXT, generation_error_stage TEXT, generation_steps TEXT,
                foundation TEXT, characters TEXT, world_bible TEXT, locations TEXT, factions TEXT,
                creatures TEXT, systems TEXT, timeline TEXT, story_structure TEXT, twists_and_foreshadowing TEXT,
                scene_plans TEXT, dialogue_plans TEXT, chapter_plan TEXT, page_plan TEXT, complete_novel TEXT,
                created_by_id INTEGER REFERENCES users(id), created_at TEXT, updated_at TEXT
            );
            CREATE TABLE novel_chapters (
                id INTEGER PRIMARY KEY, novel_id INTEGER REFERENCES novels(id) ON DELETE CASCADE,
                no TEXT, title TEXT, slug TEXT UNIQUE, word_count INTEGER, summery TEXT, content TEXT,
                created_by_id INTEGER REFERENCES users(id), created_at TEXT, updated_at TEXT
            );
            CREATE TABLE activity_log (
                id INTEGER PRIMARY KEY, log_name TEXT, description TEXT, subject_type TEXT,
                subject_id INTEGER, event TEXT, causer_type TEXT, causer_id INTEGER, attribute_changes TEXT,
                properties TEXT, slug TEXT, created_at TEXT, updated_at TEXT
            );
            SQL);
    }
}
