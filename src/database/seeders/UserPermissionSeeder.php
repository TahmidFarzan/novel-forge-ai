<?php

namespace Database\Seeders;

use App\Helpers\UserPermissionHelper;
use App\Models\UserPermission;
use Illuminate\Database\Seeder;

class UserPermissionSeeder extends Seeder
{
    public function run(): void
    {
        foreach (UserPermissionHelper::modules() as $module) {
            foreach (UserPermissionHelper::modulesPermissions($module->id) as $modulePermission) {
                UserPermission::query()->firstOrCreate([
                    'module' => $module->id,
                    'access' => $modulePermission->id,
                ]);
            }
        }
    }
}
