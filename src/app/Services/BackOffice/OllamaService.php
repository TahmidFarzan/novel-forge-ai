<?php

namespace App\Services\BackOffice;

use App\Helpers\AiPromptGeneratorHelper;
use App\Models\AiBrain;
use App\Models\AiPrompt;
use App\Models\Novel;
use App\Models\NovelChapter;
use App\Support\PromptContextEncoder;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

class OllamaService
{
    public const string PROMPT_FOUNDATION = 'Foundation';

    public const string PROMPT_PLAN_CHAPTER = 'PlanChapter';

    public const string PROMPT_CHAPTER_CONTENT = 'ChapterContent';

    public const int DEFAULT_HTTP_TIMEOUT_SECONDS = 600;

    public const int DEFAULT_API_CONNECT_TIMEOUT_SECONDS = 10;

    public const bool AI_RUNNER_THINK = false;

    public const string AI_RUNNER_KEEP_ALIVE = '5m';

    public const int MAX_FENCE_UNWRAP_DEPTH = 2;

    public const int EXECUTION_TIME_MARGIN = 30;

    protected NovelPromptBuilder $novelPromptBuilder;

    public function __construct(NovelPromptBuilder $novelPromptBuilder, private AiPromptService $aiPromptService)
    {
        $this->novelPromptBuilder = $novelPromptBuilder;
    }

    public function generateForNovel(string $promptCode, Novel $novel, array $inputs): array
    {
        $brain = $novel->aiBrain;

        $apiUrl = trim((string) $brain->api_url) ?? '';
        $model = trim((string) $brain->model) ?? '';
        $timeout = (int) $brain->timeout_seconds ?? 0;
        $maxOutputTokens = $brain->max_output_tokens ?? null;


        return $this->generate(
            $promptCode,
            $apiUrl,
            $model,
            $this->aiPromptService->findByCode($promptCode),
            $inputs,
            $maxOutputTokens,
            $timeout,
        );
    }

    public function generate(string $promptCode, string $url, string $model, AiPrompt|string $aiPrompt, array $inputs, ?int $maxOutputTokens = null, ?int $timeout = null): array
    {
        $prompt = $aiPrompt instanceof AiPrompt ? (string) $aiPrompt->prompt : $aiPrompt;
        $fullPrompt = $this->novelPromptBuilder->buildFromPrompt($prompt, $promptCode, $inputs, $maxOutputTokens);

        return $this->sendPostRequest($promptCode, $url, $model, $fullPrompt, $maxOutputTokens, $timeout);
    }

