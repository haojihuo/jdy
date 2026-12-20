<?php

namespace App\Domain\Generation\Modify\Ops;

use App\Domain\Generation\Artifacts\Dashboard\DashboardThemes;
use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 看板改前改后差了什么，用业务话说（ChangeDiff 的看板一段、方案对账、「配色这次改到了没有」都用它）。
 *
 * 组件按编号对（老看板没有编号时两边按同一规则补，见 DashboardOps::withIds）。
 * 因为单据被删而跟着消失的组件不在这里说 —— ChangeDiff 的连带一段已经说过了。
 */
final class DashboardDiff
{
    /** 比较组件「内容」时不看的键 */
    private const LAYOUT_KEYS = ['position', 'size'];

    /**
     * @return list<array{text: string, names: list<string>, ref: string, board: string, kind: string}>
     */
    public static function items(Blueprint $before, Blueprint $after): array
    {
        $old = self::boards($before);
        $new = self::boards($after);
        $out = [];

        foreach ($new as $key => $board) {
            $name = (string) ($board['name'] ?? $key);

            if (! isset($old[$key])) {
                $out[] = self::item('board_added', '新建了看板「'.$name.'」（'.count($board['widgets']).' 个组件：'.self::titles($board['widgets'], 4).'）', [$name], $key, $key);

                continue;
            }

            $was = $old[$key];
            $themeNow = (string) ($board['theme'] ?? '');
            $themeWas = (string) ($was['theme'] ?? '');

            if ($themeNow !== $themeWas && $themeNow !== '') {
                $out[] = self::item('theme', '「'.$name.'」换成了「'.DashboardThemes::label($themeNow).'」主题'
                    .(DashboardThemes::isDark($themeNow) ? '（深色大屏风格）' : ''), [$name, DashboardThemes::label($themeNow)], $key, $key);
            }

            if ((string) ($board['color_scheme'] ?? '') !== (string) ($was['color_scheme'] ?? '') && (string) ($board['color_scheme'] ?? '') !== '') {
                $scheme = (string) $board['color_scheme'];
                $out[] = self::item('scheme', '「'.$name.'」的图表配色换成「'.(DashboardThemes::SCHEMES[$scheme][0] ?? $scheme).'」', [$name], $key, $key);
            }

            $wasById = [];

            foreach ($was['widgets'] as $w) {
                $wasById[(string) $w['id']] = $w;
            }

            $nowIds = [];

            foreach ($board['widgets'] as $w) {
                $id = (string) $w['id'];
                $nowIds[] = $id;
                $title = (string) ($w['title'] ?? $w['content'] ?? $id);

                if (! isset($wasById[$id])) {
                    $out[] = self::item('widget_added', '「'.$name.'」加了'.DashboardThemes::kindLabel((string) $w['kind'], $w['variant'] ?? null).'「'.$title.'」'
                        .DashboardDescriber::plain($after, $w), [$name, $title], $key.'#'.$id, $key);

                    continue;
                }

                $changes = self::changes($wasById[$id], $w, $after);

                if ($changes !== []) {
                    $out[] = self::item('widget_changed', '「'.$name.'」里的「'.(string) ($wasById[$id]['title'] ?? $title).'」'.implode('，', $changes), [$name, $title], $key.'#'.$id, $key);
                }
            }

            foreach ($was['widgets'] as $w) {
                $id = (string) $w['id'];

                if (in_array($id, $nowIds, true)) {
                    continue;
                }

                // 单据没了跟着消失的，连带那一段说过了
                $form = (string) ($w['column_key'] ?? '');

                if (($w['kind'] ?? '') !== 'text' && $form !== '' && ! $after->isFormColumn($form)) {
                    continue;
                }

                // 用到的字段被删了跟着走的，也是连带那一段说（dashboard_cascade，带确认）
                if (($w['kind'] ?? '') !== 'text' && ! \App\Domain\Generation\Artifacts\Dashboard\WidgetSpec::stillValid($after, $w)) {
                    continue;
                }

                $title = (string) ($w['title'] ?? $w['content'] ?? $id);
                $out[] = self::item('widget_removed', '「'.$name.'」去掉了「'.$title.'」', [$name, $title], $key.'#'.$id, $key);
            }

            if (self::layoutMoved($was['widgets'], $board['widgets'])) {
                $out[] = self::item('layout', '「'.$name.'」调整了组件的先后和大小：'.self::titles($board['widgets'], 5), [$name], $key.'#layout', $key);
            }
        }

        foreach ($old as $key => $board) {
            if (! isset($new[$key])) {
                $name = (string) ($board['name'] ?? $key);
                // 取数的单据 / 字段都没了、跟着退场的（删表单连带）：照实说，但不算用户要确认的丢失
                $alive = array_filter($board['widgets'], static fn (array $w): bool => ($w['kind'] ?? '') !== 'text'
                    && \App\Domain\Generation\Artifacts\Dashboard\WidgetSpec::stillValid($after, $w));
                $out[] = $alive === []
                    ? self::item('board_dropped', '看板「'.$name.'」取数的单据没了，跟着去掉', [$name], $key, $key)
                    : self::item('board_removed', '删掉了看板「'.$name.'」', [$name], $key, $key);
            }
        }

        return $out;
    }

