<?php

namespace App\Jdy2Counter;

use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Manager;

/**
 * jdy2 overlay 新增文件：账本。规则和余额怎么读，占住、落账、放开怎么写，都只在这里。
 *
 * 加锁顺序固定：先单据行，再余额行（按编号从小到大），所以两张单反着顺序领两种东西也不会互相等死。
 * 余额行、单据行在事务外先占好（insertOrIgnore），事务里只更新已有的行。
 */
final class CounterBook
{
    public function __construct(private readonly TenantConnectionManager $connections, private readonly AppObjectNames $names) {}

    public static function mode(int $companyId): string
    {
        $mode = (string) config('jdy2_counter.mode', 'off');
        $only = (array) config('jdy2_counter.companies', []);

        return $mode !== 'off' && $companyId > 0 && ($only === [] || in_array($companyId, $only, true)) ? $mode : 'off';
    }

    /**
     * 这张表单上启用过的规则（含已停用的：老单还要照它退）。只查一次库；没建过表就是没有规则。
     *
     * @return array<int, object>
     */
    public function rules(string $conn, int $systemId, int $columnId): array
    {
        return CounterTables::orNone(static fn () => DB::connection($conn)->table(CounterTables::RULES)->where('system_id', $systemId)->where('column_id', $columnId)
            ->where('status', '!=', 'draft')->orderBy('id')->get(['id', 'name', 'status', 'version'])->keyBy('id')->all(), []);
    }

    /**
     * @param  array<int|string, int>  $locks  规则编号 => 版本
     * @return array{0: list<array{id: int, version: int, config: array<string, mixed>}>, 1: array<int, object>}
     */
    public function load(string $conn, array $locks): array
    {
        if ($locks === []) {
            return [[], []];
        }
        $rules = [];
        $ids = [];
        $q = DB::connection($conn)->table(CounterTables::VERSIONS)->where(function ($w) use ($locks): void {
            foreach ($locks as $id => $version) {
                $w->orWhere(static fn ($x) => $x->where('rule_id', (int) $id)->where('version', (int) $version));
            }
        })->orderBy('rule_id');
        foreach ($q->get(['rule_id', 'version', 'config']) as $r) {
            $c = (array) json_decode((string) $r->config, true);
            $rules[] = ['id' => (int) $r->rule_id, 'version' => (int) $r->version, 'config' => $c];
            array_push($ids, ...array_map(static fn (array $l): int => (int) $l['field_id'], (array) ($c['lines'] ?? [])));
        }
        if (count($rules) !== count($locks)) {
            throw new CounterRejected(CounterRejected::PAUSED, '这张表单的加减规则出了问题，暂时不能提交，请联系管理员');
        }

        return [$rules, DB::connection($conn)->table(CounterTables::FIELDS)->whereIn('id', array_unique($ids))->get()->keyBy('id')->all()];
    }

    public function doc(string $conn, int $systemId, string $recordId, bool $lock = false): ?object
    {
        $q = DB::connection($conn)->table(CounterTables::DOCS)->where('system_id', $systemId)->where('record_id', strtolower($recordId));

        return ($lock ? $q->lockForUpdate() : $q)->first();
    }

    /** @return array<string, string> 「规则:数:记录」=> 已经算了多少 */
    public function counted(string $conn, int $docId): array
    {
        $out = [];
        foreach (DB::connection($conn)->table(CounterTables::AMOUNTS.' as a')->join(CounterTables::BALANCES.' as b', 'b.id', '=', 'a.balance_id')
            ->where('a.doc_id', $docId)->get(['a.rule_id', 'b.field_id', 'b.record_id', 'a.counted']) as $r) {
            $out[$r->rule_id.':'.$r->field_id.':'.$r->record_id] = (string) $r->counted;
        }
        ksort($out);

        return $out;
    }

