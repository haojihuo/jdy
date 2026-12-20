<?php

namespace App\Domain\Generation\Precheck\Rules;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\ColumnTreeNormalizer;
use App\Domain\Generation\Precheck\PrecheckIssue;
use App\Domain\Generation\Precheck\PrecheckReport;
use App\Domain\Generation\Precheck\PrecheckRule;

/**
 * 目录树规则。
 *
 * 这一类的错误最贵：栏目建错了，下游的表单定义、审批流、打印模板全都挂在错的
 * 节点上，回滚也回滚不干净。所以宁可在这里卡死。
 */
class OutlineRules implements PrecheckRule
{
    /** 平台 system_apps.name 上限 */
    private const MAX_APP_NAME = 50;

    /** 平台栏目名硬上限（company-service 的 max:100），超过会被接口拒收 */
    private const MAX_COLUMN_NAME = 100;

    /** 超过这个长度只是左侧目录里显示不好看，属于建议而非错误 */
    private const COMFORTABLE_COLUMN_NAME = 20;

    /** client_node_id 上限，导入靠它做幂等续传 */
    private const MAX_KEY_LENGTH = 64;

    private const SOFT_MAX_COLUMNS = 60;

    public function category(): string
    {
        return PrecheckIssue::CATEGORY_OUTLINE;
    }

    public function check(Blueprint $blueprint, PrecheckReport $report): void
    {
        $columns = $blueprint->columns();
        $report->stat('columns', count($columns));

        $this->checkAppName($blueprint, $report);

        if ($columns === []) {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'outline.empty',
                '目录树是空的，没有任何栏目可以导入。',
                '回到目录树阶段重新生成，或手工添加至少一张表单。',
                PrecheckIssue::locator('outline'),
            ));

