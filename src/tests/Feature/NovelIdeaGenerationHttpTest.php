<?php

namespace Tests\Feature;

use App\Enums\NovelGenerationStage;
use App\Helpers\NovelHelper;
use App\Models\AiBrain;
use App\Models\AiPrompt;
use App\Models\Novel;
use App\Models\User;
use App\Services\BackOffice\NovelGenerationStateService;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesNovelFixtures;
use Tests\TestCase;

class NovelIdeaGenerationHttpTest extends TestCase
{
    use UsesNovelFixtures;

    private const ENDPOINT = 'http://ollama.test:11434/api/generate';

    private const IDEA = 'A mapmaker discovers a library that can redraw the coast.';

    private AiBrain $brain;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNovelFixtures();

        $this->owner = User::factory()->create(['is_super_admin' => true]);
        $this->owner->setRelation('userPermissions', collect());
        $this->owner->setRelation('profileImage', null);
        $this->actingAs($this->owner);

        $this->brain = AiBrain::factory()->create([
            'api_url' => 'http://ollama.test:11434',
            'created_by_id' => $this->owner->id,
        ]);

        foreach ([
            'Foundation' => 'Develop this idea: {{idea}}',
            'Plan Chapter' => 'Plan this story: {{foundation}}',
            'Chapter Content' => 'Write this chapter: {{chapter_plan_entry}}. {{language}}',
        ] as $name => $prompt) {
            AiPrompt::factory()->create(['name' => $name, 'prompt' => $prompt, 'created_by_id' => $this->owner->id]);
        }

