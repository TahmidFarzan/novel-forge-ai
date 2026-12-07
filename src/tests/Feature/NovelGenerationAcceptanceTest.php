<?php

namespace Tests\Feature;

use App\Helpers\NovelHelper;
use App\Models\AiBrain;
use App\Models\AiPrompt;
use App\Models\Novel;
use App\Models\User;
use App\Services\BackOffice\NovelPromptBuilder;
use Database\Seeders\AiPromptSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\UsesNovelFixtures;
use Tests\TestCase;

class NovelGenerationAcceptanceTest extends TestCase
{
    use UsesNovelFixtures;

    private const ENDPOINT = 'http://ollama.test:11434/api/generate';

    private const IDEA = 'A mapmaker watches an uncharted island emerge at low tide.';

    private const FIRST_CHAPTER = 'The tide revealed an island.';

    private const SECOND_CHAPTER = 'Mira crossed the quiet channel.';

    private AiBrain $brain;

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
        $this->artisan('migrate')->assertSuccessful();

        $author = User::factory()->create(['is_super_admin' => true]);
        $author->setRelation('userPermissions', collect());
        $author->setRelation('profileImage', null);
        $this->actingAs($author);
        $this->brain = AiBrain::factory()->create([
            'created_by_id' => $author->id,
            'api_url' => self::ENDPOINT,
            'model' => 'acceptance-model',
            'max_output_tokens' => 1024,
        ]);

