<?php

namespace Database\Seeders;

use App\Helpers\SeederHelper;
use App\Models\AiPrompt;
use Illuminate\Database\Seeder;

class AiPromptSeeder extends Seeder
{
    public function run(): void
    {
        foreach (SeederHelper::aiPrompts() as $source) {
            $defaults = AiPrompt::factory()->make([
                'name' => $source->name,
                'code' => $source->code,
                'prompt' => $source->prompt,
            ]);

            AiPrompt::query()->firstOrCreate(['name' => $source->name], $defaults->getAttributes());
        }
    }
}
