<?php

namespace App\Jdy2;

use App\Support\FormRichTextValues;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Manager;

/**
 * jdy2 overlay 新增文件：保存时逐字段比对，防止两个人先后改同一张单、后存的盖掉先存的。
 *
 * 页面带上「改之前看到的值」（base_values / base_subform_values）才比，不带就和以前完全一样。
 * 这里只负责比；比完到写之间单子又变了，由 GuardedInstanceWrite 的条件写拦住，再由 Jdy2FieldBaseRetry 重读重比。
 *
 * 明细行写在主单之后，主单的状态和主表值可能一点没变。所以每次写明细都在主单上留一个新编号（LINES）：
 *   at 不是 0 = 正写到一半，要比明细的人等一下再来；写完把 at 归 0。
 *   编号和读的时候不一样 = 明细被别人动过，条件写（where）写不进去。
 *   whole / whole_at = 最近一次「整张明细一起换」的编号和开始时间：那时单独改一行会落在马上要删掉的旧行上，要拦；
 *   两个人各改各的一行互不影响，不拦（rowMark、rowWhere）。
 */
final class FieldBase
{
    public const LINES = 'jdy2_lines_writing';

    /** 写明细的人中途断了，记号最多认这么久（秒） */
    private const LINES_TTL = 60;

    /** 排队换整张明细，最多等多久（秒） */
    private const QUEUE_WAIT = 10;

    /**
     * @param  array<string, mixed>|null  $root  改之前看到的主表值，只含这次改过的
     * @param  array<string|int, mixed>|null  $subforms  改之前看到的明细，整张
     */
    public function __construct(private readonly ?array $root = null, private readonly ?array $subforms = null) {}

    public function given(): bool
    {
        return $this->root !== null || $this->subforms !== null;
    }

    /**
     * 带了旧值的保存，主表要用字段标识当键。用编号当键存不到那个字段里，比的时候又像是被别人改过，所以直接说清楚。
     * 不替他换成标识：校验规则在更前面按标识查，在这里换等于绕过规则。
     *
     * @param  list<string>  $hiddenIds  对本人隐藏的字段：照样拦，但不说是哪一个
     */
    public function assertCodes(array $schema, ?array $newRoot, array $hiddenIds = []): void
    {
        if (! $this->given()) {
            return;
        }
        $codes = $ids = [];
        foreach ($schema as $f) {
            $id = is_array($f) ? trim((string) ($f['id'] ?? '')) : '';
            $code = is_array($f) ? trim((string) ($f['code'] ?? '')) ?: $id : '';
            $codes[$code] = true;
            $ids[$id] = is_array($f) ? (trim((string) ($f['label'] ?? '')) ?: $code) : '';
        }
        $bad = array_filter(array_map('strval', array_keys(($this->root ?? []) + ($newRoot ?? []))), static fn (string $k): bool => isset($ids[$k]) && ! isset($codes[$k]));
        if ($bad === []) {
            return;
        }
        $seen = array_values(array_diff($bad, array_map('strval', $hiddenIds)));
        \Illuminate\Support\Facades\Log::info('jdy2.field_base.keyed_by_id', ['field_ids' => array_values($bad)]);
        throw new \InvalidArgumentException(($seen === [] ? \App\Jdy2Rules\ApproverEditRules::UNSEEN : "「{$ids[$seen[0]]}」").'要用字段标识提交，不能用字段编号');
    }

