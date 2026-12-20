<?php

namespace App\Domain\CubeBuild;

use App\Domain\Generation\Contract\FieldTypeVocabulary;

/**
 * 动作白名单（契约 37 · 6.7）。不在这里的动作存不进去：没有发布、启用、删除栏目、新建审批版本、完整 Schema。
 *
 * 参数规格：键 => [类型, 必填, 上限...]。写之前先想清楚网关那边放不放行（TicketService::opsFor）。
 */
final class ActionCatalog
{
    public const SPANS = ['1/4', '1/3', '1/2', '2/3', '3/4', 'full'];

    public const OPTION_TYPES = ['radio', 'checkbox', 'select', 'multi_select'];

    /** 标题、说明之外不能设宽度的类型 */
    public const FULL_ONLY = ['subform', 'tabs', 'divider'];

    public const MEMBER_TYPES = ['member_picker', 'member_multi'];

    /** 能当审批条件的字段类型 => 可用的比较方式（与 condition-ops.ts 一致） */
    private const TEXT_OPS = ['eq', 'ne', 'in', 'notIn', 'contains', 'notContains', 'empty', 'notEmpty'];

    private const SET_OPS = ['containsAny', 'containsAll', 'eq', 'empty', 'notEmpty'];

    private const ID_OPS = ['eq', 'ne', 'in', 'notIn', 'empty', 'notEmpty'];

    public const CONDITION_OPS = [
        'input_text' => self::TEXT_OPS, 'radio' => self::TEXT_OPS, 'select' => self::TEXT_OPS, 'serial_number' => self::TEXT_OPS,
        'textarea' => ['contains', 'notContains', 'empty', 'notEmpty'],
        'number' => ['eq', 'ne', 'gt', 'gte', 'lt', 'lte', 'between', 'empty', 'notEmpty'],
        'date_time' => ['eq', 'ne', 'gte', 'lte', 'between', 'empty', 'notEmpty'],
        'checkbox' => self::SET_OPS, 'multi_select' => self::SET_OPS, 'member_multi' => self::SET_OPS, 'department_multi' => self::SET_OPS,
        'member_picker' => self::ID_OPS, 'department_picker' => self::ID_OPS,
    ];

    /** 动作 => [哪种批能用, 是否落库, 参数规格] */
    private const ACTIONS = [
        'tree.addGroup' => [['structure'], true, ['name' => ['text', true, 100]]],
        'tree.newForm' => [['form'], true, ['flow' => ['bool', true], 'group' => ['key', false]]],
        'tree.openForm' => [['form'], false, ['column_id' => ['column', true]]],
        'form.rename' => [['form'], true, ['name' => ['text', true, 100]]],
        'field.add' => [['form'], false, ['field' => ['key', true], 'type' => ['type', true], 'into' => ['key', false], 'before' => ['key', false]]],
        'field.select' => [['form'], false, ['field' => ['key', true]]],
        'field.setLabel' => [['form'], false, ['field' => ['key', true], 'value' => ['text', true, 100]]],
        'field.setPlaceholder' => [['form'], false, ['field' => ['key', true], 'value' => ['text', true, 200]]],
        'field.setDescription' => [['form'], false, ['field' => ['key', true], 'value' => ['text', true, 500]]],
        'field.setSwitch' => [['form'], false, ['field' => ['key', true], 'name' => ['enum', true, ['必填', '可见', '只读']], 'on' => ['bool', true]]],
        'field.setSpan' => [['form'], false, ['field' => ['key', true], 'value' => ['enum', true, self::SPANS]]],
        'field.setOptions' => [['form'], false, ['field' => ['key', true], 'options' => ['texts', true, 200, 60]]],
        'field.setDefaultOption' => [['form'], false, ['field' => ['key', true], 'value' => ['text', true, 60]]],
        'field.setFormula' => [['form'], false, ['field' => ['key', true], 'formula' => ['text', true, 1000]]],
        'field.setRelation' => [['form'], false, ['field' => ['key', true], 'radio' => ['key', true], 'option' => ['text', true, 60]]],
        'field.setSource' => [['form'], false, ['field' => ['key', true], 'form' => ['key', true], 'form_name' => ['text', true, 100], 'column_id' => ['column', false], 'display' => ['texts', true, 10, 100]]],
        'field.setFillRules' => [['form'], false, ['field' => ['key', true], 'rules' => ['fills', true, 20]]],
        'field.move' => [['form'], false, ['field' => ['key', true], 'before' => ['key', true]]],
        'field.remove' => [['form'], false, ['field' => ['key', true]]],
        'form.save' => [['form'], true, []],
        'approval.open' => [['approval'], false, ['system_app_id' => ['int', true], 'column_id' => ['column', true], 'column_name' => ['text', false, 100]]],
        'approval.add_node' => [['approval'], false, ['key' => ['key', true], 'name' => ['text', true, 50], 'in' => ['key', false], 'after' => ['key', false]]],
        'approval.set_approver' => [['approval'], false, ['node' => ['key', true], 'source' => ['enum', true, ['member', 'memberField', 'initiator', 'deptLeader']], 'members' => ['members', false, 50], 'field_id' => ['field', false], 'level' => ['level', false], 'strategy' => ['enum', false, ['all', 'any', 'order']]]],
        'approval.add_condition' => [['approval'], false, ['key' => ['key', true], 'after' => ['key', false], 'branches' => ['branches', true]]],
        'approval.set_branch' => [['approval'], false, ['branch' => ['key', true], 'fallback' => ['bool', false], 'logic' => ['enum', false, ['all', 'any']], 'rules' => ['rules', false, 10]]],
        'approval.set_fields' => [['approval'], false, ['node' => ['key', true], 'fields' => ['accesses', true, 50]]],
        'approval.save_draft' => [['approval'], true, []],
        'approval.verify' => [['approval'], false, []],
    ];

