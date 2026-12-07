<?php

namespace App\Services\BackOffice;

use App\Models\Novel;
use App\Models\NovelChapter;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

class NovelChapterService
{
    protected OllamaService $ollamaService;

    public function __construct(OllamaService $ollamaService)
    {
        $this->ollamaService = $ollamaService;
    }

    public function new(): NovelChapter
    {
        return new NovelChapter;
    }

    public function find(Novel $novel, string $slug): NovelChapter
    {
        return NovelChapter::with([
            'novel',

            'createdBy',

            'activityLogs' => fn ($query) => $query->latest()->limit(10),
            'activityLogs.causer',

            'latestActivityLog',
            'latestActivityLog.causer',
        ])->where('novel_id', $novel->id)->where('slug', $slug)->firstOrFail();
    }

    public function findByNo(Novel $novel, string|int $no): NovelChapter
    {
        return NovelChapter::with([
            'novel',

            'createdBy',

            'activityLogs' => fn ($query) => $query->latest()->limit(10),
            'activityLogs.causer',

            'latestActivityLog',
            'latestActivityLog.causer',
        ])->where('novel_id', $novel->id)->where('no', $no)->firstOrFail();
    }

    public function search(Novel $novel, Request $request)
    {
        $perPage = $request->input('per_page', 10);

        $query = NovelChapter::query();

        if ($request->filled('created_by_id')) {
            $query->where('created_by_id', $request->input('created_by_id'));
        }

        if ($request->filled('date')) {
            $date = $request->input('date');
            $date = is_string($date) ? new \DateTime($date) : $date;
            $query->whereDate('created_at', '<=', $date);
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $likeSearch = "%{$search}%";

            $query->whereAny([
                'no',
                'title',
            ], 'like', $likeSearch);
        }

        $query->where('novel_id', $novel->id);

        return $query->orderByDesc('id')
            ->paginate($perPage)
            ->appends($request->all());
    }

    public function syncChaptersFromPlan(Novel $novel, array $chapterPlan, array $chapterSummaries): void
    {
        if (empty($chapterPlan)) {
            throw new UnexpectedValueException('Chapter plan is empty.');
        }

        $summaries = [];

        foreach ($chapterSummaries as $chapterSummary) {
            $no = (string) (((array) $chapterSummary)['chapter_number'] ?? '');

            if ($no !== '') {
                $summaries[$no] = (array) $chapterSummary;
            }
        }

        DB::transaction(function () use ($novel, $chapterPlan, $summaries) {
            $previousNumber = 0;

            foreach ($chapterPlan as $chapterPlanEntry) {
                $chapterPlanEntry = (array) $chapterPlanEntry;
                $no = (string) ($chapterPlanEntry['chapter_number'] ?? '');

                if (! ctype_digit($no) || (int) $no < 1 || (int) $no <= $previousNumber) {
                    throw new UnexpectedValueException('Chapter plan numbers must be positive and strictly ascending.');
                }

                $previousNumber = (int) $no;

                $summery = $this->encodeChapterSummary($summaries[$no] ?? []);

                $novelChapter = NovelChapter::query()
                    ->where('novel_id', $novel->id)
                    ->where('no', $no)
                    ->first();

                if (! $novelChapter) {
                    $novelChapter = new NovelChapter;
                    $novelChapter->novel_id = $novel->id;
                    $novelChapter->no = $no;
                    $novelChapter->created_by_id = Auth::id() ?? $novel->created_by_id;
                }

                $novelChapter->title = (string) ($chapterPlanEntry['title'] ?? $summaries[$no]['chapter_title'] ?? '');
                $novelChapter->summery = $summery;

                if (! $novelChapter->save()) {
                    throw new Exception('A chapter could not be synchronized.');
                }
            }
        });
    }

    public function generateChapterContent(Novel $novel, NovelChapter $chapter): string
    {
        $response = $this->ollamaService->generateForNovel(
            OllamaService::PROMPT_CHAPTER_CONTENT,
            $novel,
            $this->ollamaService->chapterContentInputs($novel, $chapter),
        );

        return $response['chapter_content'];
    }

    public function nextChapterWithoutContent(Novel $novel): ?NovelChapter
    {
        return $novel->novelChapters()
            ->orderByRaw('CAST(no AS UNSIGNED) ASC')
            ->orderBy('id')
            ->cursor()
            ->first(fn (NovelChapter $chapter) => ! $this->hasContent($chapter));
    }

