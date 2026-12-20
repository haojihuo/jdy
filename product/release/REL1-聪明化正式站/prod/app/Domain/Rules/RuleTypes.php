<?php

namespace App\Domain\Rules;

use App\Domain\Generation\Contract\FieldTypeVocabulary;

/**
 * 生成规则的类型、各类型的机检参数、默认注入阶段、给界面用的模板。
 *
 * 规则 = 一句给模型看的话（content，必有）+ 可选的机检参数（params）。
 * 有 params 的规则在产出后逐条机检（RuleChecker）；只有 content 的规则只进提示词。
 */
final class RuleTypes
{
    public const NAMING = 'naming';

    public const REQUIRED_FIELD = 'required_field';

    public const FIELD_TYPE = 'field_type';

    public const FLOW = 'flow';

    public const DASHBOARD = 'dashboard';

    public const FORBIDDEN = 'forbidden';

    public const CUSTOM_PAGE = 'custom_page';

    public const OTHER = 'other';

    /** 规则能注入的阶段（fit = 能力匹配，custom_page = 自定义页面需求书） */
    public const STAGES = ['clarify', 'outline', 'fields', 'artifacts', 'fit', 'custom_page'];

    /** @return array<string, array{label: string, desc: string, stages: list<string>, params: array<string, string>}> */
    public static function all(): array
    {
        return [
            self::NAMING => [
                'label' => '命名规范',
                'desc' => '系统、表单或字段名称的长度、前后缀、禁用字符。',
                'stages' => ['outline', 'fields'],
                'params' => ['target' => 'form|field|app', 'max_length' => 'int', 'prefix' => 'string', 'suffix' => 'string', 'forbid_chars' => 'string'],
            ],
            self::REQUIRED_FIELD => [
                'label' => '必带字段',
                'desc' => '某类表单必须带的字段（如每张表单都要有「备注」）。',
                'stages' => ['fields'],
                'params' => ['label' => 'string', 'field_type' => 'string', 'applies_to' => 'all|form|flow_form', 'form_name_contains' => 'string'],
            ],
            self::FIELD_TYPE => [
                'label' => '字段类型约定',
                'desc' => '名称里带某个词的字段必须用某种类型（如带「金额」的用数字）。',
                'stages' => ['fields'],
                'params' => ['label_contains' => 'string', 'field_type' => 'string'],
            ],
            self::FLOW => [
                'label' => '流程约定',
                'desc' => '审批流的约定（如金额超过 X 要加一级审批）。',
                'stages' => ['outline', 'artifacts'],
                'params' => ['field_label_contains' => 'string', 'threshold' => 'number', 'min_approval_nodes' => 'int'],
            ],
            self::DASHBOARD => [
                'label' => '看板约定',
                'desc' => '至少要有几个仪表盘 / 几张图表。',
                'stages' => ['artifacts'],
                'params' => ['min_dashboards' => 'int', 'min_charts' => 'int'],
            ],
            self::FORBIDDEN => [
                'label' => '禁止项',
                'desc' => '名称里不许出现的词（系统、表单、字段）。',
                'stages' => ['outline', 'fields', 'fit', 'custom_page'],
                'params' => ['words' => 'string[]', 'targets' => 'form|field|app[]'],
            ],
            self::CUSTOM_PAGE => [
                'label' => '自定义页面使用约束',
                'desc' => '自定义页面最多几个、能不能用。',
                'stages' => ['fit', 'custom_page'],
                'params' => ['max_pages' => 'int', 'disallow' => 'bool'],
            ],
            self::OTHER => [
                'label' => '其他',
                'desc' => '只写给模型看的约定，不做机检。',
                'stages' => [],
                'params' => [],
            ],
        ];
    }

    public static function exists(string $type): bool
    {
        return isset(self::all()[$type]);
    }

    /** @return list<string> */
    public static function defaultStages(string $type): array
    {
        return self::all()[$type]['stages'] ?? [];
    }

