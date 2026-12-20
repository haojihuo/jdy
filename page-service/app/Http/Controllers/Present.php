<?php

namespace App\Http\Controllers;

use App\Models\Page;
use App\Models\PageVersion;

/** 页面、版本、数据源回给调用方时的样子。两个控制器共用。 */
final class Present
{
    /** @return array<string, mixed> */
    public static function page(Page $page): array
    {
        return [
            'id' => $page->id,
            'system_id' => $page->system_id,
            'column_id' => $page->column_id,
            'name' => $page->name,
            'status' => $page->status,
            'current_version_id' => $page->current_version_id,
            'published_version_id' => $page->published_version_id,
            'published_at' => $page->published_at?->toIso8601String(),
            'created_at' => $page->created_at?->toIso8601String(),
            'updated_at' => $page->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function version(PageVersion $version, Page $page, bool $full = false): array
    {
        $out = [
            'id' => $version->id,
            'page_id' => $version->page_id,
            'version_no' => $version->version_no,
            'build_status' => $version->build_status,
            'build_errors' => $version->build_errors ?? [],
            'runtime_version' => $version->runtime_version,
            'bundle_bytes' => (int) $version->bundle_bytes,
            'origin' => $version->origin,
            'note' => $version->note,
            'created_by' => $version->created_by,
            'created_at' => $version->created_at?->toIso8601String(),
            'is_current' => $version->id === $page->current_version_id,
            'is_published' => $version->id === $page->published_version_id,
        ];
        if ($full) {
            $out['manifest'] = $version->manifest;
            $out['source'] = $version->source;
            // 总条数按谁的范围算；null = 改造前存的，没有设置，按全部数据
            $out['data_scope'] = $version->resolved['data_scope'] ?? null;
            $out['sources'] = self::sources($version->resolved['sources'] ?? []);
        }

        return $out;
    }

    /**
     * 数据源给页面（和写页面的人）看的那部分：名字、字段、能传哪些参数。
     * 固定条件、表单定义号、字段在平台里的内部编号不给——页面用不着，也不该知道。
     *
     * @param  list<array<string, mixed>>  $sources
     * @return list<array<string, mixed>>
     */
    public static function sources(array $sources): array
    {
        $out = [];
        foreach ($sources as $s) {
            $params = [];
            foreach (($s['params'] ?? []) as $name => $p) {
                $params[$name] = ['op' => $p['op'], 'fields' => array_column($p['fields'], 'name')];
            }
            $out[] = [
                'key' => $s['key'],
                'kind' => $s['kind'],
                'label' => $s['label'] ?? '',
                // 表单数据源读的是哪个栏目（平台页面按数据源名字打开一条记录时要用；它不往沙箱里发）。数据流没有
                'column_id' => ($s['kind'] ?? '') === 'form' ? (int) ($s['column_id'] ?? 0) : null,
                'fields' => array_map(fn (array $f): array => ['name' => $f['name'], 'label' => $f['label'], 'type' => $f['kind']], $s['fields']),
                'params' => (object) $params,
                'sortable' => array_column($s['sortable'] ?? [], 'name'),
                'page_size' => (int) $s['page_size'],
                'uses_me' => (bool) ($s['uses_me'] ?? false),
            ];
        }

        return $out;
    }
}
