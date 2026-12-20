<?php

namespace App\LowCode\FormsEngine;

use Illuminate\Support\Facades\Cache;

/**
 * 表单 Schema 服务（local 模式）。
 * 提供表单结构的读取、保存与默认模板能力。
 */
class FormSchemaService
{
    /**
     * 按 key 获取表单 Schema，优先读取缓存，其次回退默认定义。
     */
    public function getSchema(string $key): ?array
    {
        return Cache::get("form:schema:{$key}") ?? $this->defaultSchemas()[$key] ?? null;
    }

    /**
     * 保存表单 Schema 到缓存。
     */
    public function saveSchema(string $key, array $schema): array
    {
        Cache::put("form:schema:{$key}", $schema, 3600);

        return array_merge(['key' => $key], $schema);
    }

    /**
     * 返回系统默认表单 Schema 集合（带缓存）。
     *
     * @return array<string, array<string, mixed>>
     */
    private function defaultSchemas(): array
    {
        return Cache::remember('form:schemas:defaults', 3600, fn () => [
            'demo_order' => [
                'key' => 'demo_order',
                'layout' => 'vertical',
                'fields' => [
                    ['name' => 'title', 'type' => 'string', 'label' => '标题', 'required' => true],
                    ['name' => 'status', 'type' => 'select', 'label' => '状态', 'options' => ['draft', 'submitted']],
                ],
            ],
            'demo_order_line' => [
                'key' => 'demo_order_line',
                'layout' => 'grid',
                'fields' => [
                    ['name' => 'sku', 'type' => 'string', 'label' => 'SKU'],
                    ['name' => 'qty', 'type' => 'number', 'label' => '数量'],
                ],
            ],
        ]);
    }
}
