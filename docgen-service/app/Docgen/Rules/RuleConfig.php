<?php

namespace App\Docgen\Rules;

/**
 * 规则的 config（dg_rules.config，JSON）长什么样，以及从里面取值的几个小函数。
 * 写进去之前都经过 RuleValidator 整理；这里读的时候仍然按「可能缺、可能不对」来读（老规则没有后加的键）。
 *
 *   mappings     字段对应：[{target: 目标字段 id, source: {kind: root|row|const|now, field?, value?}}]
 *   manual       {enabled: bool}                         手工生成（列表上的「生成单据」）
 *   auto         {enabled: bool, on: approved|rejected|submitted}  自动：来源单据的审批流程通过 / 被拒绝时；submitted = 普通表单首次提交
 *   generate     {enabled: bool}                         要不要生成单据（缺省要）；false = 只发通知，目标系统、栏目、定义号都是 0
 *   notify       {enabled, title, content, to: {users, roles, depts, submitter, fields}, link: source|target}  发站内信，只和 submitted 一起用
 *                标题、正文里的 {{来源主表字段 id}} 换成字段的值；怎么发见 App\Docgen\Notify\RuleNotifier
 *   conditions   生成条件：[{field: 来源主表字段 id, op: eq|ne|empty|not_empty, value?}]，全部满足才生成
 *   require      必须有值的来源主表字段 id：有一个空着就不生成，并记成「没成」
 *   actor        {mode: trigger|source_creator|member|field, user_id?, field?}  以谁的名义生成
 *   submit_mode  submit | draft
 *   max_items    一次最多生成几张
 *   lock_target  目标栏目只能由规则生成
 *   require_target_create  手工生成时要求操作人对目标栏目有新建权限（缺省 false：只看来源栏目的可读）
 *   writebacks   回写（最多 5 条）：目标单据生成出来 / 流程通过 / 被拒绝时，把一个结果写到它的上游单据主表的只读字段上
 *                [{key: 这一条的标识（保存时定，记账按它认，不按第几条）,
 *                  on: generated|approved|rejected,
 *                  to: {kind: source}                                     这条规则的来源单据
 *                    | {kind: ancestor, system_id, column_id, reach: nearest|all}
 *                                                                         从来源单据起（含它自己）顺着关系往上找这个栏目的单据：最近的 / 全部
 *                  conditions: [{field: 目标单据主表字段 id, op, value?}]  和生成条件同一套，全部满足才写
 *                  sets: [{field: 上游主表字段 id,
 *                          value: {kind: const, value}                    固定值
 *                               | {kind: target, field: 目标单据主表字段 id, or?: now}   目标单据的字段；or = now：那一项空着时用事件发生的时间
 *                               | {kind: now}                             事件发生的时间（单据生成出来 / 流程结束的时刻）
 *                               | {kind: count, of: generated|approved|rejected}}]}]
 *                                                                         个数：这张来源单据按这条规则生成出来几张 / 其中几张通过了（被拒绝了）
 *                怎么登记、怎么执行见 App\Docgen\Writeback 下的几个类。
 *   merge        并单（只在 split_mode = group 时有）：勾选的几条来源单据合成一张目标单据，一条来源占目标子表的一行
 *                {subform: 目标子表 id,
 *                 key: 来源标识列 id        目标子表里指向来源栏目的「选择数据」列（单选）：里面存来源单据的记录号，以后靠它认行
 *                 columns: [{target: 目标子表的列 id, source: {kind: root, field: 来源主表字段 id} | {kind: const, value}}],
 *                 seq: 序号列 id | null     生成时填 1、2、3…（之后归人管，跟随来源不动它）
 *                 order: {field: 来源主表字段 id, dir: asc|desc} | null    行的先后；不配就按勾选的顺序
 *                 aggregates: [{target: 目标主表字段 id,
 *                               kind: count 行数 | count_if 满足条件的行数 | percent 满足条件的行数占全部行的百分比
 *                                     | sum 一列的合计 | min / max 一列里最小 / 最大的（数字或日期）,
 *                               column?: 目标子表的列 id（sum / min / max）,
 *                               where?: [{column: 目标子表的列 id, op, value?}]（count_if / percent；全部满足才算）,
 *                               scale?: 小数位（percent / sum，0～4）}],
 *                              目标字段是只读的：跟随来源时跟着重算；不是只读的：只在生成时算一次，之后归人管
 *                 repeat: bool              同一条来源单据能不能并进不止一张目标单据
 *                 follow: {enabled: bool    来源单据被回写以后，目标单据里它那一行（和只读的汇总数）跟着更新
 *                          stop: [{field: 目标主表字段 id, op, value?}]}    停止条件：全部满足就不再跟（比如台账状态 = 已封账）
 *                怎么合、怎么跟见 App\Docgen\Merge 下的几个类。并单的规则主表的 mappings 只能是固定值、生成时的时间。
 */
