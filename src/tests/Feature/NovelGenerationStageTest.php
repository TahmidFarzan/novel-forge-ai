<?php

namespace Tests\Feature;

use App\Enums\NovelGenerationStage;
use App\Helpers\AiPromptGeneratorHelper;
use App\Helpers\NovelHelper;
use App\Http\Requests\NovelGenerationRequest;
use App\Models\AiBrain;
use App\Models\AiPrompt;
use App\Models\Novel;
use App\Models\User;
use App\Services\BackOffice\NovelGenerationStateService;
use App\Services\BackOffice\NovelGeneratorService;
use App\Services\BackOffice\OllamaService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\UsesNovelFixtures;
use Tests\TestCase;

class NovelGenerationStageTest extends TestCase
{
    use UsesNovelFixtures;

    private const ENDPOINT = 'http://ollama.test:11434/api/generate';

    private NovelGeneratorService $generator;

    private array $novelInputs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNovelFixtures();

        $user = User::factory()->create();
        $this->actingAs($user);
        $owner = ['created_by_id' => $user->id];

        $brain = AiBrain::factory()->create($owner + [
            'api_url' => 'http://ollama.test:11434',
            'model' => 'test-model',
            'max_output_tokens' => 1024,
            'timeout_seconds' => 30,
        ]);

        $this->novelInputs = $owner + [
            'idea' => 'A cartographer discovers a drowned archive.',
            'ai_brain_id' => $brain->id,
        ];

        $prompts = [
            [OllamaService::PROMPT_FOUNDATION, AiPromptGeneratorHelper::AI_PROMPT_NAME_FOUNDATION, 'Use {{idea}}. {{language_instruction}}'],
            [OllamaService::PROMPT_PLAN_CHAPTER, AiPromptGeneratorHelper::AI_PROMPT_NAME_PLAN_CHAPTER, 'Plan from {{foundation}} and {{characters}}.'],
            [OllamaService::PROMPT_CHAPTER_CONTENT, AiPromptGeneratorHelper::AI_PROMPT_NAME_CHAPTER_CONTENT, 'Expand {{chapter_plan_entry}}. {{language}}'],
        ];

        foreach ($prompts as [$code, $name, $template]) {
            AiPrompt::factory()->create($owner + ['code' => $code, 'name' => $name, 'prompt' => $template]);
        }

