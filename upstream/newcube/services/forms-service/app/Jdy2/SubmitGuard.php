<?php

namespace App\Jdy2;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 缺口第 1 项（G1，2026-12-19）：正式提交时由服务端把关，不能只靠页面。
 *
 *  1. 必填：设计器里勾了「必填」的字段（含子表里的必填列）正式提交时不能为空。
 *     判断口径与电脑端 validate-runtime.ts 一致：隐藏（设计器关掉「可见」、所在标签页 / 子表被隐藏、
 *     「关联属性」此刻把它藏起来）的不查；分割线、查询、流水号、子表容器、标签页这些不接受输入的不查；
 *     只读字段填写人改不了，也不查（新增时只读字段由服务端按默认值落库）。
 *     只在「表单页面的正式提交」（FormInstancesController 打标记）时查：导入有自己的必填检查（附件等表格填不了的不查），
 *     单据生成等内部入口（readonlyMode = none）按自己的规则写，不在这里拦。
 *  2. 成员字段关掉「允许选择自己」（specialSettings.allowSelf = false）时，提交人不能把自己选进去。
 *     编辑时只看这次新交上来、和库里不一样的值，老数据里本来就有的不追溯。
 *
 * 草稿保存一律不拦。错误按校验规则的格式回（422 FORM_RULE_VIOLATION，errors[].field = 字段标识），
 * 页面会把提示显示在对应字段下方。
 *
 * 开关：forms-service .env 的 JDY2_SUBMIT_GUARD=off 可整体关掉（默认开）。
 */
final class SubmitGuard
{
    /** FormInstancesController 在请求上打这个标记：这是表单页面（电脑端 / 手机端）的正式提交，必填要查 */
    public const REQUEST_FLAG = 'jdy2_submit_guard_page';

    private const SKIP_TYPES = ['divider', 'query', 'serial_number', 'subform', 'tabs', 'department_display'];

    private const MEMBER_TYPES = ['member_picker', 'member_multi'];

    private const ORG_TYPES = ['member_picker', 'member_multi', 'department_picker', 'department_multi'];

    public static function enabled(): bool
    {
        $mode = strtolower(trim((string) config('jdy2_submit_guard.mode', 'on')));

        return ! in_array($mode, ['off', '0', 'false', 'no'], true);
    }

