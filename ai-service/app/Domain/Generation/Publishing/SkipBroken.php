<?php

namespace App\Domain\Generation\Publishing;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\DocRules;
use App\Support\Text;

/**
 * 「先发布，有问题的先不建」：哪些能先不建、拿掉以后蓝图长什么样。
 *
 * 只有拿掉以后不丢数据、不影响审批的才算：打印模板、报表（连它自己的报表页）、永远不会触发的自动生成规则。
 * 只要还有一条别的错误（字段、关联、审批、目录），整个就不给跳，先修那一条。
 * 不放松任何一道检查：拿掉以后重新自检，0 错误才发得出去。纯函数。
 */
final class SkipBroken
{
    public const PRINT = 'print';

    public const REPORT = 'report';

    public const RULE = 'rule';

    /**
     * @return list<array{kind: string, id: string, form: string, form_name: string, name: string, reason: string}> 要先不建的几样；不能跳（或没有错误）是空
     */
    public static function plan(Blueprint $bp): array
    {
        $out = [];
        foreach (self::hits($bp) ?? [] as $key => $hit) {
            $out[$key] ??= array_diff_key($hit, ['at' => 0]);
        }

        return array_values($out);
    }

    /** 按 plan 同一套判断拿掉；依赖它的一起拿掉 */
    public static function strip(Blueprint $bp): Blueprint
    {
        $drop = [self::PRINT => [], self::REPORT => [], self::RULE => []];
        foreach (self::hits($bp) ?? [] as $hit) {
            $drop[$hit['kind']][$hit['at']] = true;
        }

        if ($drop[self::PRINT] !== []) {
            $bp = $bp->with('print_templates', array_values(array_diff_key($bp->printTemplates(), $drop[self::PRINT])));
        }
        if ($drop[self::RULE] !== []) {
            $bp = DocRules::put($bp, array_values(array_diff_key(DocRules::all($bp), $drop[self::RULE])));
        }
        if ($drop[self::REPORT] !== []) {
            $flows = $bp->dataFlows();
            $left = array_values(array_diff_key($flows, $drop[self::REPORT]));
            $gone = array_map(static fn (int $i): string => (string) ($flows[$i]['pattern_code'] ?? ''), array_keys($drop[self::REPORT]));
            $bp = self::dropPages($bp->with('data_flows', $left), array_diff($gone, array_column($left, 'pattern_code'), ['']));
        }

        return $bp;
    }

    /** @return array<string, array<string, mixed>>|null 有一条不能跳就是 null */
    private static function hits(Blueprint $bp): ?array
    {
        $out = $n = [];
        foreach ($bp->precheckIssues() as $issue) {
            if (! is_array($issue) || ($issue['level'] ?? '') !== 'error') {
                continue;
            }
            $hit = self::locate($bp, $issue);
            if ($hit === null) {
                return null;
            }
            $why = (string) ($issue['message'] ?? '');
            $n[$hit['kind'].'|'.$hit['at']] = ($n[$hit['kind'].'|'.$hit['at']] ?? 0) + 1;
            // 报表不建，照着它画的报表页也跟着不建：一起说清楚
            $pages = $hit['kind'] !== self::REPORT || $hit['id'] === '' ? [] : array_filter($bp->aggregatePages(), static fn (array $p): bool => ($p['pattern_code'] ?? '') === $hit['id']);
            $why .= $pages === [] ? '' : '（报表页「'.implode('」「', array_column($pages, 'name')).'」要用它，也先不建）';
            $out[$hit['kind'].'|'.$hit['at']] ??= $hit + ['reason' => $why];
        }
        // 同一样有好几处问题：写出第一处，再说一共几处
        foreach ($out as $key => $hit) {
            $out[$key]['reason'] = $n[$key] > 1 ? Text::rtrim($hit['reason'], '。').'，等 '.$n[$key].' 处。' : $hit['reason'];
        }

        return $out;
    }

