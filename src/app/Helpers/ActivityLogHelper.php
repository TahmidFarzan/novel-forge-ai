<?php

namespace App\Helpers;

use App\Models\AiBrain;
use App\Models\AiBrainOutputType;
use App\Models\AiPrompt;
use App\Models\DocumentStyle;
use App\Models\KdpLayout;
use App\Models\Novel;
use App\Models\NovelChapter;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class ActivityLogHelper
{
    private const ACTIVITY_LOG_CREATED = 'Created';

    private const ACTIVITY_LOG_UPDATED = 'Updated';

    private const ACTIVITY_LOG_DELETED = 'Deleted';

    private const ACTIVITY_LOG_TRASHED = 'Trashed';

    private const ACTIVITY_LOG_RESTORED = 'Restored';

    private const SUBJECT_MODELS = [
        'user' => User::class,
        'novel' => Novel::class,
        'novel-chapter' => NovelChapter::class,
        'ai-brain' => AiBrain::class,
        'ai-prompt' => AiPrompt::class,
        'ai-brain-output-type' => AiBrainOutputType::class,
        'kdp-layout' => KdpLayout::class,
        'document-style' => DocumentStyle::class,
        'media' => Media::class,
    ];

    public static function activityLogEvents(): Collection
    {
        return SystemHelper::toOptions([
            self::ACTIVITY_LOG_CREATED,
            self::ACTIVITY_LOG_UPDATED,
            self::ACTIVITY_LOG_DELETED,
            self::ACTIVITY_LOG_TRASHED,
            self::ACTIVITY_LOG_RESTORED,
        ]);
    }

    public static function activityLogSubjectTypes(): Collection
    {
        return collect(self::SUBJECT_MODELS)
            ->map(fn (string $model, string $slug) => (object) [
                'id' => (new $model)->getMorphClass(),
                'name' => Str::headline($slug),
            ])
            ->values();
    }

    public static function subjectModel(string $slug): ?string
    {
        return self::SUBJECT_MODELS[$slug] ?? null;
    }

    public static function canLoadModel(?string $type): bool
    {
        return $type !== null && in_array(Model::getActualClassNameForMorph($type), self::SUBJECT_MODELS, true);
    }
}
