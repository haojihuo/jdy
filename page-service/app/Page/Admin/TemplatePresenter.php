<?php

namespace App\Page\Admin;

use App\Models\PageTemplate;

/** 平台示例页模板回给平台后台 / 企业时的样子（平台后台 X5） */
final class TemplatePresenter
{
    /** @return array<string, mixed> */
    public static function admin(PageTemplate $t, bool $full = false): array
    {
        $out = self::base($t) + [
            'status' => $t->status,
            'sort' => $t->sort,
            'use_count' => $t->use_count,
            'source_page_id' => $t->source_page_id,
            'source_version_id' => $t->source_version_id,
            'created_by' => $t->created_by,
            'updated_by' => $t->updated_by,
            'published_by' => $t->published_by,
            'published_at' => $t->published_at?->toIso8601String(),
            'created_at' => $t->created_at?->toIso8601String(),
            'updated_at' => $t->updated_at?->toIso8601String(),
        ];
        if ($full) {
            $out['manifest'] = $t->manifest;
            $out['source'] = $t->source;
        }

        return $out;
    }

    /** 企业看到的：不带平台内部的编号（源页面、谁存的） */
    public static function tenant(PageTemplate $t, bool $full = false): array
    {
        $out = self::base($t) + ['published_at' => $t->published_at?->toIso8601String()];
        if ($full) {
            $out['manifest'] = $t->manifest;
            $out['source'] = $t->source;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function base(PageTemplate $t): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'category' => $t->category,
            'description' => $t->description,
            'runtime_version' => $t->runtime_version,
            'source_bytes' => strlen((string) $t->source),
            'sources' => self::sources(is_array($t->manifest) ? $t->manifest : []),
        ];
    }

    /**
     * 清单里读哪些数据（只给名字和类型）：企业复制过去以后要把这些换成自己企业的表单 / 数据流。
     *
     * @param  array<string, mixed>  $manifest
     * @return list<array{name: string, kind: string}>
     */
    public static function sources(array $manifest): array
    {
        $out = [];
        foreach (is_array($manifest['sources'] ?? null) ? $manifest['sources'] : [] as $s) {
            if (! is_array($s)) {
                continue;
            }
            $from = is_array($s['from'] ?? null) ? $s['from'] : [];
            $out[] = [
                'name' => mb_substr((string) ($s['key'] ?? $s['name'] ?? ''), 0, 60),
                'kind' => isset($from['flow']) ? 'flow' : 'form',
            ];
        }

        return $out;
    }
}
