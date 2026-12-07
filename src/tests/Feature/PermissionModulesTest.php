<?php

namespace Tests\Feature;

use App\Helpers\UserPermissionHelper;
use App\Models\User;
use App\Models\UserPermission;
use App\Services\SearchService;
use Database\Seeders\UserPermissionSeeder;
use Illuminate\Http\Request;
use Tests\Concerns\UsesNovelFixtures;
use Tests\TestCase;

class PermissionModulesTest extends TestCase
{
    use UsesNovelFixtures;

    private const MODULES = [
        'User', 'Ai Brain', 'Kdp Layout', 'Document Style', 'Ai Prompt', 'Ai Brain Output Type', 'Novel',
    ];

    public function test_only_current_permission_modules_are_defined_in_php_and_vue(): void
    {
        $this->assertEqualsCanonicalizing(self::MODULES, UserPermissionHelper::modules()->pluck('id')->all());

        $source = file_get_contents(resource_path('js/composables/useUserPermissions.js'));
        preg_match('/export const groups = \{(.*?)\}/s', $source, $groups);
        preg_match_all("/:\s*'([^']+)'/", $groups[1] ?? '', $modules);
        $this->assertEqualsCanonicalizing(self::MODULES, $modules[1]);

        $this->assertDoesNotMatchRegularExpression('/\bcan\w+(Genre|Audience|Language|NovelType|NovelGeneratorStep)\b/', $source);
    }

    public function test_repeated_seeding_preserves_permission_ids_and_assignments_without_duplicates(): void
    {
        $this->setUpNovelFixtures();

        $user = User::factory()->create();
        $retained = UserPermission::factory()->create(['module' => 'Novel', 'access' => 'View']);
        $archived = UserPermission::factory()->create(['module' => 'Genre', 'access' => 'View']);
        $expectedIds = [$retained->id, $archived->id];
        $user->userPermissions()->attach($expectedIds);

        $this->seed(UserPermissionSeeder::class);
        $before = UserPermission::query()->orderBy('id')->get()->modelKeys();
        $this->seed(UserPermissionSeeder::class);

        $this->assertSame($before, UserPermission::query()->orderBy('id')->get()->modelKeys());
        $this->assertEqualsCanonicalizing($expectedIds, $user->userPermissions()->get()->modelKeys());

        $live = app(SearchService::class)->userPermissionsByGroup(Request::create('/'));
        $this->assertEqualsCanonicalizing(self::MODULES, array_keys($live));
        $this->assertContains($retained->id, array_column($live['Novel'], 'id'));
        $this->assertSame('Genre', $archived->fresh()->module);

        $expectedCount = UserPermissionHelper::modules()->sum(fn ($module) => UserPermissionHelper::modulesPermissions($module->id)->count()
        );
        $this->assertDatabaseCount('user_permissions', $expectedCount + 1);
    }
}
