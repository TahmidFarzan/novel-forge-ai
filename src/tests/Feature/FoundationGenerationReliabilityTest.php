<?php

namespace Tests\Feature;

use App\Enums\NovelGenerationStage;
use App\Helpers\AiPromptGeneratorHelper;
use App\Helpers\NovelHelper;
use App\Models\Novel;
use App\Models\User;
use App\Services\BackOffice\OllamaService;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\Concerns\InteractsWithPromptSkeleton;
use Tests\Concerns\UsesNovelFixtures;
use Tests\TestCase;

class FoundationGenerationReliabilityTest extends TestCase
{
    use InteractsWithPromptSkeleton;
    use UsesNovelFixtures;

    private const URL = 'http://ollama:11434/api/generate';

    private const CHAPTER_CONTENT = 'The rain had not stopped for nine days.';

    private User $user;

    private int $requestCount = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNovelFixtures();

        $this->user = $this->createNovelGenerationOperator(self::URL);
    }

    public function test_a_valid_foundation_is_persisted_without_a_retry(): void
    {
        Http::fake([
            self::URL => Http::response($this->completion((string) json_encode($this->foundation())), 200),
        ]);

        $this->createNovel()->assertRedirectContains('/edit');

        Http::assertSentCount(1);

        $novel = Novel::query()->firstOrFail();

        $this->assertSame('sample value', $novel->title);
        $this->assertNotEmpty($novel->world_bible);
        $this->assertNotEmpty($novel->foundation);
        $this->assertSame(NovelGenerationStage::Plan->value, $novel->generation_stage);
    }

    public function test_a_missing_world_bible_is_accepted_after_exactly_one_request(): void
    {
        $withoutOptionalFields = $this->foundation();
        unset($withoutOptionalFields['world_bible']);

        Http::fake([
            self::URL => Http::sequence()
                ->push($this->completion((string) json_encode($withoutOptionalFields)), 200)
                ->push($this->completion((string) json_encode($this->foundation())), 200),
        ]);

        $this->createNovel()->assertRedirectContains('/edit');

        Http::assertSentCount(1);

        $contents = $this->sentContents();

        $this->assertCount(1, $contents);
        $this->assertStringNotContainsString('CORRECTION REQUIRED', $contents[0]);

        $novel = Novel::query()->firstOrFail();

        $this->assertSame('sample value', $novel->title);
        $this->assertSame(NovelGenerationStage::Plan->value, $novel->generation_stage);
    }

    public function test_a_response_without_a_title_fails_after_exactly_one_request_without_an_automatic_correction(): void
    {
        $unusable = ['sub_title' => 'A subtitle with no title'];

        Http::fake([
            self::URL => Http::sequence()
                ->push($this->completion((string) json_encode($unusable)), 200)
                ->push($this->completion((string) json_encode($this->foundation())), 200),
        ]);

        $this->createNovel();

        Http::assertSentCount(1);

        $contents = $this->sentContents();

        $this->assertCount(1, $contents);
        $this->assertStringNotContainsString('CORRECTION REQUIRED', $contents[0]);

        $novel = Novel::query()->sole();
        $this->assertSame(NovelGenerationStage::Foundation->value, $novel->generation_error_stage);
        $this->assertNull($novel->foundation);
    }

    public function test_an_explicit_second_click_can_generate_after_a_first_failure(): void
    {
        $unusable = ['sub_title' => 'A subtitle with no title'];

        Http::fake([
            self::URL => Http::sequence()
                ->push($this->completion((string) json_encode($unusable)), 200)
                ->push($this->completion((string) json_encode($this->foundation())), 200),
        ]);

        $response = $this->createNovel();
        $novel = Novel::query()->sole();
        $response->assertRedirect(route('back-office.novels.edit', $novel));
        $this->assertSame(NovelGenerationStage::Foundation->value, $novel->generation_error_stage);
        $this->assertSame(1, count(Http::recorded()));

        $this->continueGeneration($novel)->assertRedirectContains('/edit');
        $novel->refresh();

        $this->assertSame(2, count(Http::recorded()));

        $this->assertNotEmpty($novel->world_bible);
        $this->assertSame(NovelGenerationStage::Plan->value, $novel->generation_stage);
    }

    public function test_a_malformed_response_does_not_persist_foundation_data(): void
    {
        Http::fake([
            self::URL => Http::response($this->completion('{"title": "Truncated'), 200),
        ]);

        $response = $this->createNovel();
        $novel = Novel::query()->sole();

        $response->assertRedirect(route('back-office.novels.edit', $novel));
        $this->assertSame(NovelGenerationStage::Foundation->value, $novel->generation_error_stage);
        $this->assertNull($novel->foundation);
    }

    public function test_a_timeout_fails_after_exactly_one_request_and_is_reported_without_curl_details(): void
    {
        $this->fakeSuccessfulGeneration();
        $this->createNovel();

        $novel = Novel::query()->firstOrFail();
        $existingFoundation = $novel->foundation;

        $this->reopenStage($novel, NovelGenerationStage::Foundation);

        $rawCurl = 'cURL error 28: Operation timed out after 60009 milliseconds with 0 bytes received';
        $attempts = 0;

        Http::fake([
            self::URL => function () use ($rawCurl, &$attempts) {
                $attempts++;

                throw new RuntimeException($rawCurl, 28);
            },
        ]);

        $this->continueGeneration($novel);

        $this->assertSame(1, $attempts);

        $novel->refresh();

        $error = (string) $novel->generation_error;

        $this->assertSame(NovelHelper::STATUS_FAILED, $novel->status);
        $this->assertSame($existingFoundation, $novel->foundation);
        $this->assertStringNotContainsString('cURL', $error);
        $this->assertStringNotContainsString('60009', $error);
        $this->assertStringNotContainsString('ollama:11434', $error);
        $this->assertSame(NovelGenerationStage::Foundation->value, $novel->generation_error_stage);
        $this->assertNotEmpty($error);
    }

    public function test_a_timeout_is_logged_with_its_transport_detail(): void
    {
        config([
            'logging.channels.single' => ['driver' => 'single', 'path' => storage_path('logs/laravel.log'), 'level' => 'debug'],
        ]);

        Log::spy();

        Http::fake([
            self::URL => function () {
                throw new RuntimeException('cURL error 28: Operation timed out after 60009 milliseconds', 28);
            },
        ]);

        $this->createNovel();

        Log::shouldHaveReceived('error')
            ->withArgs(function (string $message, array $context): bool {
                return $message === 'AI transport failure.'
                    && str_contains((string) ($context['detail'] ?? ''), 'timed out');
            });

        Log::shouldHaveReceived('error')
            ->withArgs(function (string $message, array $context): bool {
                return $message === 'AI generation request failed.'
                    && ($context['timeout'] ?? 0) > 0;
            });
    }

    public function test_a_server_error_fails_after_exactly_one_request(): void
    {
        Http::fake([
            self::URL => Http::response(['error' => 'overloaded'], 503),
        ]);

        try {
            $this->service()->sendPostRequest(
                AiPromptGeneratorHelper::AI_PROMPT_NAME_FOUNDATION,
                self::URL,
                'test-model',
                'prompt',
            );

            $this->fail('Expected an Exception.');
        } catch (Exception $exception) {
            $this->assertSame(503, $exception->getCode());
            $this->assertSame(['error' => 'overloaded'], json_decode($exception->getMessage(), true));
        }

        Http::assertSentCount(1);
    }

    public function test_a_client_error_fails_after_exactly_one_request(): void
    {
        Http::fake([
            self::URL => Http::response(['error' => 'invalid token'], 401),
        ]);

        try {
            $this->service()->sendPostRequest(
                AiPromptGeneratorHelper::AI_PROMPT_NAME_FOUNDATION,
                self::URL,
                'test-model',
                'prompt',
            );

            $this->fail('Expected an Exception.');
        } catch (Exception $exception) {
            $this->assertSame(401, $exception->getCode());
            $this->assertSame(['error' => 'invalid token'], json_decode($exception->getMessage(), true));
        }

        Http::assertSentCount(1);
    }

    public function test_a_rate_limit_fails_after_exactly_one_request(): void
    {
        Http::fake([
            self::URL => Http::sequence()
                ->push(['error' => 'slow down'], 429)
                ->push($this->completion((string) json_encode($this->foundation())), 200),
        ]);

        try {
            $this->service()->sendPostRequest(
                AiPromptGeneratorHelper::AI_PROMPT_NAME_FOUNDATION,
                self::URL,
                'test-model',
                'prompt',
            );

            $this->fail('Expected an Exception.');
        } catch (Exception $exception) {
            $this->assertSame(429, $exception->getCode());
            $this->assertSame(['error' => 'slow down'], json_decode($exception->getMessage(), true));
        }

        Http::assertSentCount(1);
    }

    public function test_an_existing_valid_foundation_survives_a_failed_regeneration(): void
    {
        $this->fakeSuccessfulGeneration();

        $this->createNovel();

        $novel = Novel::query()->firstOrFail();

        $before = [
            'title' => $novel->title,
            'foundation' => $novel->foundation,
            'world_bible' => $novel->world_bible,
            'locations' => $novel->locations,
        ];

        $this->reopenStage($novel, NovelGenerationStage::Foundation);

        Http::fake([
            self::URL => Http::response($this->completion('{"title": "partial"'), 200),
        ]);

        $this->continueGeneration($novel);

        Http::assertSentCount(1);

        $novel->refresh();

        $this->assertSame($before['title'], $novel->title);
        $this->assertSame($before['foundation'], $novel->foundation);
        $this->assertSame($before['world_bible'], $novel->world_bible);
        $this->assertSame($before['locations'], $novel->locations);
        $this->assertSame(NovelHelper::STATUS_FAILED, $novel->status);
    }

    public function test_an_existing_valid_plan_chapter_survives_a_failed_regeneration(): void
    {
        $this->fakeSuccessfulGeneration();

        $this->createNovel();

        $novel = Novel::query()->firstOrFail();

        $this->continueGeneration($novel);

        $novel->refresh();

        $before = [
            'title' => $novel->title,
            'chapter_plan' => $novel->chapter_plan,
            'summaries' => $novel->novelChapters()->pluck('summery')->all(),
        ];

        $this->reopenStage($novel, NovelGenerationStage::Plan);

        Http::fake([
            self::URL => Http::response($this->completion('{"chapter_plan": '), 200),
        ]);

        $this->continueGeneration($novel);

        Http::assertSentCount(1);

        $novel->refresh();

        $this->assertSame($before['title'], $novel->title);
        $this->assertSame($before['chapter_plan'], $novel->chapter_plan);
        $this->assertSame($before['summaries'], $novel->novelChapters()->pluck('summery')->all());
        $this->assertSame(NovelHelper::STATUS_FAILED, $novel->status);
        $this->assertSame(NovelGenerationStage::Plan->value, $novel->generation_error_stage);
    }

    public function test_a_truncated_chapter_content_is_not_persisted(): void
    {
        $this->fakeAi([
            [$this->completion((string) json_encode($this->foundation())), 200],
            [$this->completion((string) json_encode($this->planChapter())), 200],
            [$this->completion('{"chapter_content": "The rain had not', 'length'), 200],
        ]);

        $this->createNovel();

        $novel = Novel::query()->firstOrFail();

        $this->continueGeneration($novel);
        $this->continueGeneration($novel);

        $this->assertSame(3, $this->requestCount);

        $novel->refresh();

        $this->assertSame(NovelHelper::STATUS_FAILED, $novel->status);
        $this->assertNull($novel->novelChapters()->firstOrFail()->content);
        $this->assertSame(NovelGenerationStage::Chapters->value, $novel->generation_error_stage);
    }

    public function test_a_failed_stage_does_not_advance_to_the_next_stage(): void
    {
        $this->fakeAi([
            [$this->completion((string) json_encode($this->foundation())), 200],
            [$this->completion('{"chapter_plan": '), 200],
        ]);

        $this->createNovel();

        $novel = Novel::query()->firstOrFail();

        $this->continueGeneration($novel);

        $this->assertSame(2, $this->requestCount);

        $novel->refresh();

        $this->assertSame(NovelGenerationStage::Plan->value, $novel->generation_stage);
        $this->assertSame(NovelGenerationStage::Plan->value, $novel->generation_error_stage);
        $this->assertFalse($novel->novelChapters()->exists());
        $this->assertSame(NovelHelper::STATUS_FAILED, $novel->status);
    }

    public function test_the_plan_chapter_request_carries_the_persisted_foundation(): void
    {
        $this->fakeSuccessfulGeneration();

        $this->createNovel();

        $novel = Novel::query()->firstOrFail();

        $this->continueGeneration($novel);

        $this->continueGeneration($novel);

        $contents = $this->sentContents();

        $this->assertCount(3, $contents);
        $this->assertStringContainsString('WORLD BIBLE', $contents[1]);
        $this->assertStringContainsString('CHARACTERS', $contents[1]);
        $this->assertStringContainsString('sample value', $contents[1]);

        $novel->refresh();

        $this->assertSame(NovelHelper::STATUS_COMPLETE, $novel->status);
        $this->assertSame(self::CHAPTER_CONTENT, $novel->novelChapters()->first()->content);
    }

    public function test_opening_an_existing_novel_issues_no_ai_request(): void
    {
        $novel = $this->existingNovelWithFoundation();

        Http::fake();

        $this->actingAs($this->user)
            ->get(route('back-office.novels.edit', $novel->slug), [
                'X-Inertia' => 'true',
                'X-Inertia-Version' => 'v'.now()->format('dmY'),
            ])
            ->assertOk();

        foreach (Http::recorded() as $pair) {
            $this->assertStringNotContainsString('ollama:11434', $pair[0]->url());
        }
    }

    private function service(): OllamaService
    {
        return app(OllamaService::class);
    }

    private function fakeSuccessfulGeneration(): void
    {
        $this->fakeAi([
            [$this->completion((string) json_encode($this->foundation())), 200],
            [$this->completion((string) json_encode($this->planChapter())), 200],
            [$this->completion((string) json_encode(['chapter_content' => self::CHAPTER_CONTENT])), 200],
        ]);
    }

    private function fakeAi(array $responses): void
    {
        $this->requestCount = 0;

        Http::fake(function () use ($responses) {
            $index = $this->requestCount;
            $this->requestCount++;

            if (! array_key_exists($index, $responses)) {
                return Http::response([
                    'error' => sprintf('Unexpected AI request %d: no fake response remains.', $index + 1),
                ], 599);
            }

            return Http::response($responses[$index][0], $responses[$index][1]);
        });
    }

    private function reopenStage(Novel $novel, NovelGenerationStage $stage): void
    {
        $novel->generation_stage = $stage->value;
        $novel->status = NovelHelper::STATUS_ONGOING;
        $novel->save();
    }

    private function sentContents(): array
    {
        $contents = [];

        foreach (Http::recorded() as [$request, $response]) {
            $contents[] = $request->data()['prompt'];
        }

        return $contents;
    }

    private function existingNovelWithFoundation(): Novel
    {
        $foundation = $this->foundation();

        $novel = new Novel;

        $novel->title = $foundation['title'];
        $novel->sub_title = $foundation['sub_title'];
        $novel->ai_brain_id = DB::table('ai_brains')->value('id');
        $novel->idea = 'A story about a drowned archive.';
        $novel->status = NovelHelper::STATUS_ONGOING;
        $novel->created_by_id = $this->user->id;
        $novel->generation_stage = NovelGenerationStage::Plan->value;
        $novel->foundation = $foundation['novel_foundation'];
        $novel->characters = $foundation['characters'];
        $novel->world_bible = $foundation['world_bible'];
        $novel->locations = $foundation['locations'];
        $novel->factions = $foundation['factions'];
        $novel->creatures = $foundation['creatures'];
        $novel->systems = $foundation['systems'];
        $novel->timeline = $foundation['timeline'];

        $novel->save();

        return $novel;
    }

    private function createNovel()
    {
        return $this->actingAs($this->user)->post(route('back-office.novels.create.generate'), $this->payload());
    }

    private function continueGeneration(Novel $novel)
    {
        return $this->actingAs($this->user)->patch(route('back-office.novels.generate', $novel->slug));
    }

    private function completion(string $content, string $finishReason = 'stop'): array
    {
        return [
            'response' => $content,
            'done' => true,
            'done_reason' => $finishReason,
        ];
    }

    private function payload(): array
    {
        return [
            'ai_brain_id' => DB::table('ai_brains')->value('id'),
            'idea' => 'A story about a drowned archive.',
        ];
    }

    private function foundation(): array
    {
        return self::validPayloadOf(AiPromptGeneratorHelper::AI_PROMPT_NAME_FOUNDATION);
    }

    private function planChapter(): array
    {
        $payload = self::validPayloadOf(AiPromptGeneratorHelper::AI_PROMPT_NAME_PLAN_CHAPTER);

        $payload['chapter_plan'][0]['chapter_number'] = 1;
        $payload['chapter_summaries'][0]['chapter_number'] = 1;

        return $payload;
    }
}
