<?php

namespace Tests\Feature;

use App\Helpers\AiPromptGeneratorHelper;
use App\Models\AiPrompt;
use App\Services\BackOffice\NovelPromptBuilder;
use App\Services\BackOffice\OllamaService;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NovelPromptBuilderTest extends TestCase
{
    public function test_foundation_replaces_idea_once_and_includes_default_language_and_token_budget(): void
    {
        $idea = "A map of a submerged city.\nA missing navigator.";
        $prompt = new AiPrompt([
            'name' => AiPromptGeneratorHelper::AI_PROMPT_NAME_FOUNDATION,
            'prompt' => 'Develop {{ idea }}. Rules: {{language_instruction}}',
        ]);

        $rendered = app(NovelPromptBuilder::class)->build($prompt, ['idea' => $idea], 768);

        $this->assertSame(1, substr_count($rendered, $idea));
        $this->assertStringNotContainsString('EXTENSION — USER IDEA', $rendered);
        $this->assertStringContainsString(NovelPromptBuilder::DEFAULT_LANGUAGE_INSTRUCTION, $rendered);
        $this->assertStringContainsString('Maximum output tokens: 768.', $rendered);
    }

    public function test_foundation_adds_the_named_extension_when_the_template_has_no_idea_placeholder(): void
    {
        $rendered = app(NovelPromptBuilder::class)->buildFromPrompt(
            'Build the story foundation.',
            OllamaService::PROMPT_FOUNDATION,
            ['idea' => 'The archive opens at midnight.'],
        );

        $this->assertSame(1, substr_count($rendered, 'EXTENSION — USER IDEA'));
        $this->assertStringContainsString("<idea>\nThe archive opens at midnight.\n</idea>", $rendered);
    }

    public function test_unresolved_template_placeholders_are_reported(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('unresolved placeholders: required_outline');

        app(NovelPromptBuilder::class)->buildFromPrompt('Use {{required_outline}}.', OllamaService::PROMPT_PLAN_CHAPTER, []);
    }

    public function test_foundation_does_not_append_category_instructions_from_extra_context(): void
    {
        $rendered = app(NovelPromptBuilder::class)->buildFromPrompt(
            AiPromptGeneratorHelper::foundationPrompt(),
            OllamaService::PROMPT_FOUNDATION,
            [
                'idea' => 'An original maritime mystery.',
                'genre_prompt_instruction' => 'UNWANTED_GENRE_CONTEXT',
                'audience_instruction' => 'UNWANTED_AUDIENCE_CONTEXT',
                'novel_type_instruction' => 'UNWANTED_TYPE_CONTEXT',
            ],
        );

        $this->assertStringContainsString('Infer the genre, setting, tone, characters, themes, and intended audience', $rendered);
        $this->assertStringNotContainsString('UNWANTED_', $rendered);
    }

    #[DataProvider('continuationPrompts')]
    public function test_continuation_prompts_render_context_without_a_foundation_idea_extension(string $code): void
    {
        $rendered = app(NovelPromptBuilder::class)->buildFromPrompt(
            'Use {{foundation}}.',
            $code,
            ['foundation' => ['setting' => 'The island'], 'idea' => 'A separate idea'],
        );

        $this->assertSame('Use {"setting":"The island"}.', $rendered);
        $this->assertStringNotContainsString('EXTENSION — USER IDEA', $rendered);
    }

    public static function continuationPrompts(): array
    {
        return [[OllamaService::PROMPT_PLAN_CHAPTER], [OllamaService::PROMPT_CHAPTER_CONTENT]];
    }
}
