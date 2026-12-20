<?php

namespace App\Domain\Metadata;

use Illuminate\Support\Facades\Cache;

class EntityMetadataService
{
    public function listEntities(): array
    {
        return Cache::remember('metadata:entities:v1', 60, function () {
            return [
                [
                    'key' => 'demo_order',
                    'title' => '演示主表a',
                    'storage' => 'mysql',
                    'table' => 'demo_orders',
                ],
                [
                    'key' => 'demo_order_line',
                    'title' => '演示子表b',
                    'storage' => 'mongodb',
                    'collection' => 'demo_order_lines',
                    'parent' => ['entity' => 'demo_order', 'fk' => 'master_id'],
                ],
            ];
        });
    }

    public function registerEntity(array $definition): array
    {
        Cache::forget('metadata:entities:v1');

        return array_merge(['registered' => true], $definition);
    }
}
