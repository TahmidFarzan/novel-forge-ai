<?php

namespace Database\Seeders;

use App\Helpers\SeederHelper;
use App\Models\AiBrain;
use App\Models\AiBrainOutputType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AiBrainAiBrainOutputTypeSeeder extends Seeder
{
    public function run(): void
    {
        if (config('database.default') === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = OFF;');
            DB::table('ai_brain_ai_brain_output_type')->delete();
            DB::statement('PRAGMA foreign_keys = ON;');
        }

        if (config('database.default') === 'mysql') {
            DB::statement('SET FOREIGN_KEY_CHECKS=0;');
            DB::table('ai_brain_ai_brain_output_type')->truncate();
            DB::statement('SET FOREIGN_KEY_CHECKS=1;');
        }

        if (in_array(config('database.default'), ['pgsql', 'sqlsrv'])) {
            DB::table('ai_brain_ai_brain_output_type')->truncate();
        }

        foreach (SeederHelper::aiBrains() as $seedAiBrain) {
            $aiBrain = AiBrain::where('model', $seedAiBrain->model)->first();

            if (! $aiBrain) {
                continue;
            }

            $aiBrainOutputTypeIds = AiBrainOutputType::whereIn('slug', (array) ($seedAiBrain->output_type ?? []))
                ->pluck('id')
                ->toArray();

            $aiBrain->aiBrainOutputTypes()->sync($aiBrainOutputTypeIds);
        }
    }
}