    public function chapterCounts(Novel $novel): array
    {
        $counts = ['total' => 0, 'completed' => 0];

        if (! $novel->exists) {
            return $counts;
        }

        $chapters = $novel->relationLoaded('novelChapters')
            ? $novel->novelChapters
            : $novel->novelChapters()->select('content')->cursor();

        foreach ($chapters as $chapter) {
            $counts['total']++;
            $counts['completed'] += (int) $this->hasContent($chapter);
        }

        return $counts;
    }

    public function completionFindings(Novel $novel): array
    {
        $chapterPlan = $novel->chapter_plan ?? [];

        if (! is_array($chapterPlan) || empty($chapterPlan)) {
            return ['Novel has no chapter plan.'];
        }

        $chapters = $novel->novelChapters()->get(['no', 'content']);

        if ($chapters->isEmpty()) {
            return ['No novel chapters found.'];
        }

        $expectedNumbers = collect($chapterPlan)
            ->map(fn ($entry) => (string) ($entry['chapter_number'] ?? ''))
            ->values();

        $orderedExpectedNumbers = $expectedNumbers->implode(',');
        $sortedExpectedNumbers = $expectedNumbers
            ->sortBy(fn ($no) => (int) $no, SORT_REGULAR)
            ->values()
            ->implode(',');

        $actualNumbers = $chapters->map(fn ($chapter) => (string) $chapter->no)->values();

        $missingChapters = $expectedNumbers
            ->diff($actualNumbers)
            ->unique()
            ->values();

        $duplicateChapters = $chapters
            ->groupBy('no')
            ->filter(fn ($group) => $group->count() > 1)
            ->keys()
            ->map(fn ($no) => (string) $no)
            ->values();

        $extraChapters = $actualNumbers
            ->diff($expectedNumbers)
            ->unique()
            ->values();

        $missingContents = collect();

        foreach ($chapters as $chapter) {
            if (! $this->hasContent($chapter)) {
                $missingContents->push((string) $chapter->no);
            }
        }

        $findings = [];

        if ($orderedExpectedNumbers !== $sortedExpectedNumbers || $expectedNumbers->unique()->count() !== count($chapterPlan)) {
            $findings[] = 'Chapter plan ordering is invalid.';
        }

        if ($missingChapters->isNotEmpty()) {
            $findings[] = 'Missing chapters: '.$missingChapters->implode(', ').'.';
        }

        if ($missingContents->isNotEmpty()) {
            $findings[] = 'Missing contents: '.$missingContents->implode(', ').'.';
        }

        if ($duplicateChapters->isNotEmpty()) {
            $findings[] = 'Duplicate chapters: '.$duplicateChapters->implode(', ').'.';
        }

        if ($extraChapters->isNotEmpty()) {
            $findings[] = 'Unexpected chapters: '.$extraChapters->implode(', ').'.';
        }

        return $findings;
    }

    private function encodeChapterSummary(array $chapterSummary): string
    {
        $summary = $chapterSummary['chapter_summary'] ?? null;

        if (! is_array($summary) || $summary === []) {
            return '';
        }

        $encoded = json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (! is_string($encoded)) {
            return '';
        }

        return $encoded;
    }

    public function saveContentByNovel(NovelChapter $novelChapter, string $content): void
    {
        DB::transaction(function () use ($novelChapter, $content) {
            $novelChapter->content = $content;
            $novelChapter->word_count = $this->wordCount($content);

            if (! $novelChapter->save()) {
                throw new Exception('Chapter content could not be saved.');
            }
        });
    }

    public function hasSummary(NovelChapter $novelChapter): bool
    {
        return is_string($novelChapter->summery) && trim($novelChapter->summery) !== '';
    }

    public function hasContent(NovelChapter $novelChapter): bool
    {
        return is_string($novelChapter->content) && trim($novelChapter->content) !== '';
    }

    public function delete(Novel $novel, NovelChapter $novelChapter): array
    {

        try {

            DB::transaction(function () use ($novelChapter) {
                $novelChapter->delete();
            });

            return [
                'status' => 'success',
                'message' => 'Novel chapter deleted successfully.',
            ];
        } catch (Exception $exception) {

            Log::error('Novel delete failed.', [
                'exception' => $exception,
            ]);

            return [
                'status' => 'error',
                'message' => 'Failed to delete novel chapter. Please try again.',
            ];
        }
    }

    private function wordCount(string $content): int
    {
        $words = preg_split('/\s+/u', trim($content));

        return is_array($words)
            ? count(array_filter($words))
            : 0;
    }
}
