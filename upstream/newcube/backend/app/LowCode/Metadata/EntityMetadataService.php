<?php

namespace App\LowCode\Metadata;

use Illuminate\Support\Facades\Cache;

/**
 * 实体元数据服务（local 模式）。
 * 提供元数据读取与注册的轻量实现。
 */
class EntityMetadataService
{
    /**
     * 获取实体元数据列表（带缓存）。
     *
     * @return array<int, array<string, mixed>>
     */
    public function listEntities(): array
    {
        return Cache::remember('metadata:entities:v1', 60, function () {
            return [
                [
                    'key' => 'demo_order',
                    'title' => '演示主表',
                    'storage' => 'mysql',
                    'table' => 'demo_orders',
                ],
                [
                    'key' => 'demo_order_line',
                    'title' => '演示子表',
                    'storage' => 'mongodb',
                    'collection' => 'demo_order_lines',
                    'parent' => ['entity' => 'demo_order', 'fk' => 'master_id'],
                ],
            ];
        });
    }

    /**
     * 注册实体定义并清理元数据缓存。
     *
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    public function registerEntity(array $definition): array
    {
        Cache::forget('metadata:entities:v1');

        return array_merge(['registered' => true], $definition);
    }
}
