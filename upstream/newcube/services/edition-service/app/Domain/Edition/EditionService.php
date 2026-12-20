<?php

namespace App\Domain\Edition;

use Illuminate\Support\Facades\Cache;

class EditionService
{
    public function listEditions(): array
    {
        return Cache::remember('edition:list:v1', 60, function () {
            return [];
        });
    }

    public function registerEdition(array $definition): array
    {
        Cache::forget('edition:list:v1');

        return array_merge(['registered' => true], $definition);
    }
}