    /** @param array<int, string> $codes 报表没了，照着它画的报表页也不建；分组空了一起收掉 */
    private static function dropPages(Blueprint $bp, array $codes): Blueprint
    {
        $pages = array_filter($bp->aggregatePages(), static fn (array $p): bool => in_array((string) ($p['pattern_code'] ?? ''), $codes, true));
        if ($pages === []) {
            return $bp;
        }
        $keys = array_column($pages, '__columnKey');
        $parents = [];
        foreach ($bp->columns() as $c) {
            if (in_array($c['key'] ?? '', $keys, true)) {
                $parents[] = (string) ($c['parent_key'] ?? '');
            }
        }
        $columns = array_filter($bp->columns(), static fn (array $c): bool => ! in_array($c['key'] ?? '', $keys, true));
        $used = array_column($columns, 'parent_key');
        $columns = array_filter($columns, static fn (array $c): bool => ! in_array($c['key'] ?? '', $parents, true) || in_array($c['key'], $used, true));

        return $bp->with('aggregate_pages', array_values(array_diff_key($bp->aggregatePages(), $pages)))->with('columns', array_values($columns));
    }

    /** @return array{kind: string, at: int, id: string, form: string, form_name: string, name: string}|null */
    private static function locate(Blueprint $bp, array $issue): ?array
    {
        $loc = is_array($issue['locator'] ?? null) ? $issue['locator'] : [];
        $form = (string) ($loc['column_key'] ?? '');
        $formName = DocRules::formName($bp, $form);
        $at = is_int($loc['artifact_index'] ?? null) ? $loc['artifact_index'] : -1;
        $kind = $loc['artifact_kind'] ?? '';

        // 打印、报表的规则码有一部分来自构建器的校验器，所以按「是哪个产物的第几份」认，不按规则码
        if ($kind === 'print_template' && ($p = $bp->printTemplates()[$at] ?? null) !== null) {
            $name = (string) ($p['name'] ?? '');

            return ['kind' => self::PRINT, 'at' => $at, 'id' => $form.'|'.$name, 'form' => $form, 'form_name' => $formName, 'name' => $name !== '' ? $name : $formName.'的打印模板'];
        }
        if ($kind === 'data_flow' && ($f = $bp->dataFlows()[$at] ?? null) !== null) {
            return ['kind' => self::REPORT, 'at' => $at, 'id' => (string) ($f['pattern_code'] ?? ''), 'form' => $form, 'form_name' => $formName, 'name' => (string) ($f['name'] ?? '') ?: '没有名字的报表'];
        }
        if (($issue['code'] ?? '') === 'doc_rule.condition_conflict') {
            foreach (DocRules::all($bp) as $i => $rule) {
                if (($rule['key'] ?? '') === ($loc['doc_rule'] ?? null)) {
                    return ['kind' => self::RULE, 'at' => $i, 'id' => (string) $rule['key'], 'form' => $form, 'form_name' => $formName, 'name' => $formName.' → '.DocRules::formName($bp, (string) ($rule['target'] ?? ''))];
                }
            }
        }

        return null;
    }

    public static function label(array $item): string
    {
        return ([self::PRINT => '打印模板', self::REPORT => '报表', self::RULE => '自动生成'][$item['kind']] ?? '').'「'.$item['name'].'」';
    }

    /** 之前先没建的，现在补上了没有；它那张单已经删了也不再提 */
    public static function present(Blueprint $bp, array $item): bool
    {
        $form = (string) ($item['form'] ?? '');
        if ($form !== '' && $bp->findColumn($form) === null) {
            return true;
        }

        return match ($item['kind'] ?? '') {
            self::PRINT => array_filter($bp->printTemplates(), static fn (array $p): bool => ($p['__columnKey'] ?? '') === $form
                // 那张单原来只有这一份：重新做的多半换了名字，有了就算补上
                && (($item['only'] ?? false) || $form.'|'.($p['name'] ?? '') === $item['id'])) !== [],
            self::REPORT => in_array($item['id'], array_column($bp->dataFlows(), 'pattern_code'), true) || in_array($item['name'], array_column($bp->dataFlows(), 'name'), true),
            self::RULE => in_array($item['id'], array_column(DocRules::all($bp), 'key'), true),
            // 认不出来的记录不提
            default => true,
        };
    }

    /** 补上要跟 AI 说的话 */
    public static function ask(array $item): string
    {
        return match ($item['kind']) {
            self::PRINT => '把「'.$item['form_name'].'」的打印模板「'.$item['name'].'」重新做一份',
            self::REPORT => '重新做一张报表「'.$item['name'].'」，数据取自「'.$item['form_name'].'」',
            default => '「'.$item['form_name'].'」要自动生成「'.(explode(' → ', $item['name'])[1] ?? '').'」，请先问我什么情况下生成',
        };
    }
}
