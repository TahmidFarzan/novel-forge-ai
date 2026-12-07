<?php

namespace App\Helpers;

use Illuminate\Support\Str;

class SeederHelper
{
    public static function aiBrains()
    {
        $configBrains = config('ai-brain.ai-brains', []);

        return collect($configBrains)->map(function ($brain, $key) {

            return (object) [
                'key' => $key,
                'name' => $brain['name'] ?? null,
                'model' => $brain['model'] ?? null,
                'provider' => $brain['provider'] ?? null,
                'output_type' => $brain['output_type'] ?? [],
                'api_url' => $brain['api_url'] ?? null,
                'brief' => $brain['brief'] ?? null,
                'focus' => $brain['focus'] ?? null,
                'context_window' => $brain['context_window'] ?? null,
                'average_latency' => $brain['average_latency'] ?? null,
                'minimum_wait_time' => $brain['minimum_wait_time'] ?? null,
                'timeout_seconds' => $brain['timeout_seconds'] ?? null,
                'max_output_tokens' => $brain['max_output_tokens'] ?? null,
            ];

        });
    }

    public static function aiPrompts()
    {
        return collect([

            (object) [
                'name' => AiPromptGeneratorHelper::AI_PROMPT_NAME_FOUNDATION,
                'code' => Str::studly(AiPromptGeneratorHelper::AI_PROMPT_NAME_FOUNDATION),
                'prompt' => AiPromptGeneratorHelper::foundationPrompt(),
            ],

            (object) [
                'name' => AiPromptGeneratorHelper::AI_PROMPT_NAME_PLAN_CHAPTER,
                'code' => Str::studly(AiPromptGeneratorHelper::AI_PROMPT_NAME_PLAN_CHAPTER),
                'prompt' => AiPromptGeneratorHelper::planChapterPrompt(),
            ],

            (object) [
                'name' => AiPromptGeneratorHelper::AI_PROMPT_NAME_CHAPTER_CONTENT,
                'code' => Str::studly(AiPromptGeneratorHelper::AI_PROMPT_NAME_CHAPTER_CONTENT),
                'prompt' => AiPromptGeneratorHelper::chapterContentPrompt(),
            ],

        ]);
    }

    public static function aiBrainOutputTypes()
    {
        return collect([
            (object) [
                'name' => 'Image',
                'code' => 'Image',
                'brief' => 'AI output type that generates image content.',
            ],

            (object) [
                'name' => 'Text',
                'code' => 'Text',
                'brief' => 'AI output type that generates text content.',
            ],
        ]);
    }
}
