<?php

namespace App\Domain\Generation\Precheck;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\DocRules;

/**
 * 有唯一正确改法的几种小毛病，自检前由程序直接改好，不拿去问客户。
 *
 * 只收「改了不会改变意思」的：名字超长截短、排序号重号重排、默认打印模板留第一张、指向已删字段的带出去掉。
 * 会影响审批、数据归属的一律不在这里动。纯函数，不调模型。
 */
final class SelfHeal
{
    /** 平台上限（同 OutlineRules） */
    private const MAX_APP_NAME = 50;

    private const MAX_COLUMN_NAME = 100;

    /** @return array{0: Blueprint, 1: list<PrecheckIssue>} 改好的蓝图、要告诉客户的几句（提醒级） */
    public static function apply(Blueprint $bp): array
    {
        $said = [];
        $bp = self::names($bp, $said);
        $bp = self::orders($bp);
        $bp = self::carries($bp, $said);
        $bp = self::defaults($bp);

        return [$bp, $said];
    }

    private static function names(Blueprint $bp, array &$said): Blueprint
    {
        $app = $bp->get('app.name');
        if (is_string($app) && mb_strlen($app) > self::MAX_APP_NAME) {
            $bp = $bp->with('app.name', mb_substr($app, 0, self::MAX_APP_NAME));
            $said[] = PrecheckIssue::warning(PrecheckIssue::CATEGORY_OUTLINE, 'outline.app_name_cut', '系统名称超过 '.self::MAX_APP_NAME.' 个字，平台存不下，已经截短。', '想换个短一点的名字，直接改系统名称就行。', PrecheckIssue::locator('outline'));
        }
        $columns = $bp->columns();
        $changed = false;
        foreach ($columns as $i => $c) {
            $name = (string) ($c['name'] ?? '');
            if (mb_strlen($name) > self::MAX_COLUMN_NAME) {
                $columns[$i]['name'] = mb_substr($name, 0, self::MAX_COLUMN_NAME);
                $changed = true;
                $said[] = PrecheckIssue::warning(PrecheckIssue::CATEGORY_OUTLINE, 'outline.name_cut', '栏目「'.mb_substr($name, 0, 20).'…」的名字太长，已经截短到 '.self::MAX_COLUMN_NAME.' 个字。', '给它换个短名字更好认。', PrecheckIssue::locator('outline', ['column_key' => (string) ($c['key'] ?? '')]));
            }
        }

        return $changed ? $bp->with('columns', $columns) : $bp;
    }

    /** 排序号重了：按现在的先后重新排 1、2、3……（设计器按它排顺序，重号会把明细里的列和主表的混在一起） */
    private static function orders(Blueprint $bp): Blueprint
    {
        foreach (self::formKeys($bp) as $key) {
            $fields = $bp->fields($key);
            $orders = [];
            foreach ($fields as $i => $f) {
                $orders[$i] = (int) ($f['order'] ?? $i + 1);
            }
            if (count(array_unique($orders)) === count($orders)) {
                continue;
            }
            asort($orders); // PHP 8 的排序是稳定的：同号的保持原来的先后
            $n = 0;
            foreach (array_keys($orders) as $i) {
                $fields[$i]['order'] = ++$n;
            }
            $bp = self::putFields($bp, $key, $fields);
        }

        return $bp;
    }

    /** 带出规则指向的项已经不在了：去掉这一条，别的照旧 */
    private static function carries(Blueprint $bp, array &$said): Blueprint
    {
        $ids = [];
        foreach (self::formKeys($bp) as $key) {
            $ids[$key] = array_fill_keys(array_map(static fn (array $f): string => (string) ($f['id'] ?? ''), $bp->fields($key)), true);
        }
        foreach (array_keys($ids) as $key) {
            $fields = $bp->fields((string) $key);
            $changed = false;
            foreach ($fields as $i => $f) {
                $ss = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
                $target = (string) ($ss['__targetFormKey'] ?? '');
                $rules = $ss['mappingRules'] ?? null;
                // 选数据的来源表都没了，那是另一条必须改的错，这里不碰
                if (! is_array($rules) || ! isset($ids[$target])) {
                    continue;
                }
                $keep = array_values(array_filter($rules, static fn ($r): bool => is_array($r)
                    && isset($ids[$target][(string) ($r['sourceFieldId'] ?? '')], $ids[$key][(string) ($r['targetFieldId'] ?? '')])));
                if (count($keep) === count($rules)) {
                    continue;
                }
                $fields[$i]['specialSettings']['mappingRules'] = $keep;
                $changed = true;
                $said[] = PrecheckIssue::warning(PrecheckIssue::CATEGORY_RELATION, 'relation.mapping_dropped',
                    '表单「'.DocRules::formName($bp, (string) $key).'」的「'.($f['label'] ?? '').'」有 '.(count($rules) - count($keep)).' 项带不出来了（对应的字段已经不在），已经去掉这几条带出。',
                    '不影响使用；还想自动带，就把要带的那一项加回来。',
                    PrecheckIssue::locator('relations', ['column_key' => (string) $key, 'field_id' => (string) ($f['id'] ?? ''), 'field_code' => (string) ($f['code'] ?? '')]));
            }
            if ($changed) {
                $bp = self::putFields($bp, (string) $key, $fields);
            }
        }

        return $bp;
    }

    /** 一张单只能有一份默认打印模板：留第一份 */
    private static function defaults(Blueprint $bp): Blueprint
    {
        $prints = $bp->printTemplates();
        $has = [];
        $changed = false;
        foreach ($prints as $i => $p) {
            if (! ($p['is_default'] ?? false)) {
                continue;
            }
            $key = (string) ($p['__columnKey'] ?? '');
            if (isset($has[$key])) {
                $prints[$i]['is_default'] = false;
                $changed = true;
            }
            $has[$key] = true;
        }

        return $changed ? $bp->with('print_templates', $prints) : $bp;
    }

    /** @return list<string> */
    private static function formKeys(Blueprint $bp): array
    {
        return array_values(array_filter(array_map(static fn (array $c): string => (string) ($c['key'] ?? ''), $bp->formColumns()), static fn (string $k): bool => $k !== '' && is_array($bp->form($k))));
    }

    private static function putFields(Blueprint $bp, string $key, array $fields): Blueprint
    {
        $forms = $bp->forms();
        $forms[$key]['fieldSchema'] = array_values($fields);

        return $bp->with('forms', $forms);
    }
}
