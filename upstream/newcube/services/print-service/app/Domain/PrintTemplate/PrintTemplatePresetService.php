<?php

namespace App\Domain\PrintTemplate;

use App\Domain\PrintTemplate\Exceptions\PrintTemplateNotFoundException;
use App\Models\PrintTemplatePreset;

/**
 * 平台预置模板只读目录：列表不返回完整 JSON，详情才返回 data。
 */
class PrintTemplatePresetService
{
    /**
     * @return list<array<string, mixed>>
     */
    public function list(?string $category = null): array
    {
        return PrintTemplatePreset::query()
            ->where('is_active', true)
            ->when(
                $category !== null && $category !== '' && $category !== 'all',
                static fn ($query) => $query->where('category', $category)
            )
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get([
                'id',
                'code',
                'name',
                'category',
                'description',
                'cover_color',
                'sort_order',
            ])
            ->map(fn (PrintTemplatePreset $preset): array => $this->toListItem($preset))
            ->all();
    }

    /**
     * @return array{preset: array<string, mixed>, data: array<string, mixed>}
     */
    public function show(int $id): array
    {
        $preset = PrintTemplatePreset::query()
            ->where('is_active', true)
            ->find($id);

        if ($preset === null) {
            throw new PrintTemplateNotFoundException('preset not found');
        }

        return [
            'preset' => $this->toListItem($preset),
            'data' => is_array($preset->data) ? $preset->data : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function toListItem(PrintTemplatePreset $preset): array
    {
        return [
            'id' => (int) $preset->id,
            'code' => $preset->code,
            'name' => $preset->name,
            'category' => $preset->category,
            'description' => $preset->description,
            'cover_color' => $preset->cover_color,
            'sort_order' => (int) $preset->sort_order,
        ];
    }
}