    /**
     * 要新增扣减的记录必须还在、而且是规则指定的那张表里的。
     *
     * @param  array<string, string>  $want
     * @param  array<string, string>  $counted
     * @param  array<int, object>  $fields
     * @param  array<string, list<array{row: int, target: string}>>  $rows
     */
    public function assertTargets(string $conn, array $want, array $counted, array $fields, array $rows, string $self): void
    {
        $check = [];
        foreach ($want as $k => $n) {
            if (Dec::cmp(Dec::abs($n), Dec::abs($counted[$k] ?? '0')) > 0) {
                [, $f, $id] = explode(':', $k);
                $id === strtolower($self) || $check[$f][] = $id;   // 改本单自己的数：新建、草稿转提交时本单还不是「已提交」
            }
        }
        foreach ($check as $f => $ids) {
            if (($shut = \App\Support\Jdy2\SystemState::shut($conn, [(int) $fields[(int) $f]->system_id])) !== []) { // jdy2-close: counter target
                throw new CounterRejected(CounterRejected::TARGET_INVALID, '自动加减要更新的表所在的系统'.(in_array('gone', $shut, true) ? '已删除' : '已关闭').'，暂时不能提交，请联系管理员恢复该系统或停用这条规则');
            }
            $field = $fields[(int) $f];
            $ok = array_flip(array_map('strtolower', DB::connection($conn)->table($this->names->formInstancesIndex((int) $field->system_id))
                ->where('system_id', (int) $field->system_id)->where('column_id', (int) $field->column_id)
                ->whereIn('mongo_instance_id', $ids)->where('status', 'submitted')->pluck('mongo_instance_id')->all()));
            $errors = [];
            foreach (array_unique($ids) as $id) {
                foreach (isset($ok[$id]) ? [] : ($rows[$f.':'.$id] ?? [['row' => 0, 'target' => '']]) as $r) {
                    $errors[] = ['row' => $r['row'], 'target' => $r['target']];
                }
            }
            if ($errors !== []) {
                $e = $errors[0];
                throw new CounterRejected(CounterRejected::TARGET_INVALID, CounterCalc::at($e['row']).'选的'.($e['target'] === '' ? '记录' : "「{$e['target']}」").'已经不存在，请重新选', $errors);
            }
        }
    }

    /**
     * 「数:记录」=> 余额行编号；没有的先占好（在事务外调用）。
     *
     * @param  list<string>  $keys
     * @return array<string, int>
     */
    public function balanceIds(string $conn, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $db = DB::connection($conn);
        $find = static function () use ($db, $keys): array {
            $out = [];
            foreach ($db->table(CounterTables::BALANCES)->where('dim', '')->where(static function ($w) use ($keys): void {
                foreach ($keys as $k) {
                    [$f, $id] = explode(':', $k);
                    $w->orWhere(static fn ($x) => $x->where('field_id', (int) $f)->where('record_id', $id));
                }
            })->get(['id', 'field_id', 'record_id']) as $r) {
                $out[$r->field_id.':'.$r->record_id] = (int) $r->id;
            }

            return $out;
        };
        $have = $find();
        $new = array_diff($keys, array_keys($have));
        if ($new !== []) {
            $db->table(CounterTables::BALANCES)->insertOrIgnore(array_map(static function (string $k): array {
                [$f, $id] = explode(':', $k);

                return ['field_id' => (int) $f, 'record_id' => $id, 'dim' => '', 'created_at' => now(), 'updated_at' => now()];
            }, array_values($new)));
            $have = $find();
        }

        return $have;
    }

    /**
     * 每个余额要变多少（同一张单里几条规则合在一起算）。
     *
     * @return array<string, string> 「数:记录」=> 变多少，不变的不在里面
     */
    public static function net(array $want, array $counted): array
    {
        $net = [];
        foreach (array_keys($want + $counted) as $k) {
            $d = Dec::sub($want[$k] ?? '0', $counted[$k] ?? '0');
            [, $f, $id] = explode(':', $k);
            $net[$f.':'.$id] = Dec::add($net[$f.':'.$id] ?? '0', $d);
        }

        return array_filter($net, static fn (string $v): bool => ! Dec::zero($v));
    }

