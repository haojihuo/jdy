<?php

namespace App\Domain\Generation;

use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Cache;

/**
 * 「AI 系统设置」卡片要展示的那一点点蓝图信息。
 *
 * 蓝图整份几百 KB（几十张表单），列表页只要：系统名、各类产物数量、顶层目录名、
 * 第一块仪表盘的部件布局（前端用它画一张「原型图」缩略）。按蓝图 id 缓存 —— 蓝图
 * 版本一旦落库就不会改，缓存不用失效。
 */
class SystemCardSummary
{
    private const TTL = 86400;

    /** 卡片显示名：用户在产品编辑里填的 > 蓝图里的 app.name > 会话标题 */
    public function displayName(AiGenSession $session): string
    {
        $name = trim((string) $session->system_name);
        if ($name !== '') {
            return $name;
        }

        $appName = trim((string) ($this->overview($session)['app_name'] ?? ''));
        if ($appName !== '') {
            return $appName;
        }

        return (string) ($session->title ?: '未命名系统');
    }

    /**
     * @return array{
     *   app_name: string|null,
     *   counts: array<string, int>,
     *   groups: list<string>,
     *   dashboard: array{name: string, widgets: list<array{kind: string, x: int, y: int, w: int, h: int}>}|null
     * }
     */
    public function overview(AiGenSession $session): array
    {
        $blueprintId = $this->blueprintId($session);
        if ($blueprintId === null) {
            return self::empty();
        }

        return Cache::remember("ai:system-card:{$blueprintId}", self::TTL, function () use ($blueprintId): array {
            $bp = AiGenBlueprint::query()->find($blueprintId);
            $json = is_array($bp?->blueprint_json) ? $bp->blueprint_json : [];

            return self::summarize($json);
        });
    }

    /** @param  array<string, mixed>  $blueprint */
    public static function summarize(array $blueprint): array
    {
        $counts = [];
        foreach (['forms', 'dashboards', 'aggregate_pages', 'data_flows', 'approval_flows', 'print_templates'] as $k) {
            $counts[$k] = is_array($blueprint[$k] ?? null) ? count($blueprint[$k]) : 0;
        }

        $groups = [];
        foreach (is_array($blueprint['columns'] ?? null) ? $blueprint['columns'] : [] as $col) {
            if (! is_array($col)) {
                continue;
            }
            $depth = (int) ($col['depth'] ?? (($col['parent_key'] ?? null) === null ? 0 : 1));
            $name = trim((string) ($col['name'] ?? ''));
            if ($depth === 0 && $name !== '') {
                $groups[] = $name;
            }
            if (count($groups) >= 8) {
                break;
            }
        }

        $dashboard = null;
        $first = (is_array($blueprint['dashboards'] ?? null) ? $blueprint['dashboards'] : [])[0] ?? null;
        if (is_array($first)) {
            $widgets = [];
            foreach (is_array($first['widgets'] ?? null) ? $first['widgets'] : [] as $w) {
                if (! is_array($w)) {
                    continue;
                }
                $pos = is_array($w['position'] ?? null) ? $w['position'] : [];
                $widgets[] = [
                    'kind' => (string) ($w['kind'] ?? 'metric'),
                    'x' => max(0, (int) ($pos['x'] ?? 0)),
                    'y' => max(0, (int) ($pos['y'] ?? 0)),
                    'w' => max(1, (int) ($pos['w'] ?? 12)),
                    'h' => max(1, (int) ($pos['h'] ?? 8)),
                ];
                if (count($widgets) >= 12) {
                    break;
                }
            }
            $dashboard = ['name' => (string) ($first['name'] ?? ''), 'widgets' => $widgets];
        }

        $appName = trim((string) ($blueprint['app']['name'] ?? ''));

        return [
            'app_name' => $appName !== '' ? $appName : null,
            'counts' => $counts,
            'groups' => $groups,
            'dashboard' => $dashboard,
        ];
    }

    /** 已发布的看发布那一版（CUBE 里实际是它），没发布的看最新一版 */
    private function blueprintId(AiGenSession $session): ?int
    {
        if ($session->published_blueprint_id !== null && $session->published_blueprint_id > 0) {
            return (int) $session->published_blueprint_id;
        }

        $id = AiGenBlueprint::query()
            ->where('session_id', $session->id)
            ->orderByDesc('version')
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    private static function empty(): array
    {
        return [
            'app_name' => null,
            'counts' => ['forms' => 0, 'dashboards' => 0, 'aggregate_pages' => 0, 'data_flows' => 0, 'approval_flows' => 0, 'print_templates' => 0],
            'groups' => [],
            'dashboard' => null,
        ];
    }
}
