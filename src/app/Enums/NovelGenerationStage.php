<?php

namespace App\Enums;

enum NovelGenerationStage: string
{
    case Foundation = 'foundation';
    case Plan = 'plan';
    case Chapters = 'chapters';
    case Complete = 'complete';

    public function label(): string
    {
        return $this->name;
    }

    public function next(): ?self
    {
        $stages = self::cases();
        $position = array_search($this, $stages, true);

        return $stages[$position + 1] ?? null;
    }
}