        $this->primeAiBrainAvailability();
    }

    #[DataProvider('invalidInputs')]
    public function test_creation_validates_idea_and_ai_brain(array $overrides, string $field): void
    {
        $payload = array_filter(array_replace($this->payload(), $overrides), fn ($value) => $value !== null);

        $this->postJson(route('back-office.novels.create.generate'), $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('novels', 0);
        Http::assertNothingSent();
    }

    public static function invalidInputs(): array
    {
        return [
            'missing idea' => [['idea' => null], 'idea'],
            'non-string idea' => [['idea' => ['nested']], 'idea'],
            'empty idea' => [['idea' => ''], 'idea'],
            'short idea' => [['idea' => 'A map'], 'idea'],
            'long idea' => [['idea' => str_repeat('a', 20001)], 'idea'],
            'missing brain' => [['ai_brain_id' => null], 'ai_brain_id'],
            'non-integer brain' => [['ai_brain_id' => 'wrong'], 'ai_brain_id'],
            'unknown brain' => [['ai_brain_id' => 9999], 'ai_brain_id'],
            'legacy brief only' => [['idea' => null, 'additional_information' => self::IDEA], 'idea'],
        ];
    }

    public function test_create_page_exposes_pending_state_and_ai_brain_choices(): void
    {
        $this->inertiaPage(route('back-office.novels.create'))
            ->assertJsonPath('props.generationState', app(NovelGenerationStateService::class)->state(new Novel))
            ->assertJsonPath('props.aiBrains.items.0.id', $this->brain->id);
    }

    public function test_creation_persists_the_idea_and_ignores_legacy_metadata(): void
    {
        $initialState = null;
        Novel::created(function (Novel $created) use (&$initialState) {
            $initialState = [$created->status, $created->generation_stage];
        });

        Http::fake([
            self::ENDPOINT => Http::response($this->completion([
                'title' => 'The Mapmaker',
                'novel_foundation' => ['setting' => 'An uncharted coast'],
            ])),
        ]);

        $response = $this->post(route('back-office.novels.create.generate'), $this->payload() + [
            'audience_id' => 9999,
            'language_id' => 9999,
            'novel_type_id' => 9999,
            'genre_ids' => [9999],
            'additional_information' => 'Legacy brief should be ignored.',
        ]);

        $novel = Novel::query()->sole();
        $response->assertRedirect(route('back-office.novels.edit', ['slug' => $novel->slug, 'auto' => 1]));

        $this->assertSame([NovelHelper::STATUS_PENDING, NovelGenerationStage::Foundation->value], $initialState);
        $this->assertSame(self::IDEA, $novel->idea);
        $this->assertSame($this->brain->id, $novel->aiBrain->id);
        $this->assertSame(NovelGenerationStage::Plan->value, $novel->generation_stage);

        Http::assertSent(fn ($request) => str_contains($request['prompt'], self::IDEA)
            && ! str_contains($request['prompt'], 'Legacy brief should be ignored.'));
        Http::assertSentCount(1);
    }

    public function test_failed_foundation_redirects_to_edit_with_persisted_error_and_can_be_retried(): void
    {
        Http::fake([self::ENDPOINT => Http::sequence()
            ->push(['response' => 'invalid JSON', 'done' => true])
            ->push($this->completion(['title' => 'The Mapmaker', 'novel_foundation' => ['setting' => 'A coast']]))]);

        $response = $this->post(route('back-office.novels.create.generate'), $this->payload());
        $novel = Novel::query()->sole();
        $edit = route('back-office.novels.edit', $novel);
        $response->assertRedirect($edit)->assertSessionHas('flash_message.status', 'error');

        $this->assertSame(NovelHelper::STATUS_FAILED, $novel->status);
        $this->assertSame(NovelGenerationStage::Foundation->value, $novel->generation_error_stage);
        $this->assertNotEmpty($novel->generation_error);
        $this->assertEditState($novel);

        $this->patch(route('back-office.novels.generate', $novel))
            ->assertRedirect(route('back-office.novels.edit', ['slug' => $novel->slug, 'auto' => 1]));

        $this->assertSame(NovelGenerationStage::Plan->value, $novel->refresh()->generation_stage);
        $this->assertNull($novel->generation_error);
    }

    public function test_stop_preserves_the_stage_and_resume_through_completion_redirects_to_the_index(): void
    {
        Http::fake([self::ENDPOINT => Http::sequence()
            ->push($this->completion(['chapter_plan' => [['chapter_number' => 1, 'title' => 'The Map']]]))
            ->push($this->completion(['chapter_content' => 'The waves drew a new coastline.']))]);

        $novel = $this->novelAtPlan();
        $this->patch(route('back-office.novels.stop', $novel))
            ->assertRedirect(route('back-office.novels.edit', $novel));
        $this->assertSame(NovelHelper::STATUS_STOPPED, $novel->refresh()->status);
        $this->assertSame(NovelGenerationStage::Plan->value, $novel->generation_stage);
        $this->assertEditState($novel);
        Http::assertNothingSent();

        $this->patch(route('back-office.novels.generate', $novel))
            ->assertRedirect(route('back-office.novels.edit', ['slug' => $novel->slug, 'auto' => 1]));
        $this->assertSame(NovelGenerationStage::Chapters->value, $novel->refresh()->generation_stage);
        $this->assertEditState($novel);

        $this->patch(route('back-office.novels.generate', $novel))
            ->assertRedirect(route('back-office.novels.index'));
        $this->assertSame(NovelGenerationStage::Complete->value, $novel->refresh()->generation_stage);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => str_contains($request['prompt'], 'Use the language of the novel foundation')
            && str_contains($request['prompt'], 'use English')
            && ! str_contains($request['prompt'], '{{language}}'));
    }

    public function test_an_unauthorized_user_cannot_create_edit_generate_or_stop(): void
    {
        $novel = $this->novelAtPlan();
        $user = User::factory()->create();
        $user->setRelation('userPermissions', collect());
        $user->setRelation('profileImage', null);
        $this->actingAs($user);

        $this->post(route('back-office.novels.create.generate'), $this->payload())->assertForbidden();
        $this->get(route('back-office.novels.edit', $novel))->assertForbidden();
        $this->patch(route('back-office.novels.generate', $novel))->assertForbidden();
        $this->patch(route('back-office.novels.stop', $novel))->assertForbidden();

        $this->assertDatabaseCount('novels', 1);
        $this->assertSame(NovelHelper::STATUS_ONGOING, $novel->refresh()->status);
        Http::assertNothingSent();
    }

    private function assertEditState(Novel $novel): void
    {
        $state = app(NovelGenerationStateService::class)->state($novel);

        $this->inertiaPage(route('back-office.novels.edit', $novel))
            ->assertJsonPath('component', 'back-office/novels/Create')
            ->assertJsonPath('props.novel.slug', $novel->slug)
            ->assertJsonPath('props.generationState', $state)
            ->assertJsonMissingPath('props.novel.generation_steps');
    }

    private function inertiaPage(string $url): TestResponse
    {
        return $this->get($url, [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => 'v'.now()->format('dmY'),
        ])->assertOk();
    }

    private function payload(): array
    {
        return ['idea' => self::IDEA, 'ai_brain_id' => $this->brain->id];
    }

    private function novelAtPlan(): Novel
    {
        return Novel::query()->create($this->payload() + [
            'title' => 'The Mapmaker',
            'sub_title' => '',
            'created_by_id' => $this->owner->id,
            'foundation' => ['setting' => 'A coast'],
            'generation_stage' => NovelGenerationStage::Plan->value,
            'status' => NovelHelper::STATUS_ONGOING,
        ]);
    }

    private function completion(array $data): array
    {
        return ['response' => json_encode($data, JSON_THROW_ON_ERROR), 'done' => true];
    }
}