            return;
        }

        if ($blueprint->formColumns() === []) {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'outline.no_forms',
                '目录树里只有分组，没有任何表单，导入后是一套空壳。',
                '至少把一个分组下面加一张表单。',
                PrecheckIssue::locator('outline'),
            ));
        }

        if (count($columns) > self::SOFT_MAX_COLUMNS) {
            $report->add(PrecheckIssue::warning(
                $this->category(),
                'outline.too_many',
                '共有 '.count($columns).' 个栏目，一次导入偏多，建议先导核心模块再逐步扩展。',
                '在目录树阶段删掉暂时不用的栏目。',
                PrecheckIssue::locator('outline'),
            ));
        }

        $keys = [];
        $namesByParent = [];

        foreach ($columns as $index => $column) {
            $key = (string) ($column['key'] ?? '');
            $name = (string) ($column['name'] ?? '');
            $nodeType = (string) ($column['node_type'] ?? '');
            $locator = PrecheckIssue::locator('outline', ['column_key' => $key, 'column_index' => $index]);

            if ($key === '') {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'outline.key_empty',
                    '第 '.($index + 1)." 个栏目（{$name}）没有标识，导入无法去重。",
                    '回到目录树阶段重新生成这个栏目。',
                    $locator,
                ));
            } elseif (mb_strlen($key) > self::MAX_KEY_LENGTH) {
                // key 会写进 client_node_id，超长会被数据库截断，续传时就对不上了
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'outline.key_too_long',
                    "栏目「{$name}」的标识超过 ".self::MAX_KEY_LENGTH.' 个字符。',
                    '缩短这个栏目的标识。',
                    $locator,
                ));
            } elseif (isset($keys[$key])) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'outline.key_duplicate',
                    "栏目标识 {$key} 重复出现，导入时会被当成同一个栏目。",
                    '给其中一个栏目改一个不同的标识。',
                    $locator,
                ));
            }

            $keys[$key] = true;

            if ($name === '') {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'outline.name_empty',
                    "栏目 {$key} 没有名称。",
                    '给这个栏目起个名字。',
                    $locator,
                ));
            } elseif (mb_strlen($name) > self::MAX_COLUMN_NAME) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'outline.name_too_long',
                    "栏目名「{$name}」超过 ".self::MAX_COLUMN_NAME.' 个字符，接口会拒收。',
                    '把名字精简到 '.self::MAX_COLUMN_NAME.' 字符以内。',
                    $locator,
                ));
            } elseif (mb_strlen($name) > self::COMFORTABLE_COLUMN_NAME) {
                // 只是左侧目录里显示不好看，不该拦住整次导入
                $report->add(PrecheckIssue::warning(
                    $this->category(),
                    'outline.name_long',
                    "栏目名「{$name}」较长，左侧目录里会被截断显示。",
                    '精简到 '.self::COMFORTABLE_COLUMN_NAME.' 字以内更好看。',
                    $locator,
                ));
            }

            // dashboard / aggregate 不是模型给的：目录阶段一律按表单处理，这两种
            // 是产物阶段按生成出来的报表补上去的页面栏目（见 PageBuilder）
            if (! in_array($nodeType, [
                ColumnTreeNormalizer::NODE_GROUP,
                ColumnTreeNormalizer::NODE_FORM,
                ColumnTreeNormalizer::NODE_FLOW_FORM,
                'dashboard',
                'aggregate',
            ], true)) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'outline.node_type_invalid',
                    "栏目「{$name}」的类型 {$nodeType} 不是平台支持的栏目类型。",
                    '把类型改成 group / form / flow_form 之一。',
                    $locator,
                ));
            }

            $parent = (string) ($column['parent_key'] ?? '');

            // 同一个父节点下不能有同名栏目：用户在左侧树里会看到两个一样的条目
            $bucket = $parent.'/'.$name;

            if ($name !== '' && isset($namesByParent[$bucket])) {
                $report->add(PrecheckIssue::warning(
                    $this->category(),
                    'outline.name_duplicate',
                    "同一层级下有两个叫「{$name}」的栏目。",
                    '给其中一个改名，否则左侧目录里会看到两个一样的条目。',
                    $locator,
                ));
            }

            $namesByParent[$bucket] = true;
        }

        $this->checkParents($columns, $keys, $report);
    }

    private function checkAppName(Blueprint $blueprint, PrecheckReport $report): void
    {
        $name = trim($blueprint->appName());

        if ($name === '') {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'outline.app_name_empty',
                '应用还没有名称。',
                '在目录树阶段填写应用名称。',
                PrecheckIssue::locator('outline'),
            ));

            return;
        }

        if (mb_strlen($name) > self::MAX_APP_NAME) {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'outline.app_name_too_long',
                '应用名称超过 '.self::MAX_APP_NAME.' 个字。',
                '把应用名称精简到 '.self::MAX_APP_NAME.' 字以内。',
                PrecheckIssue::locator('outline'),
            ));
        }
    }

    /**
     * @param  array<int, array>  $columns
     * @param  array<string, bool>  $keys
     */
    private function checkParents(array $columns, array $keys, PrecheckReport $report): void
    {
        $byKey = array_column($columns, null, 'key');

        foreach ($columns as $index => $column) {
            $parent = (string) ($column['parent_key'] ?? '');

            if ($parent === '') {
                continue;
            }

            $key = (string) ($column['key'] ?? '');
            $name = (string) ($column['name'] ?? '');
            $locator = PrecheckIssue::locator('outline', ['column_key' => $key, 'column_index' => $index]);

            if (! isset($keys[$parent])) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'outline.parent_missing',
                    "栏目「{$name}」的父节点 {$parent} 不存在。",
                    '把它挂到一个存在的分组下，或改成顶层栏目。',
                    $locator,
                ));

                continue;
            }

            // 平台的硬规则：只有分组能当父节点
            if (($byKey[$parent]['node_type'] ?? '') !== ColumnTreeNormalizer::NODE_GROUP) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'outline.parent_not_group',
                    "栏目「{$name}」挂在表单「".($byKey[$parent]['name'] ?? $parent).'」下面，但只有分组能当父节点。',
                    '把父节点改成一个分组，或把它提到顶层。',
                    $locator,
                ));
            }
        }
    }
}
