<?php

namespace App\Jdy2;

use App\Domain\Forms\FormReadonlyValueGuard;

/**
 * jdy2 overlay（RT2-N4）：子表行和主表用同一套写入规矩。所有写入口都从这里过：
 * 新增、草稿、编辑、退回 / 撤回后重交、审批人改单、单独加改一行、单据生成、AI 等内部写入。
 *
 *   流水号    只由服务端给。上游目前不给子表行生成流水号，所以新行是空的；库里已有的（老数据）保留。
 *   只读列    新行按主表「新增」的规矩：没配默认值的不收，固定默认值改回定义里的值，联动 / 当前人 / 公式默认值照收；
 *             已有的行保留原值。「选择数据」带出来的值到来源记录上核对（{@see SelectFill}）。
 *   审批人    授权以外的列当只读看待。
 *   隐藏列、页面不支持的列（富文本、流水号）：页面不会带上来，没带就保留原值，不当成清空。
 *
 * 难点：子表是整表重写，行没有编号。提交的每一行要先认出是库里哪一行，认法见 {@see match()}。
 * 允许增删行、随便改其他列，所以「把两行的只读值对调」等于「把两行的其他列对调」，不算伪造。
 */
final class SubformRows
{
    /** 页面的子表里放不了、因而从来不会提交的列 */
    private const NEVER_SENT = ['serial_number', 'rich_text', 'query'];

    private const LAYOUT = ['divider', 'tabs', 'subform', 'group', 'grid'];

    /** 主表里不许夹带的键：审批和公式核对拿它们传子表数据 */
    private const RESERVED = ['_subforms', '_jdy2_formula'];

    private const PROBE = "\u{1}jdy2-probe";

    private static int $trusted = 0;

    /** @var array<string, array<string, mixed>> 列 id => 定义 */
    private array $columns = [];

    /** @var array<string, list<string>> 列 id => 能用的键（编号、标识、名称） */
    private array $keys = [];

    /** @var array<string, string> 受保护的列 id => serial | none | static | dynamic */
    private array $guarded = [];

    /** @var array<string, array<string, mixed>> 没带上来就保留原值的列 */
    private array $keep = [];

    private readonly FormReadonlyValueGuard $guard;

    /**
     * @param  array<int, array<string, mixed>>  $schema
     * @param  list<string>|null  $granted  审批人：被授权的字段编号；null = 按设计器的只读
     */
    private function __construct(array $schema, private readonly string $subformId, private readonly SelectFill $fill, ?array $granted)
    {
        $this->guard = new FormReadonlyValueGuard;
        $byId = InstanceWritePolicy::byId($schema);
        $taken = [];
        foreach ($byId as $id => $f) {
            $id = (string) $id;
            if (InstanceWritePolicy::within($f, $subformId, $byId) && ! in_array((string) ($f['type'] ?? ''), self::LAYOUT, true)) {
                $this->columns[$id] = $f;
                $taken[$id] = $id;
            }
        }
        foreach ($this->columns as $id => $f) {
            $id = (string) $id;
            $code = self::text($f['code'] ?? null);
            if ($code !== '' && ! isset($taken[$code])) {
                $taken[$code] = $id;
            }
        }
        // 只授权了整张子表、没写到列：列都能改（和 restrictToEditable 的「整表放行」一致），不然审批人改的行会被悄悄还原
        if ($granted !== null && in_array($subformId, $granted, true) && array_intersect(array_map('strval', array_keys($this->columns)), $granted) === []) {
            $granted = array_map('strval', array_keys($this->columns));
        }
        foreach ($this->columns as $id => $f) {
            $id = (string) $id;
            // 名称和别的列的编号 / 标识撞了，认编号 / 标识
            $this->keys[$id] = array_values(array_filter(InstanceWritePolicy::keys($f), static fn (string $k): bool => ($taken[$k] ?? $id) === $id));
            $hidden = InstanceWritePolicy::inherits($f, $byId, 'visible', false);
            if ($hidden || in_array((string) ($f['type'] ?? ''), self::NEVER_SENT, true)) {
                $this->keep[$id] = $f;
            }
            if ((string) ($f['type'] ?? '') === 'serial_number') {
                $this->guarded[$id] = 'serial';
            } elseif ($granted === null ? InstanceWritePolicy::inherits($f, $byId, 'readonly', true) : ! in_array($id, $granted, true)) {
                $this->guarded[$id] = $this->kind($f);
            }
        }
    }

