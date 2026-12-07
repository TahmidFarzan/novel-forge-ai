<?php

namespace App\Services\BackOffice;

use App\Enums\NovelGenerationStage;
use App\Helpers\NovelHelper;
use App\Http\Requests\NovelGenerationRequest;
use App\Models\Novel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

class NovelGeneratorService
{
    public const STATUS_SUCCESS = 'success';

    public const STATUS_ERROR = 'error';

    public const STATUS_BUSY = 'busy';

    protected const GENERATION_LOCK_BUFFER_SECONDS = 300;

    public function __construct(
        private OllamaService $ollamaService,
        private NovelChapterService $novelChapterService,
    ) {}

    public function createNovel(NovelGenerationRequest $request): array
    {
        $novel = new Novel([
            'title' => 'Untitled novel',
            'sub_title' => '',
            'idea' => $request->input('idea'),
            'generation_stage' => NovelGenerationStage::Foundation->value,
            'status' => NovelHelper::STATUS_PENDING,
            'ai_brain_id' => $request->input('ai_brain_id'),
            'datetime' => now(),
            'created_by_id' => Auth::id(),
        ]);

        try {
            DB::transaction(fn () => $this->saveNovel($novel));
        } catch (Throwable $exception) {
            report($exception);

            return $this->result(self::STATUS_ERROR, 'Unable to save the novel for generation.', null);
        }

        return $this->continueGeneration($novel);
    }

    public function continueGeneration(Novel $novel): array
    {
        $lock = Cache::lock(sprintf('novel:%s:generation', $novel->getKey()), $this->generationLockSeconds($novel));

        if (! $lock->get()) {
            return $this->result(self::STATUS_BUSY, 'Generation is already running for this novel.', $novel);
        }

        try {
            return $this->runStage($novel->unsetRelation('novelChapters')->refresh());
        } finally {
            $lock->release();
        }
    }

    public function stop(Novel $novel): array
    {
        $stopped = DB::transaction(function () use ($novel) {
            $current = $this->lockNovel($novel);

            if ($current->status === NovelHelper::STATUS_COMPLETE) {
                return false;
            }

            $current->status = NovelHelper::STATUS_STOPPED;
            $this->saveNovel($current);

            return true;
        });

        return $stopped
            ? $this->result(self::STATUS_SUCCESS, 'Novel generation stopped. You can resume it later.', $novel->refresh())
            : $this->result(self::STATUS_ERROR, 'This novel is already completed.', $novel->refresh());
    }

    private function runStage(Novel $novel): array
    {
        if ($novel->status === NovelHelper::STATUS_COMPLETE) {
            return $this->result(self::STATUS_SUCCESS, 'This novel is already completed.', $novel);
        }

        if (! in_array($novel->status, [NovelHelper::STATUS_ONGOING, NovelHelper::STATUS_PENDING, NovelHelper::STATUS_FAILED, NovelHelper::STATUS_STOPPED, NovelHelper::STATUS_DRAFT], true)) {
            return $this->result(self::STATUS_ERROR, 'This novel cannot be generated in its current state.', $novel);
        }

        $stage = NovelGenerationStage::tryFrom((string) $novel->generation_stage) ?? NovelGenerationStage::Foundation;

        try {
            $started = DB::transaction(function () use ($novel, $stage) {
                $current = $this->lockNovel($novel);

                if ($current->status !== $novel->status || $current->generation_stage !== $novel->generation_stage) {
                    return false;
                }

                $current->forceFill([
                    'status' => NovelHelper::STATUS_ONGOING,
                    'generation_stage' => $stage->value,
                    'generation_error' => null,
                    'generation_error_stage' => null,
                ]);
                $this->saveNovel($current);

                return true;
            });

            if (! $started) {
                return $this->result(self::STATUS_ERROR, 'Novel generation state changed. Please retry.', $novel->refresh());
            }

            $novel->refresh();
            $message = match ($stage) {
                NovelGenerationStage::Foundation => $this->generateFoundation($novel),
                NovelGenerationStage::Plan => $this->generatePlan($novel),
                NovelGenerationStage::Chapters => $this->generateNextChapter($novel),
                NovelGenerationStage::Complete => $this->finalizeNovel($novel, $stage),
            };

            $novel->refresh();

            return $novel->status === NovelHelper::STATUS_STOPPED
                ? $this->result(self::STATUS_ERROR, 'Novel generation stopped.', $novel)
                : $this->result(self::STATUS_SUCCESS, $message, $novel);
        } catch (Throwable $exception) {
            report($exception);

            $message = sprintf('Generation failed during %s.', $stage->label());
            if ($exception instanceof UnexpectedValueException) {
                $message .= ' '.$exception->getMessage();
            } else {
                $message .= ' Please retry.';
            }

            try {
                DB::transaction(function () use ($novel, $stage, $message) {
                    $current = $this->lockNovel($novel);

                    if ($current->status === NovelHelper::STATUS_STOPPED || $current->status === NovelHelper::STATUS_COMPLETE) {
                        return;
                    }

                    if ($current->generation_stage !== $novel->generation_stage && $current->generation_stage !== $stage->value) {
                        return;
                    }

                    $current->forceFill([
                        'status' => NovelHelper::STATUS_FAILED,
                        'generation_stage' => $stage->value,
                        'generation_error' => $message,
                        'generation_error_stage' => $stage->value,
                    ]);
                    $this->saveNovel($current);
                });
                $novel->refresh();
            } catch (Throwable $persistenceException) {
                report($persistenceException);
            }

            return $this->result(self::STATUS_ERROR, $message, $novel);
        }
    }