    public static function has(string $action): bool
    {
        return isset(self::ACTIONS[$action]);
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::ACTIONS);
    }

    public static function writes(string $action): bool
    {
        return self::ACTIONS[$action][1] ?? false;
    }

    public static function allowedIn(string $action, string $batchKind): bool
    {
        return in_array($batchKind, self::ACTIONS[$action][0] ?? [], true);
    }

    /** 一条参数规格都不对时返回大白话原因，没问题返回 null。$params 里不许有多余的键 */
    public static function checkParams(string $action, mixed $params): ?string
    {
        $spec = self::ACTIONS[$action][2] ?? null;
        if ($spec === null) {
            return '不认识的动作';
        }
        if (! is_array($params) || ($params !== [] && array_is_list($params))) {
            return '参数格式不对';
        }
        if (($extra = array_diff(array_keys($params), array_keys($spec))) !== []) {
            return '多了参数 '.mb_substr(implode('、', $extra), 0, 60);
        }
        foreach ($spec as $key => $rule) {
            if (! array_key_exists($key, $params) || $params[$key] === null) {
                if ($rule[1]) {
                    return '缺参数 '.$key;
                }

                continue;
            }
            if (! self::valueOk($params[$key], $rule)) {
                return '参数 '.$key.' 不对';
            }
        }

        return null;
    }

    /** @param array<int, mixed> $rule */
    private static function valueOk(mixed $v, array $rule): bool
    {
        return match ($rule[0]) {
            'text' => self::text($v, $rule[2]),
            'key' => self::key($v),
            'bool' => is_bool($v),
            'int' => is_int($v) && $v > 0,
            'level' => is_int($v) && $v >= 1 && $v <= 10,
            'enum' => is_string($v) && in_array($v, $rule[2], true),
            'type' => is_string($v) && FieldTypeVocabulary::isValid($v),
            'column' => (is_int($v) && $v > 0) || self::ref($v, 'column') !== null,
            'field' => (is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $v) === 1) || self::ref($v, 'field') !== null,
            'texts' => self::texts($v, $rule[2], $rule[3]),
            'fills' => is_array($v) && array_is_list($v) && $v !== [] && count($v) <= $rule[2]
                && array_filter($v, static fn ($r) => ! is_array($r) || array_diff(array_keys($r), ['from', 'to']) !== [] || ! self::text($r['from'] ?? null, 100) || ! self::key($r['to'] ?? null)) === [],
            'members' => is_array($v) && array_is_list($v) && $v !== [] && count($v) <= $rule[2]
                && array_filter($v, static fn ($m) => ! is_array($m) || array_diff(array_keys($m), ['id', 'name']) !== [] || ! is_int($m['id'] ?? null) || $m['id'] <= 0 || ! self::text($m['name'] ?? null, 100)) === [],
            'branches' => self::branches($v),
            'accesses' => is_array($v) && array_is_list($v) && $v !== [] && count($v) <= $rule[2]
                && array_filter($v, static fn ($f) => ! is_array($f) || array_diff(array_keys($f), ['field_id', 'access']) !== [] || ! self::valueOk($f['field_id'] ?? null, ['field']) || ! in_array($f['access'] ?? null, ['editable', 'readonly', 'hidden'], true)) === [],
            'rules' => is_array($v) && array_is_list($v) && $v !== [] && count($v) <= $rule[2]
                && array_filter($v, static fn ($r) => ! self::conditionRule($r)) === [],
            default => false,
        };
    }

    /**
     * 文本里不许出现的（S11-5，复测后改成不用名单）：控制字符；任何「<字母」「</」「<!」「<?」开头的标签；
     * 任何 HTML 实体（&#… 和 &名字;，以及不带分号也会被浏览器认的 &lt &gt &amp &quot &apos &nbsp，后面跟什么都拒，如 a&lta）；
     * javascript: / vbscript: / data:text/html 链接（中间夹空白也算）；on 开头的事件属性（onerror= 之类）。
     * 界面本来会转义，这里再挡一层。代价：「a<b」「online=是」这类写法会被拒，单独的 & 和「单价<1000」不受影响。
     */
    private const UNSAFE_TEXT = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|<\s*([!?\/]|[a-z])|&#|&[a-z][a-z0-9]{0,31};|&(lt|gt|amp|quot|apos|nbsp)'
        .'|(j\s*a\s*v\s*a|v\s*b)\s*s\s*c\s*r\s*i\s*p\s*t\s*:|d\s*a\s*t\s*a\s*:\s*text\s*\/\s*html|(^|[\s"\'\/<;])on[a-z]{3,}\s*=/iu';

    private static function text(mixed $v, int $max): bool
    {
        // 控制字符（含换行以外的）和标签一律不收：这些字会打进真实页面
        return is_string($v) && trim($v) !== '' && mb_strlen($v) <= $max && preg_match(self::UNSAFE_TEXT, $v) === 0;
    }

    public static function key(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $v) === 1;
    }

    private static function texts(mixed $v, int $max, int $len): bool
    {
        return is_array($v) && array_is_list($v) && $v !== [] && count($v) <= $max
            && array_filter($v, static fn ($s) => ! self::text($s, $len)) === []
            && count(array_unique($v)) === count($v);
    }

    private static function branches(mixed $v): bool
    {
        if (! is_array($v) || ! array_is_list($v) || count($v) < 2 || count($v) > 6) {
            return false;
        }
        foreach ($v as $i => $b) {
            if (! is_array($b) || array_diff(array_keys($b), ['key', 'name', 'fallback']) !== [] || ! self::key($b['key'] ?? null) || ! self::text($b['name'] ?? null, 50)) {
                return false;
            }
            // 恰好一条兜底，且在最后：没有兜底，条件没覆盖的单子会卡住
            if ((($b['fallback'] ?? false) === true) !== ($i === count($v) - 1)) {
                return false;
            }
        }

        return count(array_unique(array_column($v, 'key'))) === count($v);
    }

    private static function conditionRule(mixed $r): bool
    {
        if (! is_array($r) || array_diff(array_keys($r), ['field_id', 'op', 'value', 'value2']) !== [] || ! self::valueOk($r['field_id'] ?? null, ['field'])) {
            return false;
        }
        $op = $r['op'] ?? null;
        if (! is_string($op) || ! in_array($op, array_merge(...array_values(self::CONDITION_OPS)), true)) {
            return false;
        }
        if (in_array($op, ['empty', 'notEmpty'], true)) {
            return true;
        }

        return self::text($r['value'] ?? null, 200) && ($op !== 'between' || self::text($r['value2'] ?? null, 200));
    }

    /** {"$ref": "column:repair"} → "repair"；不是这种引用返回 null */
    public static function ref(mixed $v, string $kind): ?string
    {
        if (! is_array($v) || array_keys($v) !== ['$ref'] || ! is_string($v['$ref'])) {
            return null;
        }
        $pattern = $kind === 'column' ? '/^column:([A-Za-z][A-Za-z0-9_]{0,63})$/' : '/^field:([A-Za-z][A-Za-z0-9_]{0,63}\.[A-Za-z][A-Za-z0-9_]{0,63})$/';

        return preg_match($pattern, $v['$ref'], $m) === 1 ? $m[1] : null;
    }
}
