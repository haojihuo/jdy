<?php

namespace App\Jdy2Counter;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件：页面交来的规则（字段编号）和存着的规则（字段编号 + 存储标识）互相翻译，并逐项核对能不能用。
 * 错误都是给管理员看的一句话，用 InvalidArgumentException 抛。
 */
final class CounterConfig
{
    public const MAX_LINES = 10;

    public const MAX_CONDITIONS = 10;

    private const OPS = ['eq', 'ne', 'empty', 'not_empty', 'gt', 'gte', 'lt', 'lte'];

    /** @var array<string, CounterForm|null> */
    private array $forms = [];

    /** @param \Closure(int): bool $mayDesign 这个系统在不在他的搭建范围里 */
    public function __construct(private readonly int $companyId, private readonly CounterRules $rules, private readonly \Closure $mayDesign) {}

    public function form(int $systemId, int $columnId): ?CounterForm
    {
        return $this->forms[$systemId.':'.$columnId] ??= CounterForm::load($this->companyId, $systemId, $columnId);
    }

    /**
     * 核对并翻译。$save = false 时只核对（查规则有没有坏），不登记被改的数。
     *
     * @param  array<string, mixed>  $in
     * @param  list<array<string, mixed>>  $limits
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} 存着的样子（field_id 还没填）、每一行要改的数
     */
    public function compile(CounterForm $src, array $in, array $limits): array
    {
        $each = self::text($in['each'] ?? 'root') ?: 'root';
        $groups = $src->groups();
        if (! isset($groups[$each])) {
            throw new \InvalidArgumentException('按哪张明细计算：那张明细已经不在表单里了，请重新选');
        }
        $at = static function (string $id) use ($src, $each): string {
            $w = $id === '' ? null : $src->where($id);
            if ($w === null) {
                throw new \InvalidArgumentException('规则用到的字段已经不在表单里了，请重新选');
            }
            if ($w !== 'root' && $w !== $each) {
                throw new \InvalidArgumentException('「'.$src->label($id).'」在明细里，请先选「按这张明细的每一行计算」');
            }

            return $w === 'root' ? 'root' : 'row';
        };
        $ref = static fn (string $id): array => ['in' => $at($id), 'code' => $src->code($id), 'id' => $id, 'label' => $src->label($id)];

        $where = [];
        foreach (self::rows($in['where'] ?? [], self::MAX_CONDITIONS, '条件') as $w) {
            $id = self::text($w['field'] ?? '');
            $op = self::text($w['op'] ?? '');
            $r = $ref($id);
            if (! in_array($op, self::OPS, true) || $src->condition($id) === null) {
                throw new \InvalidArgumentException('「'.$r['label'].'」不能当条件，请换一个');
            }
            $value = self::text($w['value'] ?? '');
            if ($value === '' && ! in_array($op, ['empty', 'not_empty'], true)) {
                throw new \InvalidArgumentException('条件「'.$r['label'].'」还没有填要比较的内容');
            }
            $where[] = $r + ['op' => $op, 'value' => mb_substr($value, 0, 200)];
        }

        $lines = [];
        $fields = [];
        foreach (self::rows($in['lines'] ?? [], self::MAX_LINES, '加减') as $l) {
            $t = is_array($l['target'] ?? null) ? $l['target'] : [];
            if (($t['by'] ?? '') === 'self') {
                $target = ['by' => 'self'];
                $form = $src;
            } else {
                $id = self::text($t['field'] ?? '');
                $to = $id === '' ? null : $src->refOf($id);
                if ($to === null) {
                    throw new \InvalidArgumentException($id === '' || $src->field($id) === null ? '还没有选改哪条记录' : '「'.$src->label($id).'」要是只能选一条的「选择数据」字段');
                }
                $target = ['by' => 'field'] + $ref($id);
                $form = $this->form(...$to) ?? throw new \InvalidArgumentException('「'.$src->label($id).'」选的那张表已经不在了');
            }
            $fid = self::text($l['field'] ?? '');
            if (! ($this->mayDesign)($form->systemId)) {   // 先查归不归他搭建：别的提示会带出字段名，也不能让他逐个试有没有这个字段
                throw new \InvalidArgumentException('要改的数所在的系统不在你的搭建范围里');
            }
            $why = $this->blocked($form, $fid);
            if ($why !== '') {
                throw new \InvalidArgumentException($fid === '' ? '还没有选改哪个数' : '「'.$form->label($fid).'」'.$why);
            }
            $sign = $l['sign'] ?? '';
            if ($sign !== '+' && $sign !== '-') {
                throw new \InvalidArgumentException('还没有选是加还是减');
            }
            $limit = [];
            foreach ($limits as $x) {
                if (is_array($x) && self::text($x['field'] ?? '') === $fid && in_array((int) ($x['system_id'] ?? $form->systemId), [0, $form->systemId], true) && in_array((int) ($x['column_id'] ?? $form->columnId), [0, $form->columnId], true)) {
                    $limit = $x;
                }
            }
            $field = $this->limits($form, $fid, $limit);
            $a = is_array($l['amount'] ?? null) ? $l['amount'] : [];
            if (($a['kind'] ?? '') === 'const') {
                $n = Dec::parse($a['value'] ?? null);
                if ($n === null || Dec::cmp($n, '0') <= 0 || Dec::decimals($n) > $field['decimals']) {
                    throw new \InvalidArgumentException('固定数量要大于 0，最多 '.$field['decimals'].' 位小数');
                }
                $amount = ['kind' => 'const', 'value' => $n];
            } else {
                $id = self::text($a['value'] ?? '');
                if ($id === '' || ! $src->isNumber($id)) {
                    throw new \InvalidArgumentException('还没有选按哪个数量算');
                }
                if ($target['by'] === 'self' && $id === $fid) {
                    throw new \InvalidArgumentException('数量和要改的数不能是同一个');
                }
                $amount = ['kind' => 'field'] + $ref($id);
            }
            $key = $form->systemId.':'.$form->columnId.':'.$fid;
            $fields[$key] = $field;
            $lines[] = ['target' => $target, 'field' => $key, 'sign' => $sign, 'amount' => $amount];
        }
        if ($lines === []) {
            throw new \InvalidArgumentException('至少要有一条加减');
        }

        return [['each' => $each, 'where' => $where, 'lines' => $lines, 'show_remaining' => ($in['show_remaining'] ?? false) === true], $fields];
    }