    /** 受信的整单恢复（撤销委托人的改动）：内容是改动之前的原样，照原样写回 */
    public static function trusted(callable $fn): mixed
    {
        self::$trusted++;
        try {
            return $fn();
        } finally {
            self::$trusted--;
        }
    }

    /**
     * 新增。
     *
     * @param  array<int, array<string, mixed>>  $schema
     * @param  array<string, mixed>  $root
     * @param  array<string|int, mixed>  $subforms
     * @param  bool  $generated  系统按规则生成的单据：只读列本来就由它写，只管流水号
     * @return array{0: array<string, mixed>, 1: array<string|int, mixed>}
     */
    public static function create(int $companyId, int $userId, array $schema, array $root, array $subforms, bool $generated = false): array
    {
        InstanceWritePolicy::assertShape($schema, $root, $subforms);
        if ($schema === [] || self::$trusted > 0) {
            return [$root, $subforms];
        }
        $root = self::withoutSmuggled($schema, $root);
        $subforms = self::named($schema, $subforms);
        $fill = new SelectFill($companyId, $userId, $schema, $root, $subforms);
        foreach ($subforms as $id => $rows) {
            if (! is_array($rows)) {
                continue;
            }
            $me = new self($schema, (string) $id, $fill, null);
            foreach ($rows as $i => $row) {
                if (is_array($row)) {
                    $rows[$i] = $generated ? $me->withoutSerials($row) : $me->fresh($row);
                }
            }
            $subforms[$id] = $rows;
        }

        return [$root, $subforms];
    }

    /**
     * 编辑。子表是整表替换，$storedSubforms 只在需要时才读库。
     *
     * @param  array<int, array<string, mixed>>  $schema
     * @param  array<string, mixed>  $storedRoot
     * @param  callable(): array<string|int, mixed>  $storedSubforms
     * @param  array<string, mixed>|null  $root
     * @param  array<string|int, mixed>|null  $subforms
     * @param  list<string>|null  $granted
     * @return array{0: array<string, mixed>|null, 1: array<string|int, mixed>|null}
     */
    public static function update(int $companyId, int $userId, array $schema, array $storedRoot, callable $storedSubforms, ?array $root, ?array $subforms, ?array $granted = null): array
    {
        InstanceWritePolicy::assertShape($schema, $root, $subforms);
        if ($schema === [] || self::$trusted > 0) {
            return [$root, $subforms];
        }
        $root = $root === null ? null : self::withoutSmuggled($schema, $root);
        if ($subforms === null || $subforms === []) {
            return [$root, $subforms];
        }
        $subforms = self::named($schema, $subforms);
        $fill = new SelectFill($companyId, $userId, $schema, ($root ?? []) + $storedRoot, $subforms, $storedRoot);
        $changed = self::changedRoot($schema, $storedRoot, $root ?? []);
        $stored = null;
        foreach ($subforms as $id => $rows) {
            $me = new self($schema, (string) $id, $fill, $granted);
            if (! is_array($rows) || $rows === [] || ($me->guarded === [] && $me->keep === [])) {
                continue;
            }
            $stored ??= $storedSubforms();
            $old = is_array($stored[$id] ?? null) ? array_values(array_filter($stored[$id], 'is_array')) : [];
            $subforms[$id] = $me->rows($rows, $old, $changed);
        }

        return [$root, $subforms];
    }