final class RuleConfig
{
    public const ON_APPROVED = 'approved';

    public const ON_REJECTED = 'rejected';

    /** 自动化：普通表单首次提交（审批触发的规则只有上面两种） */
    public const ON_SUBMITTED = 'submitted';

    /** 发通知能选的「角色」：平台只有这两种管理员身份，没有自定义角色 */
    public const NOTIFY_ROLES = ['super_admin', 'admin'];

    /** 回写的时机多一种：目标单据生成出来时 */
    public const ON_GENERATED = 'generated';

    public const WRITEBACK_EVENTS = [self::ON_GENERATED, self::ON_APPROVED, self::ON_REJECTED];

    public const MAX_WRITEBACKS = 5;

    public const OPS = ['eq', 'ne', 'empty', 'not_empty', 'gt', 'gte', 'lt', 'lte'];

    /** 比大小的四种：只能用在数字字段上，和一个固定的数比 */
    public const ORDERED_OPS = ['gt', 'gte', 'lt', 'lte'];

    public const AGGREGATES = ['count', 'count_if', 'percent', 'sum', 'min', 'max'];

    public const MAX_AGGREGATES = 20;

    /**
     * 并单的设置。读的时候只留认得的；缺了目标子表、来源标识列就是没有（返回 null）。
     *
     * @param  array<string, mixed>|null  $config
     * @return array{subform: string, key: string, columns: list<array{target: string, source: array<string, mixed>}>, seq: string|null,
     *               order: array{field: string, dir: string}|null, aggregates: list<array<string, mixed>>, repeat: bool,
     *               follow: array{enabled: bool, stop: list<array{field: string, op: string, value: string}>}}|null
     */
    public static function merge(?array $config): ?array
    {
        $m = is_array($config['merge'] ?? null) ? $config['merge'] : null;
        if ($m === null || ! is_string($m['subform'] ?? null) || $m['subform'] === '' || ! is_string($m['key'] ?? null) || $m['key'] === '') {
            return null;
        }
        $columns = [];
        foreach ((is_array($m['columns'] ?? null) ? $m['columns'] : []) as $c) {
            if (is_array($c) && is_string($c['target'] ?? null) && $c['target'] !== '' && is_array($c['source'] ?? null)) {
                $columns[] = ['target' => $c['target'], 'source' => $c['source']];
            }
        }
        $aggregates = [];
        foreach ((is_array($m['aggregates'] ?? null) ? $m['aggregates'] : []) as $a) {
            if (! is_array($a) || ! is_string($a['target'] ?? null) || $a['target'] === '' || ! in_array($a['kind'] ?? null, self::AGGREGATES, true)) {
                continue;
            }
            $where = [];
            foreach ((is_array($a['where'] ?? null) ? $a['where'] : []) as $w) {
                if (is_array($w) && is_string($w['column'] ?? null) && in_array($w['op'] ?? null, self::OPS, true)) {
                    $where[] = ['column' => $w['column'], 'op' => (string) $w['op'], 'value' => (string) ($w['value'] ?? '')];
                }
            }
            $aggregates[] = [
                'target' => $a['target'], 'kind' => (string) $a['kind'],
                'column' => is_string($a['column'] ?? null) && $a['column'] !== '' ? $a['column'] : null,
                'where' => $where,
                'scale' => max(0, min(4, (int) ($a['scale'] ?? 0))),
            ];
        }
        $order = is_array($m['order'] ?? null) && is_string($m['order']['field'] ?? null) && $m['order']['field'] !== ''
            ? ['field' => $m['order']['field'], 'dir' => ($m['order']['dir'] ?? '') === 'desc' ? 'desc' : 'asc']
            : null;

        return [
            'subform' => $m['subform'],
            'key' => $m['key'],
            'columns' => $columns,
            'seq' => is_string($m['seq'] ?? null) && $m['seq'] !== '' ? $m['seq'] : null,
            'order' => $order,
            'aggregates' => $aggregates,
            'repeat' => (bool) ($m['repeat'] ?? false),
            'follow' => [
                'enabled' => (bool) ($m['follow']['enabled'] ?? false),
                'stop' => self::conditions(['conditions' => $m['follow']['stop'] ?? null]),
            ],
        ];
    }