    /**
     * @param  array<int, array<string, mixed>>  $schema
     * @param  array<string, mixed>  $main  刚读到的正文
     * @param  callable(): array<string|int, mixed>  $lines  现在库里的明细，要用才读
     * @param  array<string, mixed>|null  $newRoot  这次要存的（已经按只读、授权裁过）
     * @param  array<string|int, mixed>|null  $newSubforms
     * @param  list<string>  $hiddenIds  对本人隐藏的字段：他带来的旧值里没有这几列，不比、也不提
     *
     * @throws FieldConflict 有字段被别人改过
     * @throws \RuntimeException 别人正在写明细，稍后重来
     */
    public function check(array $schema, array $main, callable $lines, ?array $newRoot, ?array $newSubforms, array $hiddenIds, string $stale): void
    {
        $root = array_intersect_key($this->root ?? [], $newRoot ?? []);
        // 明细用标识当键带来的，也认成编号
        $subforms = [];
        foreach ($this->subforms ?? [] as $key => $rows) {
            $subforms[InstanceWritePolicy::subform($schema, (string) $key)['id'] ?? $key] = $rows;
        }
        $subforms = array_intersect_key($subforms, $newSubforms ?? []);
        if ($root === [] && $subforms === []) {
            return;
        }
        $now = [is_array($main['root_values'] ?? null) ? $main['root_values'] : [], []];
        if ($subforms !== []) {
            if (self::linesBusy($main)) {
                throw new \RuntimeException($stale);
            }
            $now[1] = array_map(static fn (mixed $rows): array => is_array($rows) ? array_values($rows) : [], array_intersect_key($lines(), $subforms));
        }
        // 存着的老数据可能没清理过，两边都清理一遍再比
        [$root, $subforms] = FormRichTextValues::clean($schema, [$root, $subforms]);
        $now = FormRichTextValues::clean($schema, $now);
        $labels = [];
        $drop = [];
        $hidden = array_map('strval', $hiddenIds);
        foreach ($schema as $f) {
            if (! is_array($f)) {
                continue;
            }
            $id = trim((string) ($f['id'] ?? ''));
            $code = trim((string) ($f['code'] ?? '')) ?: $id;
            $label = trim((string) ($f['label'] ?? '')) ?: $code;
            $labels[$code] ??= $label;
            $labels['#'.$id] = $label;
            if (in_array($id, $hidden, true)) {
                $drop[$code] = true;
            }
        }
        $bad = [];
        foreach ($root as $code => $was) {
            $has = $now[0][$code] ?? null;
            if (! isset($drop[$code]) && ! self::same($has, $was, true) && ! self::same($has, $newRoot[$code], true)) {
                $bad[] = ['field' => (string) $code, 'label' => $labels[$code] ?? $labels['#'.$code] ?? (string) $code];
            }
        }
        foreach ($subforms as $id => $was) {
            $cut = static fn (mixed $rows): array => array_map(static fn (mixed $r): mixed => is_array($r) ? array_diff_key($r, $drop) : $r, is_array($rows) ? array_values($rows) : []);
            $has = $cut($now[1][$id] ?? []);
            if (! self::same($has, $cut($was), true) && ! self::same($has, $cut($newSubforms[$id]), true)) {
                $bad[] = ['field' => (string) $id, 'label' => $labels['#'.$id] ?? '明细'];
            }
        }
        if ($bad !== []) {
            throw new FieldConflict($bad);
        }
    }

    /**
     * 这次存进去的样子，只含这次存的字段，去掉对本人隐藏的。
     *
     * @return array<string, array<string|int, mixed>>
     */
    public function saved(array $schema, ?array $root, ?array $subforms, array $hiddenIds): array
    {
        $drop = [];
        foreach ($schema as $f) {
            if (is_array($f) && in_array((string) ($f['id'] ?? ''), array_map('strval', $hiddenIds), true)) {
                $drop += array_flip(InstanceWritePolicy::keys($f));
            }
        }
        $subforms = array_filter($subforms ?? [], 'is_array');

        return array_filter([
            'root_values' => array_diff_key($root ?? [], $drop),
            'subform_values' => array_map(static fn (array $rows): array => array_map(static fn (mixed $r): mixed => is_array($r) ? array_diff_key($r, $drop) : $r, array_values($rows)), array_diff_key($subforms, $drop)),
        ], static fn (array $v): bool => $v !== []);
    }

    /**
     * 该重算、但服务端算不了，停在原值的公式。对本人隐藏的不列，名字也不露。
     *
     * @param  list<string>  $ids
     * @return array{formula_kept?: list<array{field: string, label: string}>}
     */
    public static function kept(array $schema, array $ids, array $hiddenIds): array
    {
        $out = [];
        foreach ($schema as $f) {
            $id = is_array($f) ? trim((string) ($f['id'] ?? '')) : '';
            if ($id !== '' && in_array($id, $ids, true) && ! in_array($id, array_map('strval', $hiddenIds), true)) {
                $code = trim((string) ($f['code'] ?? '')) ?: $id;
                $out[] = ['field' => $code, 'label' => trim((string) ($f['label'] ?? '')) ?: $code];
            }
        }

        return $out === [] ? [] : ['formula_kept' => $out];
    }

    /**
     * 两个值算不算一样：数字和数字字符串一样；null、空串、空数组、没有这个键都一样；对象不看键的顺序，数组看顺序。
     * 请求进来时首尾空白会被框架去掉，库里的老值不一定，所以首尾空白也不算差别。
     *
     * @param  bool  $page  其中一边是从浏览器来的：浏览器里 16 位以上的整数会差一点点（9007199254740993 读出来是 …992），这种不算差别
     */
    public static function same(mixed $a, mixed $b, bool $page = false): bool
    {
        [$a, $b] = [self::plain($a), self::plain($b)];
        if ($a === $b) {
            return true;
        }
        if (is_array($a) && is_array($b)) {
            if (array_is_list($a) && array_is_list($b) && count($a) !== count($b)) {
                return false;
            }
            foreach (array_keys($a + $b) as $k) {
                if (! self::same($a[$k] ?? null, $b[$k] ?? null, $page)) {
                    return false;
                }
            }

            return true;
        }
        if ((is_int($a) || is_float($a) || is_int($b) || is_float($b)) && is_numeric($a) && is_numeric($b)) {
            return ($page || ! (is_int($a) && is_int($b))) && (float) $a === (float) $b;
        }

        return false;
    }