        $this->seed(AiPromptSeeder::class);
        $this->primeAiBrainAvailability();
    }

    public function test_idea_to_completed_novel_on_the_migrated_schema(): void
    {
        $initial = null;
        Novel::created(static function (Novel $novel) use (&$initial): void {
            $initial = [$novel->status, $novel->generation_stage];
        });

        Http::fake([self::ENDPOINT => Http::sequence()
            ->push($this->foundation())
            ->push($this->plan())
            ->push($this->completion(['chapter_content' => self::FIRST_CHAPTER]))
            ->push($this->completion(['chapter_content' => self::SECOND_CHAPTER]))]);

        $novel = $this->createNovel();
        $this->assertSame([NovelHelper::STATUS_PENDING, 'foundation'], $initial);
        $this->assertSame(self::IDEA, $novel->idea);
        $this->assertSame($this->brain->id, $novel->ai_brain_id);
        $this->assertSame('Low Tide', $novel->title);
        $this->assertSame('The moving shore', $novel->sub_title);
        $this->assertSame(['setting' => 'Bracken Island'], $novel->foundation);
        $this->assertStringContainsString('Mira Vale', json_encode($novel->characters, JSON_THROW_ON_ERROR));
        Http::assertSentCount(1);
        $this->assertProgress($novel, 'plan', 25, 0, 0);

        $this->advance($novel)->assertRedirect($this->autoEdit($novel));
        $this->assertSame(['The crossing', 'The return'], $novel->novelChapters()->orderBy('no')->pluck('title')->all());
        Http::assertSentCount(2);
        $this->assertProgress($novel, 'chapters', 50, 2, 0);

        $this->advance($novel)->assertRedirect($this->autoEdit($novel));
        $first = $novel->novelChapters()->where('no', '1')->sole();
        $this->assertSame(self::FIRST_CHAPTER, $first->content);
        $this->assertSame(5, $first->word_count);
        $this->assertNull($novel->novelChapters()->where('no', '2')->sole()->content);
        Http::assertSentCount(3);
        $this->assertProgress($novel, 'chapters', 75, 2, 1);

        $this->advance($novel)->assertRedirect(route('back-office.novels.index'));
        $this->assertSame($first->getAttributes(), $first->fresh()->getAttributes());
        $last = $novel->novelChapters()->where('no', '2')->sole();
        $this->assertSame(self::SECOND_CHAPTER, $last->content);
        $this->assertSame(5, $last->word_count);
        $this->assertSame(NovelHelper::STATUS_COMPLETE, $novel->fresh()->status);
        $this->assertProgress($novel, 'complete', 100, 2, 2);
        $this->edit($novel)
            ->assertJsonPath('props.generationState.isComplete', true)
            ->assertJsonPath('props.novel.novel_chapters.0.content', self::FIRST_CHAPTER)
            ->assertJsonPath('props.novel.novel_chapters.1.content', self::SECOND_CHAPTER);
        $this->advance($novel)->assertRedirect(route('back-office.novels.index'));
        Http::assertSentCount(4);

        [$foundation, $plan, $chapterOne, $chapterTwo] = Http::recorded()
            ->map(fn (array $pair): array => $pair[0]->data())->all();

        $this->assertSame('acceptance-model', $foundation['model']);
        $this->assertSame(1024, $foundation['options']['num_predict']);
        $this->assertSame(1, substr_count($foundation['prompt'], self::IDEA));
        $this->assertStringContainsString(NovelPromptBuilder::DEFAULT_LANGUAGE_INSTRUCTION, $foundation['prompt']);
        $this->assertStringContainsString('Maximum output tokens: 1024.', $foundation['prompt']);
        $this->assertStringContainsString('novel_foundation', $foundation['prompt']);
        $this->assertStringNotContainsString('EXTENSION — USER IDEA', $foundation['prompt']);
        $this->assertStringContainsString('chapter_summaries', $plan['prompt']);
        $this->assertStringContainsString('Bracken Island', $plan['prompt']);
        $this->assertStringContainsString('Mira Vale', $plan['prompt']);
        $this->assertStringContainsString('The crossing', $chapterOne['prompt']);
        $this->assertStringContainsString('A lantern on the pier', $chapterOne['prompt']);
        $this->assertStringNotContainsString('A wave swallows the path', $chapterOne['prompt']);
        $this->assertStringContainsString('The return', $chapterTwo['prompt']);
        $this->assertStringContainsString('A wave swallows the path', $chapterTwo['prompt']);

        foreach ([$foundation, $plan, $chapterOne, $chapterTwo] as $payload) {
            $this->assertDoesNotMatchRegularExpression('/\{\{\s*\w+\s*\}\}|genre_prompt_instruction|audience_instruction|novel_type_instruction/', $payload['prompt']);
        }
    }

    public function test_stop_resume_and_failed_chapter_retry_keep_previously_written_content(): void
    {
        Http::fake([self::ENDPOINT => Http::sequence()
            ->push($this->foundation())
            ->push($this->plan())
            ->push($this->completion(['chapter_content' => self::FIRST_CHAPTER]))
            ->push(['error' => 'Mock provider unavailable'], 503)
            ->push($this->completion(['chapter_content' => self::SECOND_CHAPTER]))]);

        $novel = $this->createNovel();
        $this->advance($novel)->assertRedirect($this->autoEdit($novel));
        $this->advance($novel)->assertRedirect($this->autoEdit($novel));
        $first = $novel->novelChapters()->where('no', '1')->sole();

        $this->patch(route('back-office.novels.stop', $novel))->assertRedirect(route('back-office.novels.edit', $novel));
        $this->edit($novel)->assertJsonPath('props.generationState.isStopped', true);
        $this->assertProgress($novel, 'chapters', 75, 2, 1);
        Http::assertSentCount(3);
        $this->assertSame($first->getAttributes(), $first->fresh()->getAttributes());

        $this->advance($novel)->assertRedirect(route('back-office.novels.edit', $novel));
        $this->edit($novel)
            ->assertJsonPath('props.generationState.isFailed', true)
            ->assertJsonPath('props.generationState.errorStage', 'chapters');
        $novel->refresh();
        $this->assertSame(NovelHelper::STATUS_FAILED, $novel->status);
        $this->assertSame('chapters', $novel->generation_error_stage);
        $this->assertNotEmpty($novel->generation_error);
        $this->assertSame($first->getAttributes(), $first->fresh()->getAttributes());
        Http::assertSentCount(4);

        $this->advance($novel)->assertRedirect(route('back-office.novels.index'));
        $novel->refresh();
        $this->assertNull($novel->generation_error);
        $this->assertNull($novel->generation_error_stage);
        $this->assertSame($first->getAttributes(), $first->fresh()->getAttributes());
        $this->assertProgress($novel, 'complete', 100, 2, 2);
        Http::assertSentCount(5);
    }

    public function test_non_english_idea_is_appended_once_when_the_foundation_template_has_no_idea_slot(): void
    {
        $idea = 'Una cartógrafa descubre una isla que solo existe cuando baja la marea.';
        AiPrompt::query()->where('code', 'Foundation')->sole()->update(['prompt' => 'Return the novel foundation as JSON.']);

        Http::fake([self::ENDPOINT => Http::response($this->foundation())]);

        $novel = $this->createNovel($idea);

        $this->assertSame($idea, $novel->idea);
        Http::assertSentCount(1);
        $payload = Http::recorded()->sole()[0]->data();
        $this->assertStringStartsWith('Return the novel foundation as JSON.', $payload['prompt']);
        $this->assertStringContainsString('EXTENSION — USER IDEA', $payload['prompt']);
        $this->assertStringContainsString(NovelPromptBuilder::DEFAULT_LANGUAGE_INSTRUCTION, $payload['prompt']);
        $this->assertSame(1, substr_count($payload['prompt'], $idea));
    }

    public function test_plan_provider_failure_preserves_the_foundation_and_retry_creates_the_chapters(): void
    {
        Http::fake([self::ENDPOINT => Http::sequence()
            ->push($this->foundation())
            ->push(['error' => 'Mock planning failure'], 503)
            ->push($this->plan())]);

        $novel = $this->createNovel();
        $foundation = $novel->foundation;

        $this->advance($novel)->assertRedirect(route('back-office.novels.edit', $novel));
        $this->edit($novel)
            ->assertJsonPath('props.generationState.isFailed', true)
            ->assertJsonPath('props.generationState.errorStage', 'plan');
        $novel->refresh();
        $this->assertSame('plan', $novel->generation_stage);
        $this->assertNotEmpty($novel->generation_error);
        $this->assertSame($foundation, $novel->foundation);
        $this->assertSame(0, $novel->novelChapters()->count());

        $this->advance($novel)->assertRedirect($this->autoEdit($novel));
        $this->assertProgress($novel, 'chapters', 50, 2, 0);
        $novel->refresh();
        $this->assertSame($foundation, $novel->foundation);
        $this->assertNull($novel->generation_error);
        $this->assertNull($novel->generation_error_stage);
        Http::assertSentCount(3);
    }

    public function test_removed_module_pages_and_search_endpoints_return_not_found(): void
    {
        foreach (['genres', 'audiences', 'novel-types', 'languages', 'novel-generator-steps'] as $module) {
            $this->get("/back-office/$module")->assertNotFound();
            $this->getJson("/search/$module")->assertNotFound();
        }
        Http::assertNothingSent();
    }

    public function test_historical_activity_for_a_removed_model_can_still_be_viewed(): void
    {
        DB::table('activity_log')->insert([
            'description' => 'Historical genre change',
            'slug' => 'historical-genre-change',
            'subject_type' => 'App\\Models\\Genre',
            'subject_id' => 12,
        ]);

        $this->get(route('back-office.activity-logs.details', 'historical-genre-change'), [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => 'v'.now()->format('dmY'),
        ])->assertOk()
            ->assertJsonPath('props.activityLog.description', 'Historical genre change')
            ->assertJsonPath('props.activityLog.subject', null);
        Http::assertNothingSent();
    }

    private function createNovel(string $idea = self::IDEA): Novel
    {
        $response = $this->post(route('back-office.novels.create.generate'), [
            'ai_brain_id' => $this->brain->id,
            'idea' => $idea,
        ]);
        $novel = Novel::query()->sole();
        $response->assertRedirect($this->autoEdit($novel));

        return $novel;
    }

    private function advance(Novel $novel): TestResponse
    {
        return $this->patch(route('back-office.novels.generate', $novel));
    }

    private function autoEdit(Novel $novel): string
    {
        return route('back-office.novels.edit', ['slug' => $novel->slug, 'auto' => 1]);
    }

    private function edit(Novel $novel): TestResponse
    {
        return $this->get(route('back-office.novels.edit', $novel), [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => 'v'.now()->format('dmY'),
        ])->assertOk()->assertJsonPath('component', 'back-office/novels/Create');
    }

    private function assertProgress(Novel $novel, string $stage, int $progress, int $total, int $completed): void
    {
        $this->edit($novel)
            ->assertJsonPath('props.generationState.stage', $stage)
            ->assertJsonPath('props.generationState.progress', $progress)
            ->assertJsonPath('props.generationState.chapters', ['total' => $total, 'completed' => $completed]);
    }

    private function completion(array $data): array
    {
        return ['response' => json_encode($data, JSON_THROW_ON_ERROR), 'done' => true];
    }

    private function foundation(): array
    {
        return $this->completion([
            'title' => 'Low Tide',
            'sub_title' => 'The moving shore',
            'novel_foundation' => ['setting' => 'Bracken Island'],
            'characters' => ['characters' => [['name' => 'Mira Vale']]],
        ]);
    }

    private function plan(): array
    {
        return $this->completion([
            'story_structure' => ['opening' => 'Mira sees the island.'],
            'chapter_plan' => [
                ['chapter_number' => 1, 'title' => 'The crossing'],
                ['chapter_number' => 2, 'title' => 'The return'],
            ],
            'scene_plans' => [
                ['chapter' => 1, 'scene_number' => 1, 'description' => 'A lantern on the pier'],
                ['chapter' => 2, 'scene_number' => 2, 'description' => 'A wave swallows the path'],
            ],
        ]);
    }
}