    /** @param  array<string, mixed>|null  $config */
    public static function manualEnabled(?array $config): bool
    {
        return (bool) ($config['manual']['enabled'] ?? true);
    }

    /**
     * 手工生成时要不要查操作人对目标栏目的新建权限（审计 Z-163）。
     * 缺省不查：以前的规则都是「能读来源就能生成」，这是配规则的管理员有意放开的。
     * 开了 lock_target 的规则不查：锁着的栏目 company-service 对所有人都回「不能新建」，查了就谁都生成不了。
     *
     * @param  array<string, mixed>|null  $config
     */
    public static function requireTargetCreate(?array $config): bool
    {
        return (bool) ($config['require_target_create'] ?? false) && ! (bool) ($config['lock_target'] ?? false);
    }

    /** @param  array<string, mixed>|null  $config */
    public static function autoEnabled(?array $config): bool
    {
        return (bool) ($config['auto']['enabled'] ?? false);
    }

    /** @param  array<string, mixed>|null  $config */
    public static function autoOn(?array $config): string
    {
        $on = $config['auto']['on'] ?? '';

        return $on === self::ON_REJECTED || $on === self::ON_SUBMITTED ? $on : self::ON_APPROVED;
    }

    /** 是不是「普通表单首次提交后」自动做的规则 */
    public static function onSubmit(?array $config): bool
    {
        return self::autoEnabled($config) && self::autoOn($config) === self::ON_SUBMITTED;
    }

    /** 要不要生成单据。老规则没有这一项，都是要的；只发通知的规则是 false（没有目标表单） */
    public static function generates(?array $config): bool
    {
        return (bool) ($config['generate']['enabled'] ?? true);
    }

    /**
     * 发通知的设置。
     *
     * @return array{enabled: bool, title: string, content: string, to: array{users: list<int>, roles: list<string>, depts: list<int>, submitter: bool, fields: list<string>}, link: string}
     */
    public static function notify(?array $config): array
    {
        $n = is_array($config['notify'] ?? null) ? $config['notify'] : [];
        $to = is_array($n['to'] ?? null) ? $n['to'] : [];
        $ids = static fn (mixed $v): array => array_values(array_unique(array_filter(
            array_map(static fn ($x): int => is_numeric($x) ? (int) $x : 0, is_array($v) ? $v : []), static fn (int $x): bool => $x > 0)));

        return [
            'enabled' => (bool) ($n['enabled'] ?? false),
            'title' => is_scalar($n['title'] ?? null) ? trim((string) $n['title']) : '',
            'content' => is_scalar($n['content'] ?? null) ? trim((string) $n['content']) : '',
            'to' => [
                'users' => $ids($to['users'] ?? null),
                'roles' => array_values(array_intersect(self::NOTIFY_ROLES, is_array($to['roles'] ?? null) ? $to['roles'] : [])),
                'depts' => $ids($to['depts'] ?? null),
                'submitter' => (bool) ($to['submitter'] ?? false),
                'fields' => array_values(array_unique(array_filter(is_array($to['fields'] ?? null) ? $to['fields'] : [], static fn ($x): bool => is_string($x) && $x !== ''))),
            ],
            'link' => ($n['link'] ?? '') === 'target' ? 'target' : 'source',
        ];
    }

