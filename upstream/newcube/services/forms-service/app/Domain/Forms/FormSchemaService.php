<?php

namespace App\Domain\Forms;

use Illuminate\Support\Facades\Cache;

class FormSchemaService
{
    public function getSchema(string $key): ?array
    {
        return Cache::get("form:schema:{$key}") ?? $this->defaultSchemas()[$key] ?? null;
    }

    public function saveSchema(string $key, array $schema): array
    {
        Cache::put("form:schema:{$key}", $schema, 3600);

        return array_merge(['key' => $key], $schema);
    }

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