    public function sendPostRequest(string $promptCode, string $url, string $model, mixed $data = null, ?int $maxOutputTokens = null, ?int $timeout = null): array
    {
        $requestTimeout = $this->resolveTimeout($timeout);

        set_time_limit($requestTimeout + self::EXECUTION_TIME_MARGIN);

        $payload = $this->buildPayload($model, $data, $maxOutputTokens);

        try {
            if ($url === '') {
                Log::error('AI generation request failed. Url not exit.');
            }

            if ($model === '') {
                Log::error('AI generation request failed. Ai model not exit.');
            }

            if ($timeout < 1) {
                Log::error('AI generation request failed. Timeout less then 1.');
            }

            if ($maxOutputTokens < 1) {
                Log::error('AI generation request failed. Maxout more then limit.');
            }
            $response = $this->post($promptCode, rtrim($url, '/'), $payload, $requestTimeout);
        } catch (Exception $exception) {
            Log::error('AI generation request failed.', [
                'prompt' => $promptCode,
                'model' => $model,
                'timeout' => $requestTimeout,
                'exception' => $exception::class,
                'reason' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        return $this->aiResponseFormats($promptCode, $response);
    }

    public function resolveTimeout(?int $timeout): int
    {
        return max(1, $timeout ?? self::DEFAULT_HTTP_TIMEOUT_SECONDS);
    }

    public function sendGetRequest(string $url, array $params = [], ?int $timeout = null): array
    {
        $response = Http::connectTimeout(self::DEFAULT_API_CONNECT_TIMEOUT_SECONDS)
            ->timeout($timeout ?? self::DEFAULT_HTTP_TIMEOUT_SECONDS)
            ->acceptJson()
            ->get(
                rtrim($url, '/'),
                $params
            );

        if (! $response->successful()) {
            Log::error('AI provider responded with an error.', [
                'status' => $response->status(),
                'excerpt' => (string) $response->body(),
            ]);

            throw new Exception($response->body(), $response->status());
        }

        return $response->json();
    }

    public function foundationInputs(array $inputs): array
    {
        return [
            'idea' => (string) ($inputs['idea'] ?? ''),
            'language_instruction' => (string) ($inputs['language_instruction'] ?? NovelPromptBuilder::DEFAULT_LANGUAGE_INSTRUCTION),
        ];
    }

    public function planChapterInputs(Novel $novel): array
    {
        return [
            'foundation' => PromptContextEncoder::encode($novel->foundation ?? []),
            'characters' => PromptContextEncoder::encode($novel->characters ?? []),
            'world_bible' => PromptContextEncoder::encode($novel->world_bible ?? []),
            'locations' => PromptContextEncoder::encode($novel->locations ?? []),
            'factions' => PromptContextEncoder::encode($novel->factions ?? []),
            'creatures' => PromptContextEncoder::encode($novel->creatures ?? []),
            'systems' => PromptContextEncoder::encode($novel->systems ?? []),
            'timeline' => PromptContextEncoder::encode($novel->timeline ?? []),
        ];
    }

    public function chapterContentInputs(Novel $novel, NovelChapter $novelChapter): array
    {
        $chapterPlanEntry = $this->findChapterPlanEntry($novel, $novelChapter);
        $scenePlans = $this->chapterScenePlans($novel, $chapterPlanEntry);
        $dialoguePlans = $this->chapterDialoguePlans($novel, $scenePlans);

        return [
            'language' => 'Use the language of the novel foundation. If it does not clearly indicate a language, use English.',
            'foundation' => PromptContextEncoder::encode($novel->foundation ?? []),
            'characters' => PromptContextEncoder::encode($novel->characters ?? []),
            'world_bible' => PromptContextEncoder::encode($novel->world_bible ?? []),
            'story_structure' => PromptContextEncoder::encode($novel->story_structure ?? []),
            'twists_and_foreshadowing' => PromptContextEncoder::encode($novel->twists_and_foreshadowing ?? []),
            'chapter_summary' => (string) ($novelChapter->summery ?? ''),
            'chapter_plan_entry' => PromptContextEncoder::encode($chapterPlanEntry ?? []),
            'scene_plans' => PromptContextEncoder::encode($scenePlans ?? []),
            'dialogue_plans' => PromptContextEncoder::encode($dialoguePlans ?? []),
        ];
    }

    public function aiResponseFormats(string $promptCode, mixed $apiResponse): array
    {
        $content = $this->messageContent($promptCode, $apiResponse);
        $decoded = $this->decodeJsonObject($content, $promptCode);

        return match ($promptCode) {
            self::PROMPT_FOUNDATION => $this->foundationResponseFormat($decoded),
            self::PROMPT_PLAN_CHAPTER, AiPromptGeneratorHelper::AI_PROMPT_NAME_PLAN_CHAPTER => $this->planChapterResponseFormat($decoded),
            self::PROMPT_CHAPTER_CONTENT, AiPromptGeneratorHelper::AI_PROMPT_NAME_CHAPTER_CONTENT => $this->chapterContentResponseFormat($decoded),
            default => throw new Exception("Unknown AI prompt code [{$promptCode}]."),
        };
    }

    private function messageContent(string $promptCode, mixed $apiResponse): string
    {
        if (! is_array($apiResponse)) {
            throw new UnexpectedValueException('The AI response was not usable for this step. The provider response was not a JSON object.');
        }

        $content = data_get($apiResponse, 'choices.0.message.content');
        if (! is_string($content) || trim($content) === '') {
            $content = data_get($apiResponse, 'message.content');
        }

        if (! is_string($content) || trim($content) === '') {
            throw new UnexpectedValueException('The AI response was not usable for this step. The provider response contained no message content.');
        }

        $finishReason = data_get($apiResponse, 'choices.0.finish_reason');
        if ($finishReason === null) {
            $finishReason = data_get($apiResponse, 'done_reason');
        }

        if (in_array($finishReason, ['length', 'max_tokens', 'limit'], true)) {
            Log::error('AI response was truncated by the provider.', [
                'prompt' => $promptCode,
                'finish_reason' => $finishReason,
                'content' => $content,
            ]);

            throw new UnexpectedValueException('The AI response was cut off before it was complete. Retry.');
        }

        return $content;
    }

    private function decodeJsonObject(string $content, string $promptCode): array
    {
        $normalized = $this->normalizeJsonText($content);
        $decoded = json_decode($normalized, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            Log::error('AI response was not valid JSON.', ['prompt' => $promptCode, 'error' => json_last_error_msg(), 'content' => $normalized]);
            throw new UnexpectedValueException('The AI response was not valid JSON. ' . json_last_error_msg());
        }

        if (! is_array($decoded)) {
            Log::error('AI response was not a JSON object or array.', ['prompt' => $promptCode, 'type' => get_debug_type($decoded), 'content' => $normalized]);

            throw new UnexpectedValueException(sprintf('The AI response was not valid JSON. Expected a JSON object or array, got %s.', get_debug_type($decoded)));
        }

        if ($decoded === []) {
            throw new UnexpectedValueException('The AI response was not usable for this step. The AI returned an empty JSON object.');
        }

        return $decoded;
    }

    private function normalizeJsonText(string $content): string
    {
        $normalized = trim($content);

        for ($depth = 0; $depth < self::MAX_FENCE_UNWRAP_DEPTH; $depth++) {
            if ($this->decodes($normalized)) {
                return $normalized;
            }

            $unwrapped = $this->unwrapCodeFence($normalized);

            if ($unwrapped === null) {
                break;
            }

            $normalized = $unwrapped;
        }

        if ($this->decodes($normalized)) {
            return $normalized;
        }

        return $this->extractOutermostJsonValue($normalized) ?? $normalized;
    }

    private function decodes(string $content): bool
    {
        if ($content === '') {
            return false;
        }

        json_decode($content, true);

        return json_last_error() === JSON_ERROR_NONE;
    }

    private function unwrapCodeFence(string $content): ?string
    {
        if (! preg_match('/\A```[A-Za-z0-9_+-]*[ \t]*\R/', $content, $open)) {
            return null;
        }

        $body = substr($content, strlen($open[0]));

        if (! preg_match('/\R?```[ \t]*\z/', $body, $close, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $body = substr($body, 0, $close[0][1]);

        return trim($body) === '' ? null : trim($body);
    }

    private function extractOutermostJsonValue(string $content): ?string
    {
        $length = strlen($content);

        for ($start = 0; $start < $length; $start++) {
            if ($content[$start] !== '{' && $content[$start] !== '[') {
                continue;
            }

            $candidate = $this->readBalanced($content, $start);

            if ($candidate !== null && $this->decodes($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function readBalanced(string $content, int $start): ?string
    {
        $length = strlen($content);
        $depth = 0;
        $inString = false;
        $escaped = false;

        for ($index = $start; $index < $length; $index++) {
            $char = $content[$index];

            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inString = false;
                }

                continue;
            }

            if ($char === '"') {
                $inString = true;

                continue;
            }

            if ($char === '{' || $char === '[') {
                $depth++;
            } elseif ($char === '}' || $char === ']') {
                $depth--;

                if ($depth === 0) {
                    return substr($content, $start, $index - $start + 1);
                }

                if ($depth < 0) {
                    return null;
                }
            }
        }

        return null;
    }

    private function post(string $promptCode, string $endpoint, array $payload, int $timeout): mixed
    {
        $requestEndpoint = rtrim($endpoint, '/');

        if (! str_ends_with($requestEndpoint, '/api/generate') && ! str_ends_with($requestEndpoint, '/v1/chat/completions')) {
            $requestEndpoint = rtrim($requestEndpoint, '/') . '/api/generate';
        }

        $http = Http::connectTimeout(self::DEFAULT_API_CONNECT_TIMEOUT_SECONDS)
            ->timeout($timeout)
            ->acceptJson();

        try {
            $response = $http->post($requestEndpoint, $payload);
        } catch (Exception $exception) {
            Log::error('AI transport failure.', [
                'prompt' => $promptCode,
                'status' => $exception->getCode(),
                'detail' => (string) $exception->getMessage(),
            ]);

            throw new Exception($exception->getMessage(), (int) $exception->getCode(), $exception);
        }

        if (! $response->successful()) {
            Log::error('AI provider responded with an error.', [
                'prompt' => $promptCode,
                'status' => $response->status(),
                'excerpt' => (string) $response->body(),
            ]);

            throw new Exception($response->body(), $response->status());
        }

        return $this->normalizeProviderResponse($response->json());
    }

    private function normalizeProviderResponse(mixed $json): mixed
    {
        if (is_array($json) && array_key_exists('response', $json) && ! array_key_exists('choices', $json)) {
            $content = (string) ($json['response'] ?? '');
            $finishReason = $json['done_reason'] ?? null;

            if ($finishReason === null && ($json['done'] ?? false)) {
                $finishReason = 'stop';
            }

            return [
                'choices' => [
                    [
                        'message' => ['content' => $content],
                        'finish_reason' => $finishReason,
                    ],
                ],
            ];
        }

        return $json;
    }

    private function buildPayload(string $model, mixed $data = null, ?int $maxOutputTokens = null): array
    {
        $content = $this->buildContent($data);

        $payload = [
            'model' => $model,
            'prompt' => $content,
            'stream' => false,
            'think' => self::AI_RUNNER_THINK,
            'keep_alive' => self::AI_RUNNER_KEEP_ALIVE,
        ];

        if ($maxOutputTokens !== null && $maxOutputTokens > 0) {
            $payload['options'] = [
                'num_predict' => $maxOutputTokens,
            ];
        }

        return $payload;
    }

    private function buildContent(mixed $data): string
    {
        if ($data === null) {
            return '';
        }

        if (is_string($data)) {
            return $data;
        }

        if (is_array($data)) {
            if (isset($data['content'])) {
                return (string) $data['content'];
            }

            return json_encode(
                $data,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        }

        return (string) $data;
    }

    private function foundationResponseFormat(array $decoded): array
    {
        $title = $decoded['title'] ?? null;

        if (! is_string($title) || trim($title) === '') {
            throw new UnexpectedValueException('The AI response was not usable for this step. It contained no novel title. Retry.');
        }

        return [
            'title' => trim($title),
            'sub_title' => trim((string) ($decoded['sub_title'] ?? '')),
            'foundation' => $this->formatAsObject($decoded['novel_foundation'] ?? []),
            'characters' => [
                'characters' => $this->formatAsList($decoded['characters']['characters'] ?? []),
                'relationships' => $this->formatAsList($decoded['characters']['relationships'] ?? []),
            ],
            'world_bible' => $this->formatAsObject($decoded['world_bible'] ?? []),
            'locations' => $this->formatAsObject($decoded['locations'] ?? []),
            'factions' => $this->formatAsObject($decoded['factions'] ?? []),
            'creatures' => $this->formatAsObject($decoded['creatures'] ?? []),
            'systems' => $this->formatAsObject($decoded['systems'] ?? []),
            'timeline' => $this->formatAsObject($decoded['timeline'] ?? []),
        ];
    }

    private function planChapterResponseFormat(array $decoded): array
    {
        $chapterPlan = $this->formatAsList($decoded['chapter_plan'] ?? []);

        if ($chapterPlan === []) {
            throw new UnexpectedValueException('The AI response was not usable for this step. It contained no chapter plan, so no chapters could be created. Retry.');
        }

        return [
            'story_structure' => $this->formatAsObject($decoded['story_structure'] ?? []),
            'twists_and_foreshadowing' => $this->formatAsObject($decoded['twists_and_foreshadowing'] ?? []),
            'scene_plans' => $this->formatAsList($decoded['scene_plans'] ?? []),
            'dialogue_plans' => $this->formatAsList($decoded['dialogue_plans'] ?? []),
            'chapter_plan' => $chapterPlan,
            'page_plan' => $this->formatAsList($decoded['page_plan'] ?? []),
            'chapter_summaries' => $this->formatAsList($decoded['chapter_summaries'] ?? []),
        ];
    }

    private function chapterContentResponseFormat(array $decoded): array
    {
        $content = $decoded['chapter_content'] ?? null;

        if (! is_string($content) || trim($content) === '') {
            throw new UnexpectedValueException('The AI response was not usable for this step. It contained no chapter content. Retry.');
        }

        return [
            'chapter_content' => trim($content),
        ];
    }

    private function formatAsList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_is_list($value) ? $value : [$value];
    }

    private function formatAsObject(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private function findChapterPlanEntry(Novel $novel, NovelChapter $novelChapter): array
    {
        $chapterPlan = $novel->chapter_plan ?? [];

        if (is_array($chapterPlan)) {
            foreach ($chapterPlan as $entry) {
                if ((string) ($entry['chapter_number'] ?? '') === (string) $novelChapter->no) {
                    return (array) $entry;
                }
            }
        }

        return [
            'chapter_number' => $novelChapter->no,
            'title' => $novelChapter->title,
            'summary' => $novelChapter->summery,
            'scenes' => [],
            'chapter_goals' => [],
            'pacing_and_flow' => '',
        ];
    }

    private function chapterDialoguePlans(Novel $novel, array $scenePlans): array
    {
        $dialoguePlans = $novel->dialogue_plans ?? [];

        if (! is_array($dialoguePlans) || empty($dialoguePlans)) {
            return [];
        }

        $sceneNumbers = array_values(array_filter(array_map(function ($scene) {
            return (string) ($scene['scene_number'] ?? '');
        }, $scenePlans)));

        if (empty($sceneNumbers)) {
            return [];
        }

        return array_values(array_filter($dialoguePlans, function ($dialogue) use ($sceneNumbers) {
            return isset($dialogue['scene_reference']) && in_array((string) $dialogue['scene_reference'], $sceneNumbers, true);
        }));
    }

    private function chapterScenePlans(Novel $novel, array $chapterPlanEntry): array
    {
        $scenePlans = $novel->scene_plans ?? [];

        if (! is_array($scenePlans) || empty($scenePlans)) {
            return [];
        }

        $chapterNumber = (string) ($chapterPlanEntry['chapter_number'] ?? '');

        return array_values(array_filter($scenePlans, function ($scene) use ($chapterNumber) {
            return isset($scene['chapter']) && (string) $scene['chapter'] === $chapterNumber;
        }));
    }
}
