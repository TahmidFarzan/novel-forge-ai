<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const STAGES = [
        'foundation',
        'plan',
        'chapters',
        'complete',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('novels')) {
            return;
        }

        Schema::table('novels', function (Blueprint $table) {
            if (! Schema::hasColumn('novels', 'idea')) {
                $table->longText('idea')->nullable();
            }

            if (! Schema::hasColumn('novels', 'generation_stage')) {
                $table->string('generation_stage', 50)->nullable();
            }

            if (! Schema::hasColumn('novels', 'generation_error')) {
                $table->text('generation_error')->nullable();
            }

            if (! Schema::hasColumn('novels', 'generation_error_stage')) {
                $table->string('generation_error_stage', 50)->nullable();
            }
        });

        $this->backfillNovels();
    }

    public function down(): void {}

    private function backfillNovels(): void
    {
        $chapterCounts = $this->chapterCounts();
        $stepNames = $this->stepNames();
        $columns = $this->novelColumns();

        DB::table('novels')
            ->select($columns)
            ->orderBy('id')
            ->chunkById(100, function ($novels) use ($chapterCounts, $stepNames) {
                foreach ($novels as $novel) {
                    $changes = [];
                    $idea = $this->resolveIdea($novel);
                    $stage = $this->resolveStage($novel, $chapterCounts[$novel->id] ?? [], $stepNames);

                    if (trim((string) ($novel->idea ?? '')) === '') {
                        $changes['idea'] = $idea;
                    }

                    if (! in_array((string) ($novel->generation_stage ?? ''), self::STAGES, true)) {
                        $changes['generation_stage'] = $stage;
                    }

                    if ($novel->status === null) {
                        $changes['status'] = $stage === 'complete' ? 'Complete' : 'Pending';
                    }

                    if ($changes !== []) {
                        DB::table('novels')->where('id', $novel->id)->update($changes);
                    }
                }
            });
    }

    private function chapterCounts(): array
    {
        if (! Schema::hasTable('novel_chapters')) {
            return [];
        }

        $counts = [];

        $rows = DB::table('novel_chapters')
            ->select('novel_id')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN content IS NOT NULL AND TRIM(content) <> '' THEN 1 ELSE 0 END) as with_content")
            ->groupBy('novel_id')
            ->get();

        foreach ($rows as $row) {
            $counts[$row->novel_id] = [
                'total' => (int) $row->total,
                'with_content' => (int) $row->with_content,
            ];
        }

        return $counts;
    }

    private function stepNames(): array
    {
        if (! Schema::hasTable('novel_generator_steps')) {
            return [];
        }

        $names = [];

        foreach (DB::table('novel_generator_steps')->select('id', 'name')->get() as $step) {
            $names[(string) $step->id] = (string) $step->name;
        }

        return $names;
    }

    private function novelColumns(): array
    {
        $columns = [
            'id',
            'title',
            'sub_title',
            'status',
            'idea',
            'generation_stage',
        ];

        foreach ([
            'additional_information',
            'foundation',
            'chapter_plan',
            'generation_steps',
        ] as $column) {
            if (Schema::hasColumn('novels', $column)) {
                $columns[] = $column;
            }
        }

        return $columns;
    }

    private function resolveIdea(object $novel): string
    {
        if (trim((string) ($novel->idea ?? '')) !== '') {
            return (string) $novel->idea;
        }

        $additionalInformation = $novel->additional_information ?? null;

        if (is_string($additionalInformation) && trim($additionalInformation) !== '') {
            return $additionalInformation;
        }

        $title = trim((string) ($novel->title ?? ''));
        $subTitle = trim((string) ($novel->sub_title ?? ''));

        if ($title === '') {
            return 'Legacy novel';
        }

        return $subTitle === ''
            ? "Legacy novel: {$title}"
            : "Legacy novel: {$title}\n{$subTitle}";
    }

    private function resolveStage(object $novel, array $chapterCount, array $stepNames): string
    {
        $existingStage = (string) ($novel->generation_stage ?? '');

        if (in_array($existingStage, self::STAGES, true)) {
            return $existingStage;
        }

        $totalChapters = (int) ($chapterCount['total'] ?? 0);
        $chaptersWithContent = (int) ($chapterCount['with_content'] ?? 0);
        $progress = $this->generationProgress($novel->generation_steps ?? null);

        if (
            $this->chapterContentCompleted($progress, $stepNames)
            && $totalChapters > 0
            && $chaptersWithContent >= $totalChapters
        ) {
            return 'complete';
        }

        if ($chaptersWithContent > 0) {
            return 'chapters';
        }

        if ($this->hasValue($novel->chapter_plan ?? null)) {
            return 'chapters';
        }

        if ($this->hasValue($novel->foundation ?? null)) {
            return 'plan';
        }

        return 'foundation';
    }

    private function generationProgress(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        if (is_string($decoded)) {
            $decoded = json_decode($decoded, true);
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function chapterContentCompleted(array $progress, array $stepNames): bool
    {
        foreach ($progress as $stepId => $state) {
            if (! is_array($state) || ($state['status'] ?? null) !== 'completed') {
                continue;
            }

            if (in_array((string) $stepId, ['Chapter Content', 'Chapter Content Generator'], true)) {
                return true;
            }

            if (in_array($stepNames[(string) $stepId] ?? null, ['Chapter Content', 'Chapter Content Generator'], true)) {
                return true;
            }
        }

        return false;
    }

    private function hasValue(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed === '' || $trimmed === 'null') {
                return false;
            }

            $decoded = json_decode($trimmed, true);

            if (json_last_error() === JSON_ERROR_NONE) {
                return is_array($decoded)
                    ? $decoded !== []
                    : ! in_array($decoded, [null, false, ''], true);
            }

            return true;
        }

        if (is_array($value)) {
            return $value !== [];
        }

        if (is_object($value)) {
            return (array) $value !== [];
        }

        return true;
    }
};