    private function generateFoundation(Novel $novel): string
    {
        $stage = NovelGenerationStage::Foundation;
        $foundation = $this->ollamaService->generateForNovel(
            OllamaService::PROMPT_FOUNDATION,
            $novel,
            $this->ollamaService->foundationInputs(['idea' => $novel->idea]),
        );

        if ($foundation['foundation'] === []) {
            throw new UnexpectedValueException('The AI response contained no novel foundation.');
        }

        $this->persistStage($novel, $stage, function (Novel $current) use ($foundation, $stage) {
            $current->fill($foundation);
            $current->generation_stage = $stage->next()->value;
            $this->saveNovel($current);
        });

        return 'Foundation generated successfully.';
    }

    private function generatePlan(Novel $novel): string
    {
        $stage = NovelGenerationStage::Plan;
        $plan = $this->ollamaService->generateForNovel(
            OllamaService::PROMPT_PLAN_CHAPTER,
            $novel,
            $this->ollamaService->planChapterInputs($novel),
        );

        $this->persistStage($novel, $stage, function (Novel $current) use ($plan, $stage) {
            $this->novelChapterService->syncChaptersFromPlan($current, $plan['chapter_plan'], $plan['chapter_summaries']);
            unset($plan['chapter_summaries']);
            $current->fill($plan);
            $current->generation_stage = $stage->next()->value;
            $this->saveNovel($current);
        });

        return 'Plan chapter generated successfully.';
    }

    private function generateNextChapter(Novel $novel): string
    {
        $stage = NovelGenerationStage::Chapters;
        $chapter = $this->novelChapterService->nextChapterWithoutContent($novel);

        if (! $chapter) {
            return $this->finalizeNovel($novel, $stage);
        }

        $content = $this->novelChapterService->generateChapterContent($novel, $chapter);
        $this->persistStage($novel, $stage, function () use ($chapter, $content) {
            $chapter->refresh();

            if (! $this->novelChapterService->hasContent($chapter)) {
                $this->novelChapterService->saveContentByNovel($chapter, $content);
            }
        });

        if (! $this->novelChapterService->nextChapterWithoutContent($novel)) {
            return $this->finalizeNovel($novel, $stage);
        }

        return sprintf('Chapter %s content generated successfully.', $chapter->no);
    }

    private function persistStage(Novel $novel, NovelGenerationStage $stage, callable $persist): void
    {
        DB::transaction(function () use ($novel, $stage, $persist) {
            $current = $this->lockNovel($novel);

            if ($current->status === NovelHelper::STATUS_ONGOING && $current->generation_stage === $stage->value) {
                $persist($current);
            }
        });
    }

    private function lockNovel(Novel $novel): Novel
    {
        return $novel->newQuery()->whereKey($novel->getKey())->lockForUpdate()->firstOrFail();
    }

    private function saveNovel(Novel $novel): void
    {
        if (! $novel->save()) {
            throw new RuntimeException('The novel could not be saved.');
        }
    }

    private function finalizeNovel(Novel $novel, NovelGenerationStage $stage): string
    {
        $this->persistStage($novel, $stage, function (Novel $current) {
            $findings = $this->novelChapterService->completionFindings($current);

            if ($findings !== []) {
                throw new RuntimeException('Novel review incomplete. '.implode(' ', $findings));
            }

            $current->status = NovelHelper::STATUS_COMPLETE;
            $current->generation_stage = NovelGenerationStage::Complete->value;
            $this->saveNovel($current);
        });

        return 'Novel completed successfully.';
    }

    private function result(string $status, string $message, ?Novel $novel): array
    {
        return ['status' => $status, 'message' => $message, 'novel' => $novel];
    }

    private function generationLockSeconds(Novel $novel): int
    {
        $timeout = (int) ($novel->aiBrain?->timeout_seconds ?? 0);

        if ($timeout <= 0) {
            $timeout = OllamaService::DEFAULT_HTTP_TIMEOUT_SECONDS;
        }

        return $timeout + self::GENERATION_LOCK_BUFFER_SECONDS;
    }
}
