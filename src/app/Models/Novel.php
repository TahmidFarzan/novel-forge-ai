<?php

namespace App\Models;

use App\Observers\NovelObserver;
use App\Policies\NovelPolicy;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

#[Table('novels')]
#[Fillable([
    'title',
    'sub_title',
    'datetime',
    'slug',
    'status',
    'ai_brain_id',
    'ai_prompt',

    'idea',
    'generation_stage',
    'generation_error',
    'generation_error_stage',

    'foundation',
    'characters',
    'world_bible',
    'locations',
    'factions',
    'creatures',
    'systems',
    'timeline',
    'story_structure',
    'twists_and_foreshadowing',
    'scene_plans',
    'dialogue_plans',
    'page_plan',
    'chapter_plan',
    'complete_novel',
    'created_by_id',
])]
#[UsePolicy(NovelPolicy::class)]
#[ObservedBy([NovelObserver::class])]
class Novel extends Model
{
    use HasFactory, HasSlug, LogsActivity;

    protected $appends = [];

    protected function getArrayableAttributes()
    {
        $fields = [...$this->getFillable(), $this->getKeyName(), $this->getCreatedAtColumn(), $this->getUpdatedAtColumn()];

        return array_intersect_key(parent::getArrayableAttributes(), array_flip($fields));
    }

    protected function casts(): array
    {
        return [

            'characters' => 'array',
            'foundation' => 'array',
            'world_bible' => 'array',
            'locations' => 'array',
            'factions' => 'array',
            'creatures' => 'array',
            'systems' => 'array',
            'timeline' => 'array',
            'story_structure' => 'array',
            'twists_and_foreshadowing' => 'array',
            'scene_plans' => 'array',
            'dialogue_plans' => 'array',
            'page_plan' => 'array',
            'chapter_plan' => 'array',
            'complete_novel' => 'array',

            'idea' => 'string',
            'generation_stage' => 'string',
            'generation_error' => 'string',
            'generation_error_stage' => 'string',

            'datetime' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'title',
                'sub_title',
                'datetime',
                'slug',
                'status',
                'idea',
                'ai_brain_id',
                'generation_stage',
                'generation_error',
                'generation_error_stage',
                'ai_prompt',
                'foundation',
                'characters',
                'world_bible',
                'locations',
                'factions',
                'creatures',
                'systems',
                'timeline',
                'story_structure',
                'twists_and_foreshadowing',
                'scene_plans',
                'dialogue_plans',
                'page_plan',
                'chapter_plan',
                'complete_novel',
            ])
            ->useLogName('Novel')
            ->setDescriptionForEvent(fn (string $eventName) => "The record has been {$eventName}.")
            ->logOnlyDirty()
            ->logExcept([
                'id',
                'created_by_id',
                'created_at',
            ])
            ->dontLogEmptyChanges();
    }

    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->saveSlugsTo('slug')
            ->generateSlugsFrom(['title', 'sub_title'])
            ->doNotGenerateSlugsOnUpdate()
            ->slugsShouldBeNoLongerThan(255)
            ->usingSuffixGenerator(fn () => Str::lower(Str::random(5)));
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function activityLogs(): MorphMany
    {
        return $this->morphMany(Activity::class, 'subject');
    }

    public function aiBrain(): BelongsTo
    {
        return $this->belongsTo(AiBrain::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function latestActivityLog(): MorphOne
    {
        return $this->morphOne(Activity::class, 'subject')->latestOfMany();
    }

    public function novelChapters(): HasMany
    {
        return $this->hasMany(NovelChapter::class);
    }
}