    /**
     * @param  array<string, mixed>|null  $config
     * @return list<array{field: string, op: string, value: string}>
     */
    public static function conditions(?array $config): array
    {
        $out = [];
        foreach ((is_array($config['conditions'] ?? null) ? $config['conditions'] : []) as $c) {
            if (is_array($c) && isset($c['field'], $c['op']) && in_array($c['op'], self::OPS, true)) {
                $out[] = ['field' => (string) $c['field'], 'op' => (string) $c['op'], 'value' => (string) ($c['value'] ?? '')];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>|null  $config
     * @return list<string>
     */
    public static function required(?array $config): array
    {
        return array_values(array_filter(
            is_array($config['require'] ?? null) ? $config['require'] : [],
            static fn ($id): bool => is_string($id) && $id !== '',
        ));
    }

    /**
     * 这条规则是不是「有条件才生成」：配了生成条件，或者只在流程被拒绝时自动生成。
     * 几条规则绕成一圈时，圈上至少要有一条这样的规则（不然甲生成乙、乙又生成甲，停不下来）。
     *
     * @param  array<string, mixed>|null  $config
     */
    public static function guarded(?array $config): bool
    {
        return self::conditions($config) !== []
            || (self::autoEnabled($config) && self::autoOn($config) === self::ON_REJECTED);
    }

    /**
     * 规则里的回写。只留认得的（有标识、时机对、有要写的字段）。
     *
     * @param  array<string, mixed>|null  $config
     * @return list<array{key: string, on: string, to: array<string, mixed>, conditions: list<array{field: string, op: string, value: string}>, sets: list<array{field: string, value: array<string, mixed>}>}>
     */
    public static function writebacks(?array $config): array
    {
        $out = [];
        foreach ((is_array($config['writebacks'] ?? null) ? $config['writebacks'] : []) as $w) {
            if (! is_array($w) || ! is_string($w['key'] ?? null) || $w['key'] === ''
                || ! in_array($w['on'] ?? null, self::WRITEBACK_EVENTS, true)) {
                continue;
            }
            $sets = [];
            foreach ((is_array($w['sets'] ?? null) ? $w['sets'] : []) as $s) {
                if (is_array($s) && is_string($s['field'] ?? null) && $s['field'] !== '' && is_array($s['value'] ?? null)) {
                    $sets[] = ['field' => $s['field'], 'value' => $s['value']];
                }
            }
            if ($sets === []) {
                continue;
            }
            $to = is_array($w['to'] ?? null) ? $w['to'] : [];
            $out[] = [
                'key' => $w['key'],
                'on' => $w['on'],
                'to' => ($to['kind'] ?? '') === 'ancestor'
                    ? ['kind' => 'ancestor', 'system_id' => (int) ($to['system_id'] ?? 0), 'column_id' => (int) ($to['column_id'] ?? 0), 'reach' => ($to['reach'] ?? '') === 'all' ? 'all' : 'nearest']
                    : ['kind' => 'source'],
                'conditions' => self::conditions(['conditions' => $w['conditions'] ?? null]),
                'sets' => $sets,
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>|null  $config
     * @return array<string, mixed>|null
     */
    public static function writeback(?array $config, string $key): ?array
    {
        foreach (self::writebacks($config) as $w) {
            if ($w['key'] === $key) {
                return $w;
            }
        }

        return null;
    }

    /**
     * 等目标单据的流程结束才做的回写（通过 / 被拒绝），写成「标识:时机」的清单。
     * 空 = 这条规则不用去问审批服务；清单变了，「从什么时候起算」跟着重新起算。
     *
     * @param  array<string, mixed>|null  $config
     * @return list<string>
     */
    public static function flowWritebacks(?array $config): array
    {
        $out = [];
        foreach (self::writebacks($config) as $w) {
            if ($w['on'] !== self::ON_GENERATED) {
                $out[] = $w['key'].':'.$w['on'];
            }
        }
        sort($out);

        return $out;
    }
}