    /** 登记被改的数，填上编号。放在调用方的事务里 */
    public function register(string $conn, array $config, array $fields): array
    {
        $ids = array_map(fn (array $f): int => $this->rules->field($conn, $f), $fields);
        foreach ($config['lines'] as &$l) {
            $l['field_id'] = $ids[$l['field']];
            unset($l['field']);
        }

        return $config;
    }

    /** 存着的规则还原成页面的样子 @param array<int, object> $fields */
    public static function forPage(array $c, array $fields): array
    {
        return [
            'each' => (string) $c['each'],
            'where' => array_map(static fn (array $w): array => ['field' => (string) $w['id'], 'op' => $w['op'], 'value' => (string) ($w['value'] ?? '')], (array) ($c['where'] ?? [])),
            'lines' => array_map(static fn (array $l): array => [
                'target' => ['by' => $l['target']['by'], 'field' => (string) ($l['target']['id'] ?? '')],
                'field' => (string) ($fields[(int) $l['field_id']]->field ?? ''),
                'sign' => $l['sign'],
                'amount' => $l['amount']['kind'] === 'const' ? ['kind' => 'const', 'value' => Dec::show((string) $l['amount']['value'])] : ['kind' => 'field', 'value' => (string) $l['amount']['id']],
            ], (array) $c['lines']),
            'show_remaining' => ($c['show_remaining'] ?? false) === true,
        ];
    }

    /** 这个数能不能被规则改；能就返回空串 */
    public function blocked(CounterForm $form, string $id): string
    {
        return match (true) {
            $form->field($id) === null => '已经不在表单里了',
            $form->where($id) !== 'root' => '在明细里，只能改主表上的数',
            ! $form->isNumber($id) => '不是数字',
            $form->isFormula($id) => '是公式算出来的，不能由规则改',
            $form->isFlow => '在流程表单里，暂不支持，后续开放',
            default => '',
        };
    }

    /** @return array<string, mixed> 给 CounterRules::field 用 */
    private function limits(CounterForm $form, string $id, array $x): array
    {
        $old = $this->stored($form->systemId, $form->columnId, $id);
        $decimals = is_numeric($x['decimals'] ?? null) ? min(Dec::SCALE, max(0, (int) $x['decimals'])) : ($old !== null ? (int) $old->decimals : $form->decimals($id));
        $label = $form->label($id);
        if ($old !== null && (int) $old->controlled === 1 && $decimals < (int) $old->decimals) {
            throw new \InvalidArgumentException("「{$label}」已经在用 {$old->decimals} 位小数，不能改少");
        }
        $n = static function (string $k, ?string $default) use ($x, $label): ?string {
            if (! array_key_exists($k, $x)) {
                return $default;
            }
            if ($x[$k] === null || $x[$k] === '') {
                return null;
            }

            return Dec::parse($x[$k]) ?? throw new \InvalidArgumentException("「{$label}」的上下限要填数字");
        };
        [$min, $max] = [$n('min', $old === null ? '0' : $old->min_value), $n('max', $old === null ? null : $old->max_value)];
        if ($min !== null && $max !== null && Dec::cmp($min, $max) > 0) {
            throw new \InvalidArgumentException("「{$label}」的最低不能比最高还大");
        }
        $on = $x['on_exceed'] ?? ($old->on_exceed ?? 'block');

        return ['system_id' => $form->systemId, 'column_id' => $form->columnId, 'field' => $id, 'code' => $form->code($id), 'label' => $label, 'decimals' => $decimals, 'min' => $min, 'max' => $max,
            'on_exceed' => in_array($on, ['block', 'warn', 'none'], true) ? $on : throw new \InvalidArgumentException('超出范围时怎么办：请选拦住、只提醒或不管')];
    }