    /**
     * 把界面提交的参数收成这个类型认的那几个键，类型不对的丢掉。
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public static function normalize(string $type, array $params): array
    {
        $out = [];
        $str = static fn (mixed $v, int $max = 60): string => mb_substr(trim(is_scalar($v) ? (string) $v : ''), 0, $max);
        $int = static fn (mixed $v, int $min, int $max): ?int => is_numeric($v) ? max($min, min($max, (int) $v)) : null;

        switch ($type) {
            case self::NAMING:
                $target = $str($params['target'] ?? 'form', 10);
                $out['target'] = in_array($target, ['form', 'field', 'app'], true) ? $target : 'form';
                if (($n = $int($params['max_length'] ?? null, 1, 100)) !== null) {
                    $out['max_length'] = $n;
                }
                foreach (['prefix', 'suffix', 'forbid_chars'] as $k) {
                    if (($v = $str($params[$k] ?? '', 20)) !== '') {
                        $out[$k] = $v;
                    }
                }
                break;
            case self::REQUIRED_FIELD:
                if (($label = $str($params['label'] ?? '', 30)) !== '') {
                    $out['label'] = $label;
                }
                $ft = FieldTypeVocabulary::normalize($str($params['field_type'] ?? '', 30));
                if ($ft !== null && $str($params['field_type'] ?? '') !== '') {
                    $out['field_type'] = $ft;
                }
                $applies = $str($params['applies_to'] ?? 'all', 10);
                $out['applies_to'] = in_array($applies, ['all', 'form', 'flow_form'], true) ? $applies : 'all';
                if (($v = $str($params['form_name_contains'] ?? '', 30)) !== '') {
                    $out['form_name_contains'] = $v;
                }
                break;
            case self::FIELD_TYPE:
                if (($v = $str($params['label_contains'] ?? '', 30)) !== '') {
                    $out['label_contains'] = $v;
                }
                $ft = FieldTypeVocabulary::normalize($str($params['field_type'] ?? '', 30));
                if ($ft !== null && $str($params['field_type'] ?? '') !== '') {
                    $out['field_type'] = $ft;
                }
                break;
            case self::FLOW:
                if (($v = $str($params['field_label_contains'] ?? '', 30)) !== '') {
                    $out['field_label_contains'] = $v;
                }
                if (is_numeric($params['threshold'] ?? null)) {
                    $out['threshold'] = (float) $params['threshold'];
                }
                $out['min_approval_nodes'] = $int($params['min_approval_nodes'] ?? 2, 1, 10) ?? 2;
                break;
            case self::DASHBOARD:
                foreach (['min_dashboards' => 10, 'min_charts' => 20] as $k => $max) {
                    if (($n = $int($params[$k] ?? null, 0, $max)) !== null) {
                        $out[$k] = $n;
                    }
                }
                break;
            case self::FORBIDDEN:
                $words = is_array($params['words'] ?? null) ? $params['words'] : preg_split('/[,，、\s]+/u', $str($params['words'] ?? '', 500));
                $out['words'] = array_values(array_unique(array_filter(array_map(static fn ($w): string => $str($w, 20), (array) $words), static fn (string $w): bool => $w !== '')));
                $targets = is_array($params['targets'] ?? null) ? $params['targets'] : ['form', 'field', 'app'];
                $out['targets'] = array_values(array_intersect(['form', 'field', 'app'], array_map('strval', $targets))) ?: ['form', 'field', 'app'];
                break;
            case self::CUSTOM_PAGE:
                if (($n = $int($params['max_pages'] ?? null, 0, 50)) !== null) {
                    $out['max_pages'] = $n;
                }
                if (filter_var($params['disallow'] ?? false, FILTER_VALIDATE_BOOL)) {
                    $out['disallow'] = true;
                }
                break;
        }

        return $out;
    }

    /** 这条规则能不能机检（类型对、关键参数齐） */
    public static function checkable(array $rule): bool
    {
        $p = (array) ($rule['params'] ?? []);

        return match ((string) ($rule['type'] ?? '')) {
            self::NAMING => isset($p['max_length']) || isset($p['prefix']) || isset($p['suffix']) || isset($p['forbid_chars']),
            self::REQUIRED_FIELD => isset($p['label']),
            self::FIELD_TYPE => isset($p['label_contains'], $p['field_type']),
            self::FLOW => isset($p['field_label_contains']),
            self::DASHBOARD => isset($p['min_dashboards']) || isset($p['min_charts']),
            self::FORBIDDEN => ($p['words'] ?? []) !== [],
            self::CUSTOM_PAGE => isset($p['max_pages']) || ! empty($p['disallow']),
            default => false,
        };
    }

    /**
     * 界面「从模板添加」用的几条常见规则（不入库，选了才建）。
     *
     * @return list<array<string, mixed>>
     */
    public static function templates(): array
    {
        return [
            ['type' => self::REQUIRED_FIELD, 'title' => '每张表单都带备注', 'content' => '每张表单都要有一个「备注」多行文本字段。', 'params' => ['label' => '备注', 'field_type' => 'textarea', 'applies_to' => 'all']],
            ['type' => self::FIELD_TYPE, 'title' => '金额字段用数字', 'content' => '名称里带「金额」的字段一律用数字类型，保留两位小数。', 'params' => ['label_contains' => '金额', 'field_type' => 'number']],
            ['type' => self::FLOW, 'title' => '大额加一级审批', 'content' => '流程表单里有金额字段的，金额超过 10000 元时审批流至少要有两级审批（部门负责人 + 分管领导）。', 'params' => ['field_label_contains' => '金额', 'threshold' => 10000, 'min_approval_nodes' => 2]],
            ['type' => self::NAMING, 'title' => '表单名不超过 12 个字', 'content' => '表单名称不超过 12 个字，不用「管理」「信息」这类空词结尾。', 'params' => ['target' => 'form', 'max_length' => 12]],
            ['type' => self::DASHBOARD, 'title' => '至少一个驾驶舱', 'content' => '每套系统至少要有一个总览驾驶舱，至少两张图表。', 'params' => ['min_dashboards' => 1, 'min_charts' => 2]],
            ['type' => self::FORBIDDEN, 'title' => '禁止测试字样', 'content' => '名称里不要出现「测试」「临时」「demo」。', 'params' => ['words' => ['测试', '临时', 'demo'], 'targets' => ['form', 'field', 'app']]],
            ['type' => self::CUSTOM_PAGE, 'title' => '自定义页面从严', 'content' => '能用表单、流程表单、仪表盘、聚合页、打印模板、数据工厂做到的一律不用自定义页面；一套系统最多 3 个自定义页面。', 'params' => ['max_pages' => 3]],
        ];
    }
}