    /**
     * 占住（事务里调）。每个余额只有一条带条件的更新：「够才占，不够一行都不改」，不是先查再改。
     *
     * @param  array<string, string>  $net
     * @param  array<string, int>  $ids
     * @param  array<int, object>  $fields
     * @param  array<int, bool>  $show  数 => 能不能把余量告诉填表人
     * @return array{holds: array<int, array{0: string, 1: string}>, over: list<int>} holds：余额编号 => [占出, 占入]；over：超了但允许存的
     */
    public function hold(string $conn, array $net, array $ids, array $fields, array $rows, array $show): array
    {
        $db = DB::connection($conn);
        $order = [];
        foreach (array_keys($net) as $k) {
            $order[$ids[$k]] = $k;
        }
        ksort($order);
        $holds = [];
        $over = [];
        $short = [];
        foreach ($order as $id => $k) {
            $field = $fields[(int) explode(':', $k)[0]];
            $out = Dec::cmp($net[$k], '0') < 0;
            $n = Dec::abs($net[$k]);
            $limit = $out ? $field->min_value : $field->max_value;
            $sql = 'UPDATE `'.CounterTables::BALANCES.'` SET '.($out ? '`hold_out` = `hold_out` + ?' : '`hold_in` = `hold_in` + ?').' WHERE `id` = ?';
            $ok = $limit === null ? $db->update($sql, [$n, $id])
                : $db->update($sql.($out ? ' AND `value` - `hold_out` - ? >= ?' : ' AND `value` + `hold_in` + ? <= ?'), [$n, $id, $n, (string) $limit]);
            if ($ok === 0 && $field->on_exceed !== 'block') {
                $ok = $db->update($sql, [$n, $id]);
                $over[] = $id;
            }
            if ($ok === 1) {
                $holds[$id] = $out ? [$n, '0'] : ['0', $n];

                continue;
            }
            $b = $db->table(CounterTables::BALANCES)->where('id', $id)->first();
            $left = $out ? Dec::sub(Dec::sub((string) $b->value, (string) $b->hold_out), (string) $limit) : Dec::sub(Dec::sub((string) $limit, (string) $b->value), (string) $b->hold_in);
            foreach ($rows[$k] ?? [['row' => 0, 'target' => '']] as $r) {
                $short[] = ['out' => $out, 'row' => $r['row'], 'target' => $r['target'], 'field' => (string) $field->label]
                    + (($show[(int) $field->id] ?? false) ? ['available' => Dec::show(Dec::cmp($left, '0') < 0 ? '0' : $left), 'need' => Dec::show($n), 'short' => Dec::show(Dec::sub($n, $left))] : []);
            }
        }
        if ($short !== []) {
            throw self::notEnough($short);
        }

        return ['holds' => $holds, 'over' => $over];
    }

    /** 放开占住的（事务里调） */
    public function release(string $conn, array $holds): void
    {
        ksort($holds);
        foreach ($holds as $id => [$out, $in]) {
            DB::connection($conn)->update('UPDATE `'.CounterTables::BALANCES.'` SET `hold_out` = `hold_out` - ?, `hold_in` = `hold_in` - ? WHERE `id` = ?', [$out, $in, (int) $id]);
        }
    }

    /**
     * 落账（事务里、已经锁着单据行时调）：放开占住 → 改余额 → 写流水 → 记下这张单已经算了多少。
     *
     * @param  array<string, string>  $want
     * @param  array<int|string, int>  $locks
     * @return array<int, array{field: int, record: string, value: string, seq: int}> 变过的余额
     */
    public function apply(string $conn, object $doc, array $want, array $locks, array $ids, array $holds, array $over, string $opId, string $reason, int $actorId): array
    {
        $db = DB::connection($conn);
        $counted = $this->counted($conn, (int) $doc->id);
        $todo = array_fill_keys(array_keys($holds), []);
        foreach (array_keys($want + $counted) as $k) {
            [$rule, $f, $rec] = explode(':', $k);
            $d = Dec::sub($want[$k] ?? '0', $counted[$k] ?? '0');
            if (! Dec::zero($d)) {
                $todo[$ids[$f.':'.$rec]][] = [(int) $rule, $d, $want[$k] ?? '0', (int) $f, $rec];
            }
        }
        ksort($todo);
        $versions = $db->table(CounterTables::AMOUNTS)->where('doc_id', $doc->id)->pluck('rule_version', 'rule_id')->all();
        $changed = [];
        foreach ($todo as $id => $list) {
            $b = $db->table(CounterTables::BALANCES)->where('id', $id)->lockForUpdate()->first();
            $value = (string) $b->value;
            $seq = (int) $b->seq;
            foreach ($list as [$rule, $d, $total, $f, $rec]) {
                $value = Dec::add($value, $d);
                $version = (int) ($locks[$rule] ?? $versions[$rule] ?? 0);
                $db->table(CounterTables::LEDGER)->insert(['balance_id' => $id, 'seq' => ++$seq, 'delta' => $d, 'after_value' => $value, 'reason' => $reason,
                    'doc_id' => $doc->id, 'rule_id' => $rule, 'rule_version' => $version, 'op_id' => $opId, 'exceeded' => in_array($id, $over, true), 'actor_id' => max(0, $actorId), 'created_ts' => time()]);
                $at = ['doc_id' => $doc->id, 'rule_id' => $rule, 'balance_id' => $id];
                Dec::zero($total) ? $db->table(CounterTables::AMOUNTS)->where($at)->delete() : $db->table(CounterTables::AMOUNTS)->updateOrInsert($at, ['rule_version' => $version, 'counted' => $total]);
                $changed[$id] = ['field' => $f, 'record' => $rec, 'value' => $value, 'seq' => $seq];
            }
            [$out, $in] = $holds[$id] ?? ['0', '0'];
            $db->update('UPDATE `'.CounterTables::BALANCES.'` SET `value` = ?, `seq` = ?, `stale` = 1, `hold_out` = `hold_out` - ?, `hold_in` = `hold_in` - ?, `updated_at` = ? WHERE `id` = ?', [$value, $seq, $out, $in, now(), $id]);
        }

        return $changed;
    }

