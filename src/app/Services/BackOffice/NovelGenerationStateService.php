<?php

namespace App\Services\BackOffice;

use App\Enums\NovelGenerationStage;
use App\Helpers\NovelHelper;
use App\Models\Novel;

class NovelGenerationStateService
{
    public function __construct(private NovelChapterService $novelChapterService) {}

    public function state(Novel $novel): array
    {
        $status = $novel->status ?? NovelHelper::STATUS_PENDING;
        $isComplete = $status === NovelHelper::STATUS_COMPLETE;
        $stage = $isComplete
            ? NovelGenerationStage::Complete
            : NovelGenerationStage::tryFrom((string) $novel->generation_stage) ?? NovelGenerationStage::Foundation;
        $chapters = $this->novelChapterService->chapterCounts($novel);
        $progress = match ($stage) {
            NovelGenerationStage::Foundation => 0,
            NovelGenerationStage::Plan => 25,
            NovelGenerationStage::Chapters => $chapters['total'] === 0
                ? 75
                : 50 + (int) round(50 * $chapters['completed'] / $chapters['total']),
            NovelGenerationStage::Complete => 100,
        };

        return [
            'stage' => $stage->value,
            'stageLabel' => $stage->label(),
            'status' => $status,
            'progress' => min(100, max(0, $progress)),
            'error' => $novel->generation_error,
            'errorStage' => $novel->generation_error_stage,
            'chapters' => $chapters,
            'isComplete' => $isComplete,
            'isFailed' => $status === NovelHelper::STATUS_FAILED,
            'isStopped' => $status === NovelHelper::STATUS_STOPPED,
        ];
    }
}