    /** 这次请求是不是表单页面的正式提交（只有它查必填） */
    public static function pageSubmit(): bool
    {
        try {
            $req = request();

            return $req !== null && $req->attributes->get(self::REQUEST_FLAG) === true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $schema  扁平的字段定义（parentId 指向容器）
     * @param  array<string, mixed>  $root  提交后这张单最终的主表值（编辑时 = 库里原值 + 这次交的）
     * @param  array<string|int, mixed>|null  $subforms  这次交上来的子表（编辑时没交的子表不查）
     * @param  array{required?: bool, conn?: string, stored_root?: array<string, mixed>|null, incoming_root?: array<string, mixed>|null, stored_subforms?: callable|null}  $opt
     *
     * @throws SubmitGuardFailed
     */
    public static function check(int $actorId, array $schema, array $root, ?array $subforms, array $opt = []): void
    {
        if (! self::enabled() || $schema === []) {
            return;
        }

        $byId = [];
        foreach ($schema as $f) {
            if (is_array($f) && trim((string) ($f['id'] ?? '')) !== '') {
                $byId[trim((string) $f['id'])] = $f;
            }
        }
        if ($byId === []) {
            return;
        }

        $errors = [];
        try {
            if ($opt['required'] ?? false) {
                $errors = self::requiredErrors($byId, $root, $subforms ?? []);
            }
            $errors = array_merge($errors, self::selfErrors($actorId, $byId, $opt['incoming_root'] ?? $root, $subforms ?? [],
                $opt['stored_root'] ?? null, $opt['stored_subforms'] ?? null, (string) ($opt['conn'] ?? '')));
        } catch (\Throwable $e) {
            // 把关程序自己出错不能让人存不了单子：记日志放行
            Log::error('jdy2.submit_guard.failed', ['error' => get_class($e).': '.mb_substr($e->getMessage(), 0, 300), 'at' => basename($e->getFile()).':'.$e->getLine()]);

            return;
        }

        if ($errors !== []) {
            throw new SubmitGuardFailed(array_slice($errors, 0, 100));
        }
    }

    // ---------- 必填 ----------

    /** @return list<array{field: string, rule_id: string, message: string}> */
    private static function requiredErrors(array $byId, array $root, array $subforms): array
    {
        $errors = [];
        foreach ($byId as $id => $field) {
            if (($field['required'] ?? false) !== true || self::skipType($field) || ($field['readonly'] ?? false) === true) {
                continue;
            }
            $subformId = self::ownerSubformId($field, $byId);
            if ($subformId === null) {
                if (self::hiddenInRoot($field, $byId, $root, $subforms)) {
                    continue;
                }
                if (self::isEmpty($field, self::valueOf($root, $id, $field))) {
                    $errors[] = ['field' => self::code($field, $id), 'rule_id' => 'jdy2_required', 'message' => '「'.self::label($field, $id).'」必填'];
                }

                continue;
            }

            $subform = $byId[$subformId];
            if (self::hiddenInRoot($subform, $byId, $root, $subforms)) {
                continue;
            }
            $rows = self::rowsOf($subforms, $subformId, $subform);
            if ($rows === null) {
                continue; // 编辑时这次没交这张子表：不动它，也不查
            }
            foreach ($rows as $i => $row) {
                if (! is_array($row)) {
                    continue;
                }
                if (self::hiddenInRow($field, $byId, $subformId, $row, $root, $subforms)) {
                    continue;
                }
                if (self::isEmpty($field, self::valueOf($row, $id, $field))) {
                    $errors[] = [
                        'field' => self::code($field, $id),
                        'rule_id' => 'jdy2_required',
                        'message' => '子表「'.self::label($subform, $subformId).'」第 '.((int) $i + 1).' 行的「'.self::label($field, $id).'」必填',
                        'row' => (int) $i,
                    ];
                }
            }
        }

        return $errors;
    }

    private static function skipType(array $field): bool
    {
        $type = (string) ($field['type'] ?? '');

        return in_array($type, self::SKIP_TYPES, true) || str_ends_with($type, '_display');
    }

    /** 主表字段（或子表容器）此刻在页面上看不看得见：自己或任一上级容器关掉了「可见」、或被「关联属性」藏起来 */
    private static function hiddenInRoot(array $field, array $byId, array $root, array $subforms): bool
    {
        $guard = 0;
        $node = $field;
        while (is_array($node) && $guard++ < 32) {
            if (($node['visible'] ?? true) === false || self::relationHides($node, $byId, $root, $subforms, null, null)) {
                return true;
            }
            $parentId = trim((string) ($node['parentId'] ?? ''));
            $node = $parentId !== '' ? ($byId[$parentId] ?? null) : null;
        }

        return false;
    }

    /** 子表里的一格：列本身隐藏、关联属性按本行（源在本子表）或主表判断 */
    private static function hiddenInRow(array $field, array $byId, string $subformId, array $row, array $root, array $subforms): bool
    {
        $guard = 0;
        $node = $field;
        while (is_array($node) && $guard++ < 32 && (string) ($node['id'] ?? '') !== $subformId) {
            if (($node['visible'] ?? true) === false || self::relationHides($node, $byId, $root, $subforms, $subformId, $row)) {
                return true;
            }
            $parentId = trim((string) ($node['parentId'] ?? ''));
            $node = $parentId !== '' ? ($byId[$parentId] ?? null) : null;
        }

        return false;
    }

    /**
     * 「关联属性」：某个单选等于某个值时才显示。和页面一样：源字段已删除时关联失效（照常显示）。
     * 源字段在同一张子表里时按本行判断；在别的子表里时任一行等于就算显示。
     */
    private static function relationHides(array $field, array $byId, array $root, array $subforms, ?string $rowSubformId, ?array $row): bool
    {
        $rel = is_array($field['relationConfig'] ?? null) ? $field['relationConfig'] : null;
        if ($rel === null || ($rel['enabled'] ?? false) !== true) {
            return false;
        }
        $srcId = trim((string) ($rel['sourceFieldId'] ?? '')) ?: trim((string) ($rel['sourceFieldKey'] ?? ''));
        $source = $srcId !== '' ? ($byId[$srcId] ?? null) : null;
        if ($source === null) {
            return false;
        }
        $expected = trim((string) ($rel['value'] ?? ''));
        $sourceSubform = self::ownerSubformId($source, $byId);
        if ($sourceSubform === null) {
            return ! self::matches(self::valueOf($root, $srcId, $source), $expected);
        }
        if ($rowSubformId !== null && $sourceSubform === $rowSubformId && $row !== null) {
            return ! self::matches(self::valueOf($row, $srcId, $source), $expected);
        }
        foreach (self::rowsOf($subforms, $sourceSubform, $byId[$sourceSubform] ?? []) ?? [] as $r) {
            if (is_array($r) && self::matches(self::valueOf($r, $srcId, $source), $expected)) {
                return false;
            }
        }

        return true;
    }

    private static function matches(mixed $value, string $expected): bool
    {
        if (is_array($value)) {
            if (isset($value['value']) && is_scalar($value['value'])) {
                return trim((string) $value['value']) === $expected;
            }

            return in_array($expected, array_map(static fn ($v): string => trim((string) $v), array_filter($value, 'is_scalar')), true);
        }

        return is_scalar($value) && trim((string) $value) === $expected;
    }

    /** 与页面 isRuntimeEmptyValue 一致；富文本只看有没有文字或图片；成员 / 部门要有能认出的编号 */
    private static function isEmpty(array $field, mixed $value): bool
    {
        $type = (string) ($field['type'] ?? '');
        if ($value === null || $value === [] || (is_string($value) && trim($value) === '')) {
            return true;
        }
        if ($type === 'rich_text' && is_string($value)) {
            if (preg_match('/<(?:img|video|source|iframe)\b[^>]*\bsrc\s*=\s*(?:"[^"]*\S[^"]*"|\'[^\']*\S[^\']*\'|[^\s>"\']+)/i', $value) === 1) {
                return false;
            }
            $text = preg_replace(['/&nbsp;|&#160;/i', '/<br\s*\/?>/i', '/<[^>]+>/'], [' ', ' ', ''], $value) ?? $value;

            return trim(str_replace(["\u{00A0}", "\u{200B}"], [' ', ''], $text)) === '';
        }
        if (in_array($type, self::ORG_TYPES, true)) {
            $items = is_array($value) && ! array_is_list($value) ? [$value] : (is_array($value) ? $value : [$value]);
            foreach ($items as $item) {
                if (is_array($item)) {
                    foreach (['id', 'user_id', 'iam_user_id', 'value'] as $k) {
                        if (isset($item[$k]) && is_scalar($item[$k]) && trim((string) $item[$k]) !== '') {
                            return false;
                        }
                    }
                } elseif (is_scalar($item) && trim((string) $item) !== '') {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    // ---------- 不能选自己 ----------

    /** @return list<array{field: string, rule_id: string, message: string}> */
    private static function selfErrors(int $actorId, array $byId, array $incomingRoot, array $subforms, ?array $storedRoot, ?callable $storedSubforms, string $conn): array
    {
        if ($actorId <= 0) {
            return [];
        }
        $targets = [];
        foreach ($byId as $id => $field) {
            if (in_array((string) ($field['type'] ?? ''), self::MEMBER_TYPES, true)
                && is_array($field['specialSettings'] ?? null) && ($field['specialSettings']['allowSelf'] ?? true) === false) {
                $targets[$id] = $field;
            }
        }
        if ($targets === []) {
            return [];
        }

        $me = new SelfMatcher($actorId, $conn);
        $errors = [];
        $stored = null;
        foreach ($targets as $id => $field) {
            $subformId = self::ownerSubformId($field, $byId);
            if ($subformId === null) {
                if (! self::has($incomingRoot, $id, $field)) {
                    continue;
                }
                $value = self::valueOf($incomingRoot, $id, $field);
                if ($storedRoot !== null && json_encode(self::valueOf($storedRoot, $id, $field)) === json_encode($value)) {
                    continue; // 编辑时没改这一项
                }
                if ($me->in($value)) {
                    $errors[] = ['field' => self::code($field, $id), 'rule_id' => 'jdy2_allow_self', 'message' => '「'.self::label($field, $id).'」不能选择自己'];
                }

                continue;
            }

            $rows = self::rowsOf($subforms, $subformId, $byId[$subformId] ?? []);
            if ($rows === null) {
                continue;
            }
            foreach ($rows as $i => $row) {
                if (! is_array($row) || ! $me->in(self::valueOf($row, $id, $field))) {
                    continue;
                }
                if ($storedSubforms !== null) {
                    // 编辑时：库里这张子表的这一列原来就有自己，不追溯
                    $stored ??= (array) $storedSubforms();
                    $before = self::rowsOf($stored, $subformId, $byId[$subformId] ?? []) ?? [];
                    $had = false;
                    foreach ($before as $old) {
                        if (is_array($old) && $me->in(self::valueOf($old, $id, $field))) {
                            $had = true;
                            break;
                        }
                    }
                    if ($had) {
                        continue;
                    }
                }
                $errors[] = [
                    'field' => self::code($field, $id),
                    'rule_id' => 'jdy2_allow_self',
                    'message' => '子表「'.self::label($byId[$subformId] ?? [], $subformId).'」第 '.((int) $i + 1).' 行的「'.self::label($field, $id).'」不能选择自己',
                    'row' => (int) $i,
                ];
            }
        }

        return $errors;
    }

    // ---------- 小工具 ----------

    private static function ownerSubformId(array $field, array $byId): ?string
    {
        $guard = 0;
        $parentId = trim((string) ($field['parentId'] ?? ''));
        while ($parentId !== '' && isset($byId[$parentId]) && $guard++ < 32) {
            if ((string) ($byId[$parentId]['type'] ?? '') === 'subform') {
                return $parentId;
            }
            $parentId = trim((string) ($byId[$parentId]['parentId'] ?? ''));
        }

        return null;
    }

    /** @return list<string> 值可能按编号、标识或名称存 */
    private static function keys(string $id, array $field): array
    {
        $keys = [$id];
        foreach (['code', 'name'] as $attr) {
            $v = trim((string) ($field[$attr] ?? ''));
            if ($v !== '' && ! in_array($v, $keys, true)) {
                $keys[] = $v;
            }
        }

        return $keys;
    }

    private static function has(array $values, string $id, array $field): bool
    {
        foreach (self::keys($id, $field) as $k) {
            if (array_key_exists($k, $values)) {
                return true;
            }
        }

        return false;
    }

    private static function valueOf(array $values, string $id, array $field): mixed
    {
        foreach (self::keys($id, $field) as $k) {
            if (array_key_exists($k, $values)) {
                return $values[$k];
            }
        }

        return null;
    }

    /** @return array<int|string, mixed>|null null = 没交这张子表 */
    private static function rowsOf(array $subforms, string $subformId, array $subform): ?array
    {
        foreach (self::keys($subformId, $subform) as $k) {
            if (array_key_exists($k, $subforms)) {
                return is_array($subforms[$k]) ? array_values($subforms[$k]) : [];
            }
        }

        return null;
    }

    private static function code(array $field, string $id): string
    {
        $code = trim((string) ($field['code'] ?? ''));

        return $code !== '' ? $code : $id;
    }

    private static function label(array $field, string $id): string
    {
        $label = trim((string) ($field['label'] ?? ''));

        return $label !== '' ? $label : self::code($field, $id);
    }
}

/**
 * 「这是不是提交人自己」：和审批服务 ApproverResolver::fromMemberField 同一个认法——
 * 带 user_id 的直接是平台账号；id / iam_user_id 是组织成员编号，按 iam_user 表换算；组织表里查不到的按平台账号认。
 *
 * @internal
 */
final class SelfMatcher
{
    /** @var array<int, int|null> 组织成员编号 → 平台账号（null = 表里没有） */
    private array $iam = [];

    public function __construct(private readonly int $actorId, private readonly string $conn) {}

    public function in(mixed $value): bool
    {
        if ($value === null || $value === '' || $value === []) {
            return false;
        }
        $items = is_array($value) && ! array_is_list($value) ? [$value] : (is_array($value) ? $value : [$value]);
        $iamIds = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                if (isset($item['user_id']) && is_numeric($item['user_id']) && (int) $item['user_id'] > 0) {
                    if ((int) $item['user_id'] === $this->actorId) {
                        return true;
                    }
                } elseif (isset($item['iam_user_id']) && is_numeric($item['iam_user_id']) && (int) $item['iam_user_id'] > 0) {
                    $iamIds[] = (int) $item['iam_user_id'];
                } elseif (isset($item['id']) && is_numeric($item['id']) && (int) $item['id'] > 0) {
                    $iamIds[] = (int) $item['id'];
                }
            } elseif (is_numeric($item) && (int) $item > 0) {
                $iamIds[] = (int) $item;
            }
        }
        if ($iamIds === []) {
            return false;
        }
        $this->load($iamIds);
        foreach ($iamIds as $iamId) {
            $platform = $this->iam[$iamId] ?? null;
            if (($platform ?? $iamId) === $this->actorId) {
                return true;
            }
        }

        return false;
    }

    /** @param list<int> $ids */
    private function load(array $ids): void
    {
        $need = array_values(array_unique(array_filter($ids, fn (int $id): bool => ! array_key_exists($id, $this->iam))));
        if ($need === []) {
            return;
        }
        foreach ($need as $id) {
            $this->iam[$id] = null;
        }
        if ($this->conn === '') {
            return;
        }
        try {
            $rows = DB::connection($this->conn)->table('iam_user')->whereIn('id', $need)->whereNull('deleted_at')->get(['id', 'user_id']);
            foreach ($rows as $row) {
                if ((int) $row->user_id > 0) {
                    $this->iam[(int) $row->id] = (int) $row->user_id;
                }
            }
        } catch (\Throwable) {
            // 没有组织表（老库）时按平台账号认，和审批服务一致
        }
    }
}