        $this->generator = app(NovelGeneratorService::class);
    }

    public function test_it_advances_through_each_stage_and_generates_one_chapter_per_request(): void
    {
        Http::fake([
            self::ENDPOINT => Http::sequence()
                ->push($this->foundationResponse())
                ->push($this->planResponse())
                ->push($this->completion(['chapter_content' => 'First chapter text.']))
                ->push($this->completion(['chapter_content' => 'Second chapter text.'])),
        ]);

        $request = NovelGenerationRequest::create('/novels', 'POST', $this->novelInputs);
        $result = $this->generator->createNovel($request);
        $this->assertSame(NovelGeneratorService::STATUS_SUCCESS, $result['status']);
        $novel = $result['novel'];

        $this->assertSame(NovelGenerationStage::Plan->value, $novel->generation_stage);
        $this->assertSame('The Drowned Archive', $novel->title);
        $this->assertSame(25, $this->state($novel)['progress']);

        $this->assertSame(NovelGeneratorService::STATUS_SUCCESS, $this->generator->continueGeneration($novel)['status']);
        $this->assertSame(NovelGenerationStage::Chapters->value, $novel->generation_stage);
        $this->assertSame(50, $this->state($novel)['progress']);
        $this->assertSame(['total' => 2, 'completed' => 0], $this->state($novel)['chapters']);

        $this->generator->continueGeneration($novel);
        $first = $novel->novelChapters()->where('no', '1')->firstOrFail();
        $this->assertSame('First chapter text.', $first->content);
        $this->assertSame(3, $first->word_count);
        $this->assertSame(NovelHelper::STATUS_ONGOING, $novel->status);
        $this->assertSame(75, $this->state($novel)['progress']);
        Http::assertSentCount(3);

        $this->generator->continueGeneration($novel);
        $this->assertSame(NovelGenerationStage::Complete->value, $novel->generation_stage);
        $this->assertSame(NovelHelper::STATUS_COMPLETE, $novel->status);
        $this->assertSame('First chapter text.', $first->refresh()->content);
        $this->assertSame('Second chapter text.', $novel->novelChapters()->where('no', '2')->firstOrFail()->content);

        $state = $this->state($novel);
        $this->assertTrue($state['isComplete']);
        $this->assertSame(100, $state['progress']);
        $this->assertSame(['total' => 2, 'completed' => 2], $state['chapters']);

        $this->generator->continueGeneration($novel);
        Http::assertSentCount(4);
        Http::assertSent(fn ($request) => str_contains($request['prompt'], $novel->idea));
        Http::assertSent(fn ($request) => str_contains($request['prompt'], 'A drowned city'));
        Http::assertSent(fn ($request) => str_contains($request['prompt'], 'The map'));
    }

    public function test_creation_persists_foundation_failure_without_advancing(): void
    {
        Http::fake([
            self::ENDPOINT => Http::response($this->completion(['title' => 'Incomplete foundation'])),
        ]);

        $request = NovelGenerationRequest::create('/novels', 'POST', $this->novelInputs);
        $result = $this->generator->createNovel($request);

        $this->assertSame(NovelGeneratorService::STATUS_ERROR, $result['status']);
        $state = $this->state($result['novel']->fresh());
        $this->assertSame(NovelHelper::STATUS_FAILED, $state['status']);
        $this->assertSame(NovelGenerationStage::Foundation->value, $state['stage']);
        $this->assertSame($state['stage'], $state['errorStage']);
        $this->assertStringContainsString('no novel foundation', $state['error']);
    }

    public function test_finalization_fails_when_the_plan_has_no_matching_chapters(): void
    {
        Http::fake();

        $novel = $this->novelAt(NovelGenerationStage::Chapters);
        $novel->update(['chapter_plan' => [['chapter_number' => 1]]]);

        $this->assertSame(NovelGeneratorService::STATUS_ERROR, $this->generator->continueGeneration($novel)['status']);
        $this->assertSame(NovelHelper::STATUS_FAILED, $novel->status);
        $this->assertSame(NovelGenerationStage::Chapters->value, $novel->generation_error_stage);
        Http::assertNothingSent();
    }

    public function test_failure_retains_the_stage_and_plan_retry_clears_the_error(): void
    {
        Http::fake([
            self::ENDPOINT => Http::sequence()
                ->push(['response' => 'invalid JSON', 'done' => true])
                ->push($this->planResponse()),
        ]);

        $novel = $this->novelAt(NovelGenerationStage::Plan);
        $this->assertSame(NovelGeneratorService::STATUS_ERROR, $this->generator->continueGeneration($novel)['status']);

        $state = $this->state($novel);
        $this->assertTrue($state['isFailed']);
        $this->assertSame(NovelGenerationStage::Plan->value, $state['stage']);
        $this->assertSame($state['stage'], $state['errorStage']);
        $this->assertNotEmpty($state['error']);
        $this->assertNull($novel->chapter_plan);

        $this->assertSame(NovelGeneratorService::STATUS_SUCCESS, $this->generator->continueGeneration($novel)['status']);
        $this->assertSame(NovelGenerationStage::Chapters->value, $novel->generation_stage);
        $this->assertNull($novel->generation_error);
        $this->assertNull($novel->generation_error_stage);
        Http::assertSentCount(2);
    }

    public function test_a_chapter_sync_failure_rolls_back_the_plan_and_partial_chapters(): void
    {
        Http::fake([
            self::ENDPOINT => Http::response($this->completion([
                'chapter_plan' => [
                    ['chapter_number' => 1, 'title' => 'The map'],
                    ['title' => 'Missing chapter number'],
                ],
            ])),
        ]);

        $novel = $this->novelAt(NovelGenerationStage::Plan);
        $this->generator->continueGeneration($novel);

        $this->assertSame(NovelHelper::STATUS_FAILED, $novel->status);
        $this->assertSame(NovelGenerationStage::Plan->value, $novel->generation_error_stage);
        $this->assertNull($novel->chapter_plan);
        $this->assertFalse($novel->novelChapters()->exists());
    }

    public function test_stop_during_generation_preserves_state_and_resume_runs_the_same_stage(): void
    {
        $novel = $this->novelAt(NovelGenerationStage::Plan);

        Http::fake([
            self::ENDPOINT => function () use ($novel) {
                if (Http::recorded()->isEmpty()) {
                    $this->generator->stop(Novel::findOrFail($novel->id));
                }

                return Http::response($this->planResponse());
            },
        ]);

        $this->assertSame(NovelGeneratorService::STATUS_ERROR, $this->generator->continueGeneration($novel)['status']);
        $this->assertTrue($this->state($novel)['isStopped']);
        $this->assertSame(NovelGenerationStage::Plan->value, $novel->generation_stage);
        $this->assertSame(['setting' => 'A drowned city'], $novel->foundation);
        $this->assertFalse($novel->novelChapters()->exists());

        $this->assertSame(NovelGeneratorService::STATUS_SUCCESS, $this->generator->continueGeneration($novel)['status']);
        $this->assertSame(NovelHelper::STATUS_ONGOING, $novel->status);
        $this->assertSame(NovelGenerationStage::Chapters->value, $novel->generation_stage);
        Http::assertSentCount(2);
    }

    public function test_a_busy_novel_makes_no_request_and_pending_and_empty_chapter_progress_are_defined(): void
    {
        Http::fake();

        $novel = $this->novelAt(NovelGenerationStage::Foundation);
        $this->assertSame(0, $this->state($novel)['progress']);
        $lock = Cache::lock(sprintf('novel:%s:generation', $novel->id), 330);
        $this->assertTrue($lock->get());

        try {
            $this->assertSame(NovelGeneratorService::STATUS_BUSY, $this->generator->continueGeneration($novel)['status']);
            $this->assertSame(NovelHelper::STATUS_PENDING, $novel->refresh()->status);
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }

        $empty = new Novel(['generation_stage' => NovelGenerationStage::Chapters->value]);
        $this->assertSame(75, $this->state($empty)['progress']);
    }

    public function test_an_unknown_persisted_stage_restarts_at_foundation(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->foundationResponse())]);

        $novel = $this->novelAt(NovelGenerationStage::Foundation);
        $novel->update(['generation_stage' => 'unknown']);

        $this->assertSame(NovelGenerationStage::Foundation->value, $this->state($novel)['stage']);
        $this->assertSame(NovelGeneratorService::STATUS_SUCCESS, $this->generator->continueGeneration($novel)['status']);
        $this->assertSame(NovelGenerationStage::Plan->value, $novel->generation_stage);
        Http::assertSentCount(1);
    }

    private function novelAt(NovelGenerationStage $stage): Novel
    {
        return Novel::query()->create($this->novelInputs + [
            'title' => 'The Drowned Archive',
            'sub_title' => '',
            'foundation' => ['setting' => 'A drowned city'],
            'generation_stage' => $stage->value,
            'status' => NovelHelper::STATUS_PENDING,
        ]);
    }

    private function state(Novel $novel): array
    {
        return app(NovelGenerationStateService::class)->state($novel);
    }

    private function completion(array $data): array
    {
        return ['response' => json_encode($data, JSON_THROW_ON_ERROR), 'done' => true];
    }

    private function foundationResponse(): array
    {
        return $this->completion([
            'title' => 'The Drowned Archive',
            'novel_foundation' => ['setting' => 'A drowned city'],
            'characters' => ['characters' => [['name' => 'Mira']]],
        ]);
    }

    private function planResponse(): array
    {
        return $this->completion([
            'story_structure' => ['opening' => 'Mira finds a map.'],
            'chapter_plan' => [
                ['chapter_number' => 1, 'title' => 'The map'],
                ['chapter_number' => 2, 'title' => 'The archive'],
            ],
        ]);
    }
}
