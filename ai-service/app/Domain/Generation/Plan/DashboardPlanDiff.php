<?php

namespace App\Domain\Generation\Plan;

use App\Domain\Generation\Artifacts\Dashboard\DashboardThemes;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\Ops\DashboardDescriber;
use App\Domain\Generation\Modify\Ops\DashboardOps;

/**
 * 计划模式里的看板原型页（W1）：改前改后每块看板一页，组件当「填写项」列出来（加 / 改 / 删 / 不变），
 * 带主题和摆放位置，前端可以按 position 画一张缩略布局。
 *
 * 和 PlanDiff 的单据页同一个形状（name / kind / group / state / fields / _lines …），kind = dashboard；
 * 每个组件条目多带 widget（kind、variant、title、position、绑定口径的人话），页上多带 theme。
 */
final class DashboardPlanDiff
{
    /**
     * @return array<string, array<string, mixed>>  看板 key => 原型页
     */
    public static function pages(Blueprint $base, Blueprint $cand, bool $published): array
    {
        $old = self::boards($base);
        $new = self::boards($cand);
        $pages = [];

        foreach (array_values(array_unique([...array_keys($old), ...array_keys($new)])) as $key) {
            $was = $old[$key] ?? null;
            $now = $new[$key] ?? null;
            $board = $now ?? $was;
            $name = (string) ($board['name'] ?? $key);
            $wasById = [];

            foreach ($was['widgets'] ?? [] as $w) {
                $wasById[(string) $w['id']] = $w;
            }

            $fields = [];
            $lines = [];

            foreach ($now['widgets'] ?? [] as $w) {
                $id = (string) $w['id'];
                $prev = $wasById[$id] ?? null;
                unset($wasById[$id]);
                $status = match (true) {
                    $was === null || $prev === null => 'add',
                    self::content($prev) !== self::content($w) => 'change',
                    default => 'same',
                };
                $entry = self::entry($key, $w, $status);
                $fields[] = $entry;

                if ($status !== 'same' && $was !== null) {
                    $lines[] = $entry['text'];
                }
            }

            foreach ($wasById as $w) {
                $entry = self::entry($key, $w, 'delete');
                $fields[] = $entry;
                $lines[] = $entry['text'];
            }

            $themeWas = (string) ($was['theme'] ?? '');
            $themeNow = (string) ($now['theme'] ?? '');

            if ($was !== null && $now !== null && $themeWas !== $themeNow) {
                $lines[] = '整页换成「'.DashboardThemes::label($themeNow).'」主题';
            }

            if ($was !== null && $now !== null && self::layout($was['widgets']) !== self::layout($now['widgets'])
                && array_filter($fields, static fn (array $f): bool => $f['status'] !== 'same') === []) {
                $lines[] = '调整了先后和大小';
            }

            $state = match (true) {
                $was === null => 'new',
                $now === null => 'removed',
                $lines !== [] => 'changed',
                default => 'same',
            };

            $pages[$key] = [
                'name' => $name,
                'kind' => 'dashboard',
                'group' => '驾驶舱',
                'state' => $state,
                'header_note' => match ($state) {
                    'new' => '新的看板，下面是要摆的图表。',
                    'removed' => '这块看板整块删掉（单据里的数据不受影响）。',
                    default => null,
                },
                'estimated' => false,
                // 看板不存数据，没有「多少条记录受影响」
                'records' => ['status' => 'not_applicable'],
                'fields' => $fields,
                'flow' => null,
                'prints' => [],
                'theme' => [
                    'key' => $themeNow !== '' ? $themeNow : $themeWas,
                    'label' => DashboardThemes::label($themeNow !== '' ? $themeNow : ($themeWas !== '' ? $themeWas : DashboardThemes::CLEAN)),
                    'dark' => DashboardThemes::isDark($themeNow !== '' ? $themeNow : $themeWas),
                    'before' => $themeWas !== '' ? $themeWas : null,
                ],
                '_lines' => $state === 'new'
                    ? ['新看板：'.implode('、', array_slice(array_map(static fn (array $f): string => $f['label'], $fields), 0, 4)).(count($fields) > 4 ? '……' : '')]
                    : array_values(array_unique($lines)),
            ];
        }

        unset($published);

        return $pages;
    }

    /** @return array<string, array<string, mixed>> */
    private static function boards(Blueprint $blueprint): array
    {
        $out = [];

        foreach ($blueprint->dashboards() as $board) {
            $key = (string) ($board['__columnKey'] ?? '');

            if ($key !== '') {
                $board['widgets'] = DashboardOps::withIds(is_array($board['widgets'] ?? null) ? array_values($board['widgets']) : []);
                $out[$key] = $board;
            }
        }

        return $out;
    }

    private static function entry(string $board, array $w, string $status): array
    {
        $kind = DashboardThemes::kindLabel((string) ($w['kind'] ?? ''), $w['variant'] ?? null);
        $title = (string) ($w['title'] ?? '') !== '' ? (string) $w['title'] : (string) ($w['content'] ?? $w['id']);
        $text = match ($status) {
            'add' => '加'.$kind.'「'.$title.'」',
            'delete' => '去掉「'.$title.'」',
            'change' => '「'.$title.'」改成'.$kind.DashboardDescriber::plain(null, $w),
            default => $kind.'「'.$title.'」',
        };

        return [
            'id' => $board.':'.$w['id'],
            'ref' => (string) $w['id'],
            'label' => $title,
            'status' => $status,
            'type' => ['plain' => $kind, 'tech' => '看板组件'],
            'text' => $text,
            'required' => false,
            'full_row' => (int) ($w['position']['w'] ?? 0) >= 60,
            'parent' => null,
            'widget' => [
                'kind' => (string) ($w['kind'] ?? ''),
                'variant' => $w['variant'] ?? null,
                'title' => $title,
                'binding' => \App\Support\Text::trim(DashboardDescriber::plain(null, $w), '（）'),
                'position' => is_array($w['position'] ?? null) ? $w['position'] : null,
            ],
        ];
    }

    /** 组件内容（不看摆放） */
    private static function content(array $w): string
    {
        unset($w['position'], $w['size']);
        ksort($w);

        return (string) json_encode($w, JSON_UNESCAPED_UNICODE);
    }

    private static function layout(array $widgets): string
    {
        return (string) json_encode(array_map(static fn (array $w): array => [$w['id'], $w['position'] ?? null], $widgets));
    }
}