    /**
     * @param  array<string, int>  $ids
     * @return array<int, array{field: int, record: string, value: string, seq: int}>
     */
    public function current(string $conn, array $ids): array
    {
        return DB::connection($conn)->table(CounterTables::BALANCES)->whereIn('id', array_values($ids))->get()
            ->mapWithKeys(static fn ($b): array => [(int) $b->id => ['field' => (int) $b->field_id, 'record' => (string) $b->record_id, 'value' => (string) $b->value, 'seq' => (int) $b->seq]])->all();
    }

    /** 把账本里的数写回那条记录（只是给人看的副本）。认流水号，旧的盖不掉新的（$force：同一号也重写，核对时用）；写不成不影响单子：余额行还标着 stale，恢复任务会补 */
    public function show(int $companyId, string $conn, array $changed, bool $force = false): void
    {
        if ($changed === []) {
            return;
        }
        try {
            $fields = DB::connection($conn)->table(CounterTables::FIELDS)->whereIn('id', array_unique(array_column($changed, 'field')))->get()->keyBy('id');
            $manager = new Manager($this->connections->buildMongoDsn());
            $db = $this->connections->tenantMysqlDatabaseName($companyId);
            foreach ($changed as $c) {
                $f = $fields[$c['field']];
                if ((int) $f->controlled !== 1) {   // 这个数已经还给人手工改了，不再往回写
                    DB::connection($conn)->table(CounterTables::BALANCES)->where('field_id', $c['field'])->where('record_id', $c['record'])->update(['stale' => 0]);

                    continue;
                }
                $seq = 'jdy2_counter_seq.'.$f->code;
                $n = Dec::show($c['value']);
                $bulk = new BulkWrite;
                $bulk->update(['_id' => new ObjectId($c['record']), '$or' => [[$seq => ['$exists' => false]], [$seq => [$force ? '$lte' : '$lt' => $c['seq']]]]],
                    ['$set' => ['root_values.'.$f->code => str_contains($n, '.') ? (float) $n : (int) $n, $seq => $c['seq']]], ['multi' => false]);
                $manager->executeBulkWrite($db.'.'.$this->names->mongoFormInstances((int) $f->system_id), $bulk);
                DB::connection($conn)->table(CounterTables::BALANCES)->where('field_id', $c['field'])->where('record_id', $c['record'])->where('dim', '')->where('seq', $c['seq'])->update(['stale' => 0]);
            }
        } catch (\Throwable $e) {
            Log::warning('jdy2.counter.copy_failed', ['company_id' => $companyId, 'balances' => array_keys($changed), 'error' => $e->getMessage()]);
        }
    }

    /** 数还给人手工改：去掉记录上「由系统计算」的记号，不然保存时还会绕开它，手工改的数悄悄丢掉 */
    public function unmark(int $companyId, object $f): void
    {
        $bulk = new BulkWrite;
        $bulk->update(['system_id' => (int) $f->system_id, 'column_id' => (int) $f->column_id, 'jdy2_counter_seq.'.$f->code => ['$exists' => true]], ['$unset' => ['jdy2_counter_seq.'.$f->code => 1]], ['multi' => true]);
        (new Manager($this->connections->buildMongoDsn()))->executeBulkWrite($this->connections->tenantMysqlDatabaseName($companyId).'.'.$this->names->mongoFormInstances((int) $f->system_id), $bulk);
    }

    /** 删单、改少也会走到这里（退回去会超过上限），所以话里不说「不能提交」。errors 里的 out：true 不够，false 会超过上限 */
    private static function notEnough(array $short): CounterRejected
    {
        $say = [];
        foreach ($short as $s) {
            $where = CounterCalc::at($s['row']).($s['target'] === '' ? '' : "「{$s['target']}」");
            $say[] = $where.($where === '' ? '' : '的').'「'.$s['field'].'」'.($s['out'] ? '不够' : '会超过上限')
                .(! isset($s['available']) ? '' : ($s['out'] ? "，还剩 {$s['available']}，这次要 {$s['need']}" : "，最多还能加 {$s['available']}，这次要加 {$s['need']}"));
        }
        $say = array_values(array_unique($say));

        return new CounterRejected(CounterRejected::NOT_ENOUGH, implode('；', array_slice($say, 0, 3)).(count($say) > 3 ? '；等 '.count($say).' 处' : '').'，这次没有生效', $short);
    }
}