    /**
     * 单独加一行（$stored = null）或改一行。改是整行替换。
     *
     * @param  array<int, array<string, mixed>>  $schema
     * @param  array<string, mixed>  $root
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>|null  $stored
     * @return array<string, mixed>
     */
    public static function line(int $companyId, int $userId, array $schema, array $root, string $subformId, array $values, ?array $stored): array
    {
        InstanceWritePolicy::assertShape($schema, null, [$subformId => [$values]]);
        $subform = InstanceWritePolicy::subform($schema, $subformId);
        if ($subform === null) {
            return $values; // 定义读不到；或者改的是一张已经从表单里删掉的子表的老数据
        }
        $id = self::text($subform['id'] ?? null);
        $me = new self($schema, $id, new SelectFill($companyId, $userId, $schema, $root, [$id => [$values]], $root), null);

        return $stored === null ? $me->fresh($values) : $me->settle($values, $stored, []);
    }

    /**
     * 审批人保存前用：子表的键统一成字段编号，列的键统一成标识（上游按这两样裁剪，别的写法会被悄悄丢掉）。
     *
     * @param  array<int, array<string, mixed>>  $schema
     * @param  array<string|int, mixed>|null  $subforms
     * @return array<string|int, mixed>|null
     */
    public static function keyed(array $schema, ?array $subforms): ?array
    {
        if ($schema === [] || $subforms === null || $subforms === []) {
            return $subforms;
        }
        InstanceWritePolicy::assertShape($schema, null, $subforms);
        $subforms = self::named($schema, $subforms);
        foreach ($subforms as $id => $rows) {
            if (! is_array($rows)) {
                continue;
            }
            $me = new self($schema, (string) $id, new SelectFill(0, 0, [], [], []), null);
            foreach ($rows as $i => $row) {
                if (is_array($row)) {
                    foreach (array_keys($me->columns) as $col) {
                        if ($me->has($row, $col)) {
                            $row = $me->put($row, $col, true, $me->value($row, $col));
                        }
                    }
                    $rows[$i] = $row;
                }
            }
            $subforms[$id] = $rows;
        }

        return $subforms;
    }

    /** 子表一律按字段编号存：换成标识、名称提交的也归到编号下，不然换个键名就绕开了 */
    public static function named(array $schema, array $subforms): array
    {
        $out = [];
        foreach ($subforms as $key => $rows) {
            $f = InstanceWritePolicy::subform($schema, (string) $key);
            if ($f === null) {
                if ($rows === [] || $rows === null) {
                    continue;
                }
                throw new \InvalidArgumentException('这张表单里没有「'.mb_substr((string) $key, 0, 40).'」这个子表');
            }
            $id = self::text($f['id'] ?? null);
            if (isset($out[$id])) {
                throw new \InvalidArgumentException('同一张子表提交了两份');
            }
            $out[$id] = $rows;
        }

        return $out;
    }

    /** 主表里夹带的子表数据：审批条件会把它当成真的子表读 */
    private static function withoutSmuggled(array $schema, array $root): array
    {
        foreach (self::RESERVED as $k) {
            unset($root[$k]);
        }
        $byId = InstanceWritePolicy::byId($schema);
        $drop = $own = [];
        foreach ($byId as $f) {
            if ((string) ($f['type'] ?? '') === 'subform') {
                $drop = array_merge($drop, InstanceWritePolicy::keys($f));
            } elseif (! InstanceWritePolicy::insideSubform($f, $byId)) {
                $own = array_merge($own, InstanceWritePolicy::keys($f));
            }
        }
        foreach (array_diff($drop, $own) as $k) {
            unset($root[$k]);
        }

        return $root;
    }

