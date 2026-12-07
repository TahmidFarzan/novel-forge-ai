<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RemovedModuleRoutesTest extends TestCase
{
    public function test_removed_crud_and_lookup_routes_are_not_registered(): void
    {
        foreach (Route::getRoutes() as $route) {
            $this->assertDoesNotMatchRegularExpression(
                '~^(?:back-office/|search/)(?:genres|audiences|novel-types|languages|novel-generator-steps)(?:/|$)~',
                $route->uri(),
            );
            $this->assertDoesNotMatchRegularExpression(
                '~^(?:back-office\.|search\.)(?:genres|audiences|novel-types|languages|novel-generator-steps)(?:\.|$)~',
                $route->getName() ?? '',
            );
        }
    }

    #[DataProvider('retainedRoutes')]
    public function test_a_retained_route_has_the_expected_uri_and_method(string $name, string $uri, string $method): void
    {
        $route = Route::getRoutes()->getByName($name);

        $this->assertNotNull($route);
        $this->assertSame($uri, $route->uri());
        $this->assertContains($method, $route->methods());
    }

    public static function retainedRoutes(): array
    {
        return [
            ['back-office.novels.index', 'back-office/novels', 'GET'],
            ['back-office.novels.create', 'back-office/novels/create', 'GET'],
            ['back-office.novels.create.generate', 'back-office/novels/create/generate', 'POST'],
            ['back-office.novels.edit', 'back-office/novels/{slug}/edit', 'GET'],
            ['back-office.novels.generate', 'back-office/novels/{slug}/generate', 'PATCH'],
            ['back-office.novels.stop', 'back-office/novels/{slug}/stop', 'PATCH'],
            ['back-office.novels.delete', 'back-office/novels/{slug}/delete', 'DELETE'],
            ['back-office.ai-prompts.index', 'back-office/ai-prompts', 'GET'],
            ['back-office.ai-prompts.save', 'back-office/ai-prompts/save', 'POST'],
            ['back-office.ai-prompts.details', 'back-office/ai-prompts/{slug}/details', 'GET'],
            ['back-office.ai-prompts.edit', 'back-office/ai-prompts/{slug}/edit', 'GET'],
            ['back-office.ai-prompts.update', 'back-office/ai-prompts/{slug}/update', 'PATCH'],
            ['search.ai-brains', 'search/ai-brains', 'GET'],
            ['search.ai-prompts', 'search/ai-prompts', 'GET'],
            ['search.novel-statuses', 'search/novel-statuses', 'GET'],
            ['search.activity-log-events', 'search/activity-log-events', 'GET'],
            ['search.activity-log-subject-types', 'search/activity-log-subject-types', 'GET'],
            ['back-office.activity-logs.index', 'back-office/activity-logs/index', 'GET'],
            ['back-office.activity-logs.show-all', 'back-office/activity-logs/{modelSlug}/show-all/{recordSlug}', 'GET'],
            ['back-office.activity-logs.details', 'back-office/activity-logs/{slug}/details', 'GET'],
            ['back-office.activity-logs.delete', 'back-office/activity-logs/{slug}/delete', 'DELETE'],
        ];
    }
}
