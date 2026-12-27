<?php

namespace App\Helpers;

use Illuminate\Support\Str;

class SeederHelper
{
    public static function aiBrains()
    {
        return collect([
            (object) [
                'name'              => 'Ollama: Qwen3 4B Q4',
                'model'             => 'qwen3:4b',
                'provider'          => 'Ollama',
                'output_type'       => ['text'],
                'api_url'           => 'http://localhost:11434',
                'brief'             => 'Local Ollama writing model for story generation, chapter writing and structured generation.',
                'focus'             => 'Story writing, creative writing, long-form chapter content, structured generation',
                'context_window'    => 32768,
                'average_latency'   => 12.00,
                'minimum_wait_time' => 0,
                'timeout_seconds'   => 600,
                'max_output_tokens' => 8192,
            ],
        ]);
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
