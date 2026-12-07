<?php

namespace App\Services\BackOffice;

use App\Helpers\ActivityLogHelper;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

class ActivityLogService
{
    public function new(): Activity
    {
        return new Activity;
    }

    public function findBySlug(string $slug): Activity
    {
        $activity = Activity::query()->where('slug', $slug)->firstOrFail();

        foreach (['causer', 'subject'] as $relation) {
            $type = $activity->getAttribute($relation.'_type');

            if (ActivityLogHelper::canLoadModel($type)) {
                $activity->load($relation);
            } else {
                $activity->setRelation($relation, null);
            }
        }

        return $activity;
    }

    public function search(?string $modelSlug, ?string $recordSlug, Request $request)
    {
        $perPage = (int) $request->input('per_page', 10);

        $query = Activity::query();

        if ($modelSlug !== null && $recordSlug !== null) {
            $subjectModel = ActivityLogHelper::subjectModel($modelSlug);
            abort_if($subjectModel === null, 404);

            $query->whereHasMorph('subject', [$subjectModel], fn ($subjectQuery) => $subjectQuery->where('slug', $recordSlug)
            );
        }

        if ($request->filled('subject_type')) {
            $type = $request->string('subject_type')->toString();
            $subjectModel = ActivityLogHelper::subjectModel(Str::kebab($type));
            $query->where('subject_type', $subjectModel ? (new $subjectModel)->getMorphClass() : $type);
        }

        if ($request->filled('causer_id')) {
            $query->where('causer_id', $request->input('causer_id'));
        }

        if ($request->filled('event')) {
            $query->whereRaw('LOWER(event) = ?', [strtolower($request->string('event')->toString())]);
        }

        if ($request->filled('log_name')) {
            $query->where('log_name', 'like', '%'.$request->input('log_name').'%');
        }

        if ($request->filled('date')) {
            $query->whereDate('created_at', $request->input('date'));
        }

        if ($request->filled('search')) {
            $query->whereAny(['log_name', 'event', 'description'], 'like', '%'.$request->input('search').'%');
        }

        if (! Auth::user()->is_super_admin) {
            $query->where('causer_id', Auth::user()->id);
        }

        return $query->orderByDesc('id')
            ->paginate($perPage)
            ->appends($request->all());
    }

    public function delete(Activity $activity): array
    {

        try {

            DB::transaction(function () use ($activity) {
                $activity->delete();
            });

            return [
                'status' => 'success',
                'message' => 'Activity log deleted successfully.',
            ];
        } catch (Exception $exception) {

            Log::error('Activity log delete failed.', [
                'exception' => $exception,
                'activity_log' => $activity,
            ]);

            return [
                'status' => 'error',
                'message' => 'Failed to delete activity log.',
            ];
        }
    }
}