    /** 这一改有没有动到看板（「配色这次改到了没有」） */
    public static function touched(Blueprint $before, Blueprint $after): bool
    {
        return self::items($before, $after) !== [];
    }

    /** 这一组操作里有没有看板操作 */
    public static function hasOps(array $ops): bool
    {
        foreach ($ops as $op) {
            if (is_array($op) && DashboardOps::handles((string) ($op['op'] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, array<string, mixed>>  key => 看板（组件补齐编号）
     */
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

    /** @return list<string> */
    private static function changes(array $was, array $now, ?Blueprint $after = null): array
    {
        $strip = static fn (array $w): array => array_diff_key($w, array_flip(self::LAYOUT_KEYS));

        if ($strip($was) == $strip($now)) {
            return [];
        }

        $out = [];
        $kindWas = DashboardThemes::kindLabel((string) ($was['kind'] ?? ''), $was['variant'] ?? null);
        $kindNow = DashboardThemes::kindLabel((string) ($now['kind'] ?? ''), $now['variant'] ?? null);

        if ($kindWas !== $kindNow) {
            $out[] = '从'.$kindWas.'换成'.$kindNow;
        }

        if (($was['title'] ?? '') !== ($now['title'] ?? '')) {
            $out[] = '标题改成「'.($now['title'] ?? '').'」';
        }

        if (($was['content'] ?? '') !== ($now['content'] ?? '')) {
            $out[] = '文字改成「'.mb_substr((string) ($now['content'] ?? ''), 0, 30).'」';
        }

        $bindingWas = DashboardDescriber::binding(array_diff_key($was, array_flip(['color_scheme'])));
        $bindingNow = DashboardDescriber::binding(array_diff_key($now, array_flip(['color_scheme'])));

        if ($bindingWas !== $bindingNow) {
            $plainNow = DashboardDescriber::plain($after, array_diff_key($now, array_flip(['color_scheme'])));
            $out[] = '取数改成'.($plainNow !== '' ? $plainNow : '默认');
        }

        if (($was['color_scheme'] ?? '') !== ($now['color_scheme'] ?? '')) {
            $scheme = (string) ($now['color_scheme'] ?? '');
            $out[] = $scheme === '' ? '配色恢复跟随看板' : '配色换成「'.(DashboardThemes::SCHEMES[$scheme][0] ?? $scheme).'」';
        }

        if (($was['limit'] ?? null) !== ($now['limit'] ?? null)) {
            $out[] = isset($now['limit']) ? '只显示前 '.$now['limit'].' 个' : '显示全部';
        }

        return $out === [] ? ['设置改了'] : $out;
    }

    private static function layoutMoved(array $was, array $now): bool
    {
        $ids = static fn (array $ws): array => array_map(static fn (array $w): string => (string) $w['id'], $ws);
        $common = array_values(array_intersect($ids($was), $ids($now)));
        $orderWas = array_values(array_filter($ids($was), static fn (string $id): bool => in_array($id, $common, true)));
        $orderNow = array_values(array_filter($ids($now), static fn (string $id): bool => in_array($id, $common, true)));

        if ($orderWas !== $orderNow) {
            return true;
        }

        $sizes = static function (array $ws): array {
            $out = [];

            foreach ($ws as $w) {
                $out[(string) $w['id']] = [(int) ($w['size']['w'] ?? $w['position']['w'] ?? 0), (int) ($w['size']['h'] ?? $w['position']['h'] ?? 0)];
            }

            return $out;
        };

        $a = $sizes($was);
        $b = $sizes($now);

        foreach ($common as $id) {
            // 只认高度和「要的宽度」变了：同一行别的组件增删引起的拉伸不算用户调了大小
            if ($a[$id][1] !== $b[$id][1] || (isset($now[array_search($id, $ids($now), true)]['size']) && isset($was[array_search($id, $ids($was), true)]['size']) && $a[$id][0] !== $b[$id][0])) {
                return true;
            }
        }

        return false;
    }

    private static function titles(array $widgets, int $limit): string
    {
        // 复测 F12（HK12 轻微）：没标题的文字组件（content 是空的 / 是数组）出了空名「」——没有名字的组件不列
        $titles = [];
        foreach ($widgets as $w) {
            $name = trim((string) (is_string($w['title'] ?? null) && trim($w['title']) !== '' ? $w['title'] : (is_string($w['content'] ?? null) ? strip_tags($w['content']) : '')));
            if ($name !== '') {
                $titles[] = '「'.mb_substr($name, 0, 14).'」';
            }
        }

        return implode('', array_slice($titles, 0, $limit)).(count($titles) > $limit ? '等' : '');
    }

    private static function item(string $kind, string $text, array $names, string $ref, string $board): array
    {
        return ['kind' => $kind, 'text' => $text, 'names' => array_values(array_filter($names)), 'ref' => $ref, 'board' => $board];
    }
}
