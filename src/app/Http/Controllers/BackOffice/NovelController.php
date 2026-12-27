<?php

namespace App\Http\Controllers\BackOffice;

use App\Http\Controllers\Controller;
use App\Http\Requests\NovelGenerationRequest;
use App\Models\Novel;
use App\Services\BackOffice\NovelGenerationStateService;
use App\Services\BackOffice\NovelGeneratorService;
use App\Services\BackOffice\NovelService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class NovelController extends Controller
{
    protected NovelService $novelService;

    protected NovelGenerationStateService $novelGenerationStateService;

    public function __construct(NovelService $novelService, NovelGenerationStateService $novelGenerationStateService)
    {
        $this->novelService = $novelService;
        $this->novelGenerationStateService = $novelGenerationStateService;
    }

    public function index(Request $request): InertiaResponse
    {
        $novel = $this->novelService->new();

        Gate::authorize('viewAny', $novel);

        return Inertia::render('back-office/novels/Index', [
            'novels' => $this->novelService->search($request),
        ]);
    }

    public function create(Request $request): InertiaResponse
    {
        $novel = $this->novelService->new();
        Gate::authorize('view', $novel);

        return $this->renderGenerationPage($request, $novel);
    }

    public function edit(Request $request, string $slug): InertiaResponse
    {
        $novel = $this->novelService->find($slug);
        Gate::authorize('update', $novel);

        return $this->renderGenerationPage($request, $novel);
    }

    public function generateSave(NovelGenerationRequest $request): RedirectResponse
    {
        $novel = $this->novelService->new();
        Gate::authorize('create', $novel);

        $result = $this->novelService->createFromGenerationRequest($request);

        if (! $result['novel']?->slug) {
            return to_route('back-office.novels.generate.index')->with('flash_message', [
                'message' => $result['message'],
                'status' => $result['status'],
            ]);
        }

        return $this->generationRedirect($result, autoContinue: true);
    }

    public function generate(string $slug): RedirectResponse
    {
        $novel = $this->novelService->find($slug);
        Gate::authorize('update', $novel);

        return $this->generationRedirect($this->novelService->generate($novel), autoContinue: true);
    }

    public function stop(string $slug): RedirectResponse
    {
        $novel = $this->novelService->find($slug);
        Gate::authorize('update', $novel);

        return $this->generationRedirect($this->novelService->stop($novel), autoContinue: false);
    }

    public function delete(string $slug): RedirectResponse
    {
        $novel = $this->novelService->find($slug);

        Gate::authorize('delete', $novel);

        $result = $this->novelService->delete($novel);

        return to_route('back-office.novels.index')->with('flash_message', [
            'message' => $result['message'],
            'status' => $result['status'],
        ]);
    }

    private function renderGenerationPage(Request $request, Novel $novel): InertiaResponse
    {
        return Inertia::render('back-office/novels/Generate', [
            'novel' => $novel,
            'generationState' => $this->novelGenerationStateService->state($novel),
            'auto' => $request->boolean('auto'),
        ]);
    }

    private function flashStatus(string $status): string
    {
        return match ($status) {
            NovelGeneratorService::STATUS_SUCCESS => 'success',
            NovelGeneratorService::STATUS_BUSY => 'info',
            default => 'error',
        };
    }

    private function generationRedirect(array $result, bool $autoContinue): RedirectResponse
    {
        $novel = $result['novel'];
        if ($result['status'] === NovelGeneratorService::STATUS_BUSY) {
            $novel->refresh();
        }

        $state = $this->novelGenerationStateService->state($novel);
        $flash = [
            'message' => $state['isFailed'] ? ($state['error'] ?? $result['message']) : $result['message'],
            'status' => $this->flashStatus($result['status']),
        ];

        if ($state['isComplete']) {
            return to_route('back-office.novels.index')->with('flash_message', $flash);
        }

        $parameters = ['slug' => $novel->slug];

        if ($autoContinue && $result['status'] === NovelGeneratorService::STATUS_SUCCESS && ! $state['isFailed'] && ! $state['isStopped']) {
            $parameters['auto'] = 1;
        }

        return to_route('back-office.novels.edit', $parameters)->with('flash_message', $flash);
    }
}
