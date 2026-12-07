<?php

namespace Tests\Feature;

use App\Enums\NovelGenerationStage;
use App\Helpers\AiPromptGeneratorHelper;
use App\Helpers\SeederHelper;
use App\Models\AiPrompt;
use App\Models\User;
use Database\Seeders\AiPromptSeeder;
use Database\Seeders\AiPromptSyncSeeder;
use Illuminate\Support\Str;
use Tests\Concerns\UsesNovelFixtures;
use Tests\TestCase;

class AiPromptSyncSeederTest extends TestCase
{
    use UsesNovelFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNovelFixtures();

        User::factory()->create(['is_super_admin' => true]);
    }

    public function test_it_creates_exactly_the_three_generation_prompts(): void
    {
        $this->seed(AiPromptSyncSeeder::class);

        $this->assertSame(3, AiPrompt::query()->count());

        $this->assertDatabaseHas('ai_prompts', [
            'name' => AiPromptGeneratorHelper::AI_PROMPT_NAME_PLAN_CHAPTER,
            'code' => 'PlanChapter',
            'prompt' => AiPromptGeneratorHelper::planChapterPrompt(),
        ]);
    }

    public function test_initial_seeding_can_repeat_without_replacing_existing_prompts(): void
    {
        $this->seed(AiPromptSeeder::class);
        $foundation = AiPrompt::query()->where('code', 'Foundation')->sole();
        $foundation->update(['prompt' => 'Operator-owned Foundation prompt']);

        $this->seed(AiPromptSeeder::class);

        $this->assertSame('Operator-owned Foundation prompt', $foundation->refresh()->prompt);
        $this->assertSame(
            ['ChapterContent', 'Foundation', 'PlanChapter'],
            AiPrompt::query()->orderBy('code')->pluck('code')->all(),
        );
    }

    public function test_the_stored_code_stays_derived_from_the_prompt_name(): void
    {
        $this->seed(AiPromptSyncSeeder::class);

        $prompt = AiPrompt::query()
            ->where('name', AiPromptGeneratorHelper::AI_PROMPT_NAME_PLAN_CHAPTER)
            ->firstOrFail();

        $this->assertSame(Str::studly($prompt->name), $prompt->code);
        $this->assertSame('PlanChapter', $prompt->code);
    }

    public function test_it_updates_the_stored_prompt_text(): void
    {
        $this->seed(AiPromptSyncSeeder::class);

        $prompt = AiPrompt::query()->where('name', AiPromptGeneratorHelper::AI_PROMPT_NAME_FOUNDATION)->firstOrFail();

        $prompt->update(['prompt' => 'stale prompt text']);

        $this->seed(AiPromptSyncSeeder::class);

        $this->assertSame(
            AiPromptGeneratorHelper::foundationPrompt(),
            $prompt->fresh()->prompt,
        );
    }

    public function test_it_preserves_prompt_ids(): void
    {
        $this->seed(AiPromptSyncSeeder::class);

        $before = AiPrompt::query()->pluck('id', 'name')->all();

        $this->seed(AiPromptSyncSeeder::class);

        $this->assertSame($before, AiPrompt::query()->pluck('id', 'name')->all());
    }

    public function test_it_does_not_delete_prompts_that_are_not_in_the_helper(): void
    {
        $this->seed(AiPromptSyncSeeder::class);

        AiPrompt::factory()->create([
            'name' => 'Custom Operator Prompt',
            'code' => 'CustomOperatorPrompt',
            'prompt' => 'hand written',
        ]);

        $this->seed(AiPromptSyncSeeder::class);

        $this->assertDatabaseHas('ai_prompts', [
            'name' => 'Custom Operator Prompt',
            'prompt' => 'hand written',
        ]);
    }

    public function test_every_synchronised_prompt_carries_its_output_contract(): void
    {
        $this->seed(AiPromptSyncSeeder::class);

        foreach (AiPrompt::query()->get() as $prompt) {
            $this->assertStringContainsString('OUTPUT CONTRACT', $prompt->prompt, $prompt->name);
        }
    }

    public function test_the_code_owned_stages_follow_pipeline_order(): void
    {
        $this->assertSame(
            ['foundation', 'plan', 'chapters', 'complete'],
            array_column(NovelGenerationStage::cases(), 'value'),
        );
    }

    public function test_the_seeded_prompt_codes_match_the_helper(): void
    {
        $this->seed(AiPromptSyncSeeder::class);

        $this->assertEqualsCanonicalizing(
            SeederHelper::aiPrompts()->pluck('code')->all(),
            AiPrompt::query()->pluck('code')->all(),
        );
    }
}