    public function stored(int $systemId, int $columnId, string $field): ?object
    {
        return CounterTables::orNone(static fn () => DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->table(CounterTables::FIELDS)
            ->where(['system_id' => $systemId, 'column_id' => $columnId, 'field' => $field])->first(), null);
    }

    /** 不归他搭建的表：有这么一张、有这么一个数，叫什么、上下限多少都不说。规则和可选项里用同一个编号，页面照样对得上 */
    public const HIDDEN = 'hidden';

    /** 设规则时能选什么 */
    public function meta(CounterForm $src, string $mode): array
    {
        $scopes = $targets = $conditions = [];
        $groups = $src->groups();
        foreach ($groups['root'] as $id => $_) {
            ($c = $src->condition((string) $id)) !== null && $conditions[] = $c;
        }
        foreach ($groups as $each => $fields) {
            $each = (string) $each;
            $amounts = $refs = [];
            foreach ($fields as $id => $f) {
                $src->isNumber((string) $id) && $amounts[] = ['id' => (string) $id, 'label' => $src->label((string) $id), 'type' => (string) $f['type']];
            }
            foreach (($each === 'root' ? [] : $fields) + $groups['root'] as $id => $_) {
                if (($to = $src->refOf((string) $id)) !== null) {
                    $refs[] = ['field' => (string) $id, 'label' => $src->label((string) $id), 'system_id' => $to[0], 'column_id' => $to[1]];
                    $targets[implode(':', $to)] = $to;
                }
            }
            $scopes[] = ['each' => $each, 'label' => $each === 'root' ? '整张单' : $src->label($each), 'amounts' => $amounts, 'refs' => $refs];
        }
        $targets[$src->systemId.':'.$src->columnId] = [$src->systemId, $src->columnId];
        $out = [];
        foreach ($targets as [$sys, $col]) {
            $form = $this->form($sys, $col);
            if ($form === null) {
                continue;
            }
            if (! ($this->mayDesign)($sys)) {
                $out[] = ['system_id' => $sys, 'column_id' => $col, 'name' => '一张你看不到的表', 'numbers' => [['id' => self::HIDDEN, 'label' => '一个你看不到的数', 'decimals' => 2, 'limit' => null, 'blocked' => '所在的系统不在你的搭建范围里']]];

                continue;
            }
            $numbers = [];
            foreach ($form->groups()['root'] as $id => $_) {
                $id = (string) $id;
                if (! $form->isNumber($id)) {
                    continue;
                }
                $old = $this->stored($sys, $col, $id);
                $numbers[] = ['id' => $id, 'label' => $form->label($id), 'decimals' => $old !== null ? (int) $old->decimals : $form->decimals($id),
                    'limit' => $old === null || (int) $old->controlled !== 1 ? null : self::limitOf($old), 'blocked' => ltrim($this->blocked($form, $id))];
            }
            $out[] = ['system_id' => $sys, 'column_id' => $col, 'name' => $form->name, 'numbers' => $numbers];
        }

        return ['mode' => $mode, 'is_flow' => $src->isFlow, 'can_create' => ! $src->isFlow, 'message' => $src->isFlow ? '流程表单暂不支持自动加减，后续开放' : '', 'max_lines' => self::MAX_LINES,
            'conditions' => $conditions, 'scopes' => $scopes, 'targets' => $out];
    }

    public static function limitOf(object $f): array
    {
        return ['min' => $f->min_value === null ? null : Dec::show((string) $f->min_value), 'max' => $f->max_value === null ? null : Dec::show((string) $f->max_value), 'on_exceed' => (string) $f->on_exceed];
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $v, int $max, string $what): array
    {
        $v = is_array($v) ? array_values($v) : [];
        if (count($v) > $max || array_filter($v, 'is_array') !== $v) {
            throw new \InvalidArgumentException("{$what}最多 {$max} 条");
        }

        return $v;
    }

    private static function text(mixed $v): string
    {
        return is_scalar($v) ? trim((string) $v) : '';
    }
}
