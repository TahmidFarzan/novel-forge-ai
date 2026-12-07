<?php

namespace App\Services\BackOffice;

use App\Helpers\AiPromptGeneratorHelper;
use App\Models\AiPrompt;
use Exception;

class NovelPromptBuilder
{
    public const DEFAULT_LANGUAGE_INSTRUCTION = "Write every value in the language of the user's idea. If the user's idea does not clearly indicate a language, use English.";

    public function build(AiPrompt $aiPrompt, array $context, ?int $maxOutputTokens = null): string
    {
        return $this->render(
            (string) $aiPrompt->prompt,
            (string) $aiPrompt->name,
            $context,
            $maxOutputTokens,
        );
    }

    public function buildFromPrompt(string $prompt, string $promptName, array $context, ?int $maxOutputTokens = null): string
    {
        return $this->render($prompt, $promptName, $context, $maxOutputTokens);
    }

    private function render(string $prompt, string $promptName, array $context, ?int $maxOutputTokens): string
    {
        $isFoundation = $promptName === AiPromptGeneratorHelper::AI_PROMPT_NAME_FOUNDATION;

        if ($isFoundation) {
            $context['idea'] = (string) ($context['idea'] ?? '');

            if (! array_key_exists('language_instruction', $context)) {
                $context['language_instruction'] = self::DEFAULT_LANGUAGE_INSTRUCTION;
            }
        }

        $unresolved = $this->unresolvedPlaceholders($prompt, $context);

        if ($unresolved !== []) {
            throw new Exception(sprintf(
                'The [%s] prompt still contains unresolved placeholders: %s.',
                $promptName,
                implode(', ', $unresolved),
            ));
        }

        $hasIdeaPlaceholder = (bool) preg_match('/\{\{\s*idea\s*\}\}/', $prompt);
        $rendered = $this->replacePlaceholders($prompt, $context);

        if ($isFoundation && ! $hasIdeaPlaceholder) {
            $rendered = rtrim($rendered)."\n\n".$this->ideaExtension((string) $context['idea']);
        }

        if ($isFoundation) {
            $languageInstruction = $this->stringify($context['language_instruction']);

            if ($languageInstruction !== '' && ! str_contains($rendered, $languageInstruction)) {
                $rendered = rtrim($rendered)."\n\n".$languageInstruction;
            }
        }

        return AiPromptGeneratorHelper::applyMaxOutputTokenInstruction($rendered, $maxOutputTokens);
    }

    private function unresolvedPlaceholders(string $prompt, array $context): array
    {
        preg_match_all('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', $prompt, $matches);

        return array_values(array_filter(
            array_unique($matches[1] ?? []),
            fn (string $name) => ! array_key_exists($name, $context),
        ));
    }

    private function replacePlaceholders(string $prompt, array $context): string
    {
        return preg_replace_callback(
            '/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/',
            function (array $matches) use ($context): string {
                $key = $matches[1];

                return array_key_exists($key, $context)
                    ? $this->stringify($context[$key])
                    : $matches[0];
            },
            $prompt,
        ) ?? $prompt;
    }

    private function stringify(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function ideaExtension(string $idea): string
    {
        return "==================================================\n"
            ."EXTENSION — USER IDEA\n"
            ."==================================================\n\n"
            ."The user supplied the following idea.\n"
            ."Treat it as the primary creative brief and expand it.\n\n"
            ."<idea>\n"
            .$idea."\n"
            .'</idea>';
    }
}