    /** 这次真的改了的主表字段，以及别人引用它时可能用的写法 @return list<string> */
    private static function changedRoot(array $schema, array $stored, array $root): array
    {
        $byId = InstanceWritePolicy::byId($schema);
        $out = [];
        foreach ($byId as $f) {
            if (InstanceWritePolicy::insideSubform($f, $byId) || InstanceWritePolicy::inherits($f, $byId, 'readonly', true)) {
                continue;
            }
            foreach (InstanceWritePolicy::keys($f) as $k) {
                if (array_key_exists($k, $root) && ! RowValue::same($root[$k], $stored[$k] ?? null)) {
                    $out = array_merge($out, self::refs($f));
                    break;
                }
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function refs(array $field): array
    {
        $label = self::text($field['label'] ?? null);

        return $label === '' ? InstanceWritePolicy::keys($field) : array_merge(InstanceWritePolicy::keys($field), [$label]);
    }

    private static function text(mixed $v): string
    {
        return is_scalar($v) ? trim((string) $v) : '';
    }

    /** 这一列「新增」时的规矩。直接问上游那套主表的判断，不另写一份 */
    private function kind(array $field): string
    {
        $key = self::text($field['id'] ?? null);
        [$out] = $this->guard->stripForCreate([['parentId' => null, 'readonly' => true] + $field], [$key => self::PROBE], []);
        if (! array_key_exists($key, $out)) {
            return 'none';
        }

        return $out[$key] === self::PROBE ? 'dynamic' : 'static';
    }

    private function withoutSerials(array $row): array
    {
        foreach ($this->guarded as $id => $kind) {
            if ($kind === 'serial') {
                $row = $this->put($row, $id, false, null);
            }
        }

        return $row;
    }

    /** 新的一行 */
    private function fresh(array $row): array
    {
        $row = $this->withoutSerials($row);
        foreach ($this->guarded as $id => $kind) {
            if ($kind === 'serial' || $kind === 'dynamic' || ! $this->has($row, $id)) {
                continue;
            }
            if ($kind === 'static') {
                [$v] = $this->guard->stripForCreate([['id' => 'v', 'code' => 'v', 'name' => 'v', 'parentId' => null, 'readonly' => true] + $this->columns[$id]], ['v' => $this->value($row, $id)], []);
                $row = $this->put($row, $id, true, $v['v'] ?? null);
            } elseif (! RowValue::blank($this->value($row, $id))) {
                [$how, $v] = $this->fill->check($this->columns[$id], $this->subformId, $row, $this->value($row, $id));
                $row = $this->put($row, $id, $how !== 'none', $v);
            }
        }

        return $row;
    }

    /**
     * 认出来的旧行：受保护的列保留原值，没带上来的隐藏列也保留。
     *
     * @param  list<string>  $changed  主表里改了的字段
     */
    private function settle(array $row, array $old, array $changed): array
    {
        foreach ($this->keep as $id => $f) {
            if (! $this->has($row, $id) && $this->has($old, $id)) {
                $row = $this->put($row, $id, true, $this->value($old, $id));
            }
        }
        foreach ($this->columns as $id => $f) {
            if (! isset($this->guarded[$id]) && ! RowValue::same($this->value($row, $id), $this->value($old, $id))) {
                $changed = array_merge($changed, self::refs($f));
            }
        }
        $open = $this->guarded;
        // 只读列之间也会连着变（选了产品带出型号，型号又联动出单价），所以转到没有新的变化为止
        do {
            $again = false;
            foreach ($open as $id => $kind) {
                $next = $this->follow((string) $id, $kind, $row, $old, $changed);
                if ($next === null) {
                    continue;
                }
                unset($open[$id]);
                $row = $this->put($row, (string) $id, $next[0], $next[1]);
                if (! RowValue::same($next[1], $this->value($old, (string) $id))) {
                    $changed = array_merge($changed, self::refs($this->columns[$id]));
                }
                $again = true;
            }
        } while ($again && $open !== []);
        foreach (array_keys($open) as $id) {
            $row = $this->put($row, $id, $this->has($old, $id), $this->value($old, $id));
        }

        return $row;
    }

    /**
     * 已有的行上，这个只读列这次有没有理由变。
     *
     * @return array{0: bool, 1: mixed}|null [写不写, 写什么]；null = 没有理由，保留原值
     */
    private function follow(string $id, string $kind, array $row, array $old, array $changed): ?array
    {
        $f = $this->columns[$id];
        $has = $this->has($row, $id);
        $sent = $this->value($row, $id);
        $was = $this->value($old, $id);
        if ($kind === 'none') {
            $moved = $this->fill->moved($f, $this->subformId, $row, $old);
            if (! $moved && (! $has || RowValue::same($sent, $was))) {
                return null;
            }
            [$how, $v] = $this->fill->check($f, $this->subformId, $row, $sent);
            if ($how === 'match') {
                return [true, $v]; // 换了来源，或者重新选了同一条来刷新
            }
            if (! $moved || RowValue::same($sent, $was) && $how === 'none') {
                return null;
            }

            return [$how !== 'none', $v];
        }
        if ($kind !== 'dynamic' || ! $has) {
            return null;
        }
        $s = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
        // 公式默认值、当前人 / 时间：页面只给新行算，旧行不变。会跟着变的只有联动，和表里实时算的公式
        $text = ((string) ($s['defaultMode'] ?? '') === 'linkage' ? json_encode([$s['defaultLinkage'] ?? null], JSON_UNESCAPED_UNICODE) : '')
            .(is_scalar($s['formulaText'] ?? null) ? (string) $s['formulaText'] : '');
        foreach ($text === '' ? [] : $changed as $ref) {
            if ($ref !== '' && str_contains($text, trim((string) json_encode($ref, JSON_UNESCAPED_UNICODE), '"'))) {
                return [true, $sent];
            }
        }

        return null;
    }

    /**
     * @param  array<int|string, mixed>  $rows
     * @param  list<array<string, mixed>>  $old
     * @param  list<string>  $changed
     * @return array<int|string, mixed>
     */
    private function rows(array $rows, array $old, array $changed): array
    {
        $in = array_values(array_filter($rows, 'is_array'));
        $pairs = $old === [] ? [] : $this->match($in, $old);
        foreach ($in as $i => $row) {
            $in[$i] = isset($pairs[$i]) ? $this->settle($row, $old[$pairs[$i]], $changed) : $this->fresh($row);
        }

        return $in;
    }

    /**
     * 提交的每一行是库里哪一行。按把握从大到小：
     *   1. 带上来的内容全一样；
     *   2. 受保护的列全一样（改的是别的列）；
     *   3. 受保护的列对不上：看其他列有多像，再看是不是同一个位置。像新加的一行就不硬配，免得新行拿到被删那一行的只读值。
     *
     * @param  list<array<string, mixed>>  $in
     * @param  list<array<string, mixed>>  $old
     * @return array<int, int> 提交的第几行 => 库里的第几行
     */
    private function match(array $in, array $old): array
    {
        $sent = [];
        foreach (array_keys($this->columns) as $id) {
            foreach ($in as $row) {
                if ($this->has($row, $id)) {
                    $sent[$id] = true;
                    break;
                }
            }
        }
        $ids = array_keys($sent);
        $locked = array_values(array_filter($ids, fn (string $id): bool => isset($this->guarded[$id])));
        $free = array_values(array_diff($ids, $locked));
        $pairs = $used = [];
        $this->pairSame($in, $old, $ids, $pairs, $used, false);
        $this->pairSame($in, $old, $locked, $pairs, $used, true);

        $left = array_keys(array_diff_key($in, $pairs));
        $rest = array_keys(array_diff_key($old, $used));
        if ($left === [] || $rest === []) {
            return $pairs;
        }
        $inSig = $oldSig = $oldLocked = $filled = [];
        foreach ($left as $i) {
            $inSig[$i] = $this->cells($in[$i], $free);
        }
        foreach ($rest as $j) {
            $oldSig[$j] = $this->cells($old[$j], $free);
            $oldLocked[$j] = $this->cells($old[$j], $locked);
            $filled[$j] = count(array_filter($oldSig[$j], static fn (string $v): bool => $v !== ''));
        }
        $wide = count($left) * count($rest) <= 200_000; // 行太多时只看同一个位置，不逐对比
        $found = [];
        foreach ($left as $i) {
            $new = $this->looksNew($in[$i], $locked);
            $mine = $this->cells($in[$i], $locked);
            foreach ($wide ? $rest : array_intersect([$i], $rest) as $j) {
                $score = 0;
                foreach ($free as $n => $_) {
                    $score += $inSig[$i][$n] !== '' && $inSig[$i][$n] === $oldSig[$j][$n] ? 1 : 0;
                }
                $alike = $mine === $oldLocked[$j];
                $ok = match (true) {
                    $score * 2 >= $filled[$j] && $score > 0, ! $new && $score > 0 => true,
                    $i !== $j => false,
                    ! $new => true,
                    $score > 0 => $alike,
                    // 同一个位置、别的列全变了：只有一列可填的才当成改了这一行，否则当成删了再加的
                    default => $filled[$j] <= 1 && ($alike || implode('', $mine) !== ''),
                };
                if ($ok) {
                    $found[] = [$score, $i === $j ? 1 : 0, $i, $j];
                }
            }
        }
        usort($found, static fn (array $a, array $b): int => [$b[0], $b[1], $a[2], $a[3]] <=> [$a[0], $a[1], $b[2], $b[3]]);
        foreach ($found as [, , $i, $j]) {
            if (! isset($pairs[$i]) && ! isset($used[$j])) {
                $pairs[$i] = $j;
                $used[$j] = true;
            }
        }

        return $pairs;
    }

    /** 这几列全一样的配成一对；同一个位置的优先。$solid：这几列全空的不算 */
    private function pairSame(array $in, array $old, array $ids, array &$pairs, array &$used, bool $solid): void
    {
        if ($ids === []) {
            return;
        }
        $bucket = $sig = [];
        foreach ($old as $j => $row) {
            if (! isset($used[$j])) {
                $sig[$j] = implode("\0", $this->cells($row, $ids));
            }
        }
        $blank = implode("\0", array_fill(0, count($ids), ''));
        $wait = [];
        foreach ($in as $i => $row) {
            if (isset($pairs[$i])) {
                continue;
            }
            $s = implode("\0", $this->cells($row, $ids));
            if ($solid && $s === $blank) {
                continue;
            }
            if (! isset($used[$i]) && ($sig[$i] ?? null) === $s) {
                $pairs[$i] = $i;
                $used[$i] = true;
            } else {
                $wait[$i] = $s;
            }
        }
        foreach ($sig as $j => $s) {
            if (! isset($used[$j])) {
                $bucket[$s][] = $j;
            }
        }
        foreach ($wait as $i => $s) {
            if (! empty($bucket[$s])) {
                $j = array_shift($bucket[$s]);
                $pairs[$i] = $j;
                $used[$j] = true;
            }
        }
    }

    /** 受保护的列都是新行该有的样子（空的，或者默认值） */
    private function looksNew(array $row, array $locked): bool
    {
        foreach ($locked as $id) {
            $v = $this->value($row, $id);
            if (RowValue::blank($v) || $this->guarded[$id] === 'dynamic') {
                continue;
            }
            $fresh = $this->fresh($row);
            if (! $this->has($fresh, $id) || ! RowValue::same($this->value($fresh, $id), $v)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private function cells(array $row, array $ids): array
    {
        return array_map(fn (string $id): string => RowValue::canonical($this->value($row, $id)), $ids);
    }

    private function has(array $row, string $id): bool
    {
        foreach ($this->keys[$id] as $k) {
            if (array_key_exists($k, $row)) {
                return true;
            }
        }

        return false;
    }

    private function value(array $row, string $id): mixed
    {
        foreach ($this->order($id) as $k) {
            if (array_key_exists($k, $row)) {
                return $row[$k];
            }
        }

        return null;
    }

    /** 读取以标识（code）为准，其次编号、名称 @return list<string> */
    private function order(string $id): array
    {
        $code = self::text($this->columns[$id]['code'] ?? null);

        return in_array($code, $this->keys[$id], true) ? array_values(array_unique([$code, ...$this->keys[$id]])) : $this->keys[$id];
    }

    /** 写一格：别的写法都清掉，只留标识那一个键 */
    private function put(array $row, string $id, bool $set, mixed $value): array
    {
        $key = $this->order($id)[0];
        foreach ($this->keys[$id] as $k) {
            if ($k !== $key || ! $set) {
                unset($row[$k]);
            }
        }
        if ($set) {
            $row[$key] = $value;
        }

        return $row;
    }
}