    private static function plain(mixed $v): mixed
    {
        if (is_object($v)) {
            $v = (array) $v;
        }
        if (is_string($v)) {
            $v = preg_replace('~^[\s\x{FEFF}\x{200B}\x{200E}]+|[\s\x{FEFF}\x{200B}\x{200E}]+$~u', '', $v) ?? trim($v);
        }

        if (is_array($v) && ! array_is_list($v) && array_filter(array_map(self::plain(...), $v), static fn (mixed $x): bool => $x !== null) === []) {
            return null;   // 每一项都是空的对象，等于没填
        }

        return $v === '' || $v === [] ? null : $v;
    }

    // ---- 写明细的记号 ----

    /** 写主单时多带的条件：带了明细旧值的，明细还是刚才读到的那一版才写 @return array<string, mixed> */
    public function where(array $main): array
    {
        return $this->subforms === null ? [] : self::linesWhere($main);
    }

    /** 明细还是读的时候那样才写得进去 @return array<string, mixed> */
    public static function linesWhere(array $main): array
    {
        return [self::LINES.'.id' => is_array($main[self::LINES] ?? null) ? (string) ($main[self::LINES]['id'] ?? '') : null];
    }

    /** 写主单时一起写上；不写明细的返回空 @return array<string, mixed> */
    public static function linesMark(string $token): array
    {
        return $token === '' ? [] : [self::LINES => ['id' => $token, 'at' => time(), 'whole' => $token, 'whole_at' => time()]];
    }

    /** 单独改几行用的记号：不动「整张换」那两项 @return array<string, mixed> */
    public static function rowMark(string $token): array
    {
        return [self::LINES.'.id' => $token, self::LINES.'.at' => time()];
    }

    /** 从读主单到现在没有人整张换过明细，也没有人正在换，才能单独改一行 @return array<string, mixed> */
    public static function rowWhere(array $main): array
    {
        $m = is_array($main[self::LINES] ?? null) ? $main[self::LINES] : [];

        return [self::LINES.'.whole' => $m['whole'] ?? null, '$or' => [[self::LINES.'.whole_at' => null], [self::LINES.'.whole_at' => ['$lte' => time() - self::LINES_TTL]]]];
    }

    public static function linesDone(string $dsn, string $dbName, string $collection, string $id, string $token): void
    {
        if ($token === '') {
            return;
        }
        $bulk = new BulkWrite;
        $bulk->update(['_id' => new ObjectId($id), self::LINES.'.id' => $token], ['$set' => [self::LINES.'.at' => 0]], ['multi' => false]);
        $bulk->update(['_id' => new ObjectId($id), self::LINES.'.whole' => $token], ['$set' => [self::LINES.'.whole_at' => 0]], ['multi' => false]);
        (new Manager($dsn))->executeBulkWrite($dbName.'.'.$collection, $bulk);
    }

    /**
     * 要换整张明细的排队：同一张单一次只让一个人写，返回「放开」。
     * 等不到（前一个卡住了、锁用不了）就照原来的办法写，不能因为排队让人存不了单。
     */
    public static function queue(string $token, string $dbName, string $id): \Closure
    {
        if ($token === '') {
            return static function (): void {};
        }
        $name = NamedLock::name('jdy2lines', $dbName, strtolower($id));
        if (! NamedLock::acquire($name, self::QUEUE_WAIT)) {
            \Illuminate\Support\Facades\Log::warning('jdy2.lines.queue_timeout', ['db' => $dbName, 'instance_id' => $id]);

            return static function (): void {};
        }

        return static fn () => NamedLock::release($name);
    }

    /** 从读主单到现在，明细没有人写过、也没有人正在写 */
    public static function linesQuiet(array $main, array $now): bool
    {
        return ! self::linesBusy($now) && ! self::linesBusy($main) && ($main[self::LINES]['id'] ?? null) === ($now[self::LINES]['id'] ?? null);
    }

    /**
     * 行数和打开时一样、和现在库里的不一样的明细：别人加过行或删过行。
     *
     * @param  array<string|int, mixed>  $sent
     * @param  array<string|int, mixed>  $now
     * @return list<array{field: string, label: string}>
     */
    public function rowsMoved(array $schema, array $sent, array $now, array $hiddenIds = []): array
    {
        $out = [];
        foreach ($this->subforms ?? [] as $key => $was) {
            $f = InstanceWritePolicy::subform($schema, (string) $key);
            $id = (string) ($f['id'] ?? $key);
            if (in_array($id, array_map('strval', $hiddenIds), true)) {
                continue; // 对他隐藏的明细，不提
            }
            if (is_array($was) && is_array($sent[$id] ?? null) && count($was) === count($sent[$id]) && count($was) !== count((array) ($now[$id] ?? []))) {
                $out[] = ['field' => $id, 'label' => trim((string) ($f['label'] ?? '')) ?: '明细'];
            }
        }

        return $out;
    }

    public static function linesBusy(array $main): bool
    {
        $m = $main[self::LINES] ?? null;

        return is_array($m) && (int) ($m['at'] ?? 0) > time() - self::LINES_TTL;
    }
}
