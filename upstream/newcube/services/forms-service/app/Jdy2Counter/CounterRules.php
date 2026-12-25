<?php

namespace App\Jdy2Counter;

use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;

/**
 * jdy2 overlay 新增文件：规则的存取和启用。能不能设、设得对不对在 CounterConfig 和接口里查。
 * 规则改一次多一个版本；老单按它提交时的版本退和补，所以版本只增不改。
 */
final class CounterRules
{
    public function __construct(private readonly TenantConnectionManager $connections, private readonly AppObjectNames $names, private readonly CounterBook $book) {}

    /**
     * 被改的那个数：登记一次，几条规则共用。
     *
     * @param  array{system_id: int, column_id: int, field: string, code: string, label?: string, decimals?: int, min?: ?string, max?: ?string, on_exceed?: string}  $f
     */
    public function field(string $conn, array $f): int
    {
        CounterTables::ensure($conn);
        if ($f['code'] === '' || strpbrk($f['code'], '.$') !== false) {
            throw new \InvalidArgumentException('这个字段不能自动加减');
        }
        $key = ['system_id' => $f['system_id'], 'column_id' => $f['column_id'], 'field' => $f['field']];
        DB::connection($conn)->table(CounterTables::FIELDS)->updateOrInsert($key, ['code' => $f['code'], 'label' => $f['label'] ?? '', 'decimals' => min(Dec::SCALE, max(0, $f['decimals'] ?? 2)),
            'min_value' => array_key_exists('min', $f) ? $f['min'] : '0', 'max_value' => $f['max'] ?? null, 'on_exceed' => in_array($f['on_exceed'] ?? 'block', ['warn', 'none'], true) ? $f['on_exceed'] : 'block', 'updated_at' => now()]);

        return (int) DB::connection($conn)->table(CounterTables::FIELDS)->where($key)->value('id');
    }

    public function create(string $conn, int $systemId, int $columnId, string $name, array $config, int $userId = 0): int
    {
        CounterTables::ensure($conn);

        return DB::connection($conn)->transaction(static function () use ($conn, $systemId, $columnId, $name, $config, $userId): int {
            $id = (int) DB::connection($conn)->table(CounterTables::RULES)->insertGetId(['system_id' => $systemId, 'column_id' => $columnId, 'name' => $name, 'status' => 'draft', 'version' => 1,
                'created_by' => $userId, 'updated_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
            DB::connection($conn)->table(CounterTables::VERSIONS)->insert(['rule_id' => $id, 'version' => 1, 'config' => json_encode($config, JSON_UNESCAPED_UNICODE), 'created_by' => $userId, 'created_at' => now()]);

            return $id;
        });
    }

    /** 存成新版本。换了要改的数，规则回到未启用，要重新确认起点。$seen = 页面打开时的版本，别人先改过就不存 */
    public function update(string $conn, int $id, array $config, int $userId = 0, ?string $name = null, ?int $seen = null): int
    {
        return DB::connection($conn)->transaction(static function () use ($conn, $id, $config, $userId, $name, $seen): int {
            $db = DB::connection($conn);
            $r = $db->table(CounterTables::RULES)->where('id', $id)->lockForUpdate()->first();
            if ($r->status === 'opening' || ($seen !== null && (int) $r->version !== $seen)) {
                throw new CounterRejected(CounterRejected::CONFLICT, $r->status === 'opening' ? '这条规则正在启用，请稍后再改' : '这条规则刚被别人改过，请重新打开再改');
            }
            $old = (array) json_decode((string) $db->table(CounterTables::VERSIONS)->where('rule_id', $id)->where('version', $r->version)->value('config'), true);
            $ids = static fn (array $c): array => array_map(static fn (array $l): int => (int) $l['field_id'], (array) $c['lines']);
            $v = (int) $r->version + 1;
            $db->table(CounterTables::VERSIONS)->insert(['rule_id' => $id, 'version' => $v, 'config' => json_encode($config, JSON_UNESCAPED_UNICODE), 'created_by' => $userId, 'created_at' => now()]);
            $db->table(CounterTables::RULES)->where('id', $id)->update(['version' => $v, 'updated_by' => $userId, 'updated_at' => now()] + ($name === null ? [] : ['name' => $name])
                + (array_diff($ids($config), $ids($old)) !== [] && $r->status === 'enabled' ? ['status' => 'disabled'] : []));

            return $v;
        });
    }

    /**
     * 启用。先把来源表单短暂拦住，再给还没有账的记录定起点，最后放开。
     *
     * @param  array<string, string>|null  $given  「数:记录」=> 起点；null = 用表里现在的数
     */
    public function enable(int $companyId, string $conn, int $id, int $userId = 0, ?array $given = null): void
    {
        $db = DB::connection($conn);
        $r = $db->table(CounterTables::RULES)->where('id', $id)->first();
        if ($db->table(CounterTables::RULES)->where('id', $id)->where('version', $r->version)->whereIn('status', ['draft', 'disabled', 'broken'])->update(['status' => 'opening', 'updated_at' => now()]) !== 1) {
            throw new CounterRejected(CounterRejected::CONFLICT, '这条规则已经启用，或者正在启用，请刷新看一下');
        }
        try {
            [, $fields] = $this->book->load($conn, [$id => (int) $r->version]);
            foreach ($fields as $f) {
                // 先锁上，再读现在的数：读过以后别处来的改动就进不来了
                $db->table(CounterTables::FIELDS)->where('id', $f->id)->update(['controlled' => 1]);
                $this->open($companyId, $conn, $f, $userId, $given);
            }
        } catch (\Throwable $e) {
            $db->table(CounterTables::RULES)->where('id', $id)->update(['status' => $r->status, 'updated_at' => now()]);
            $this->letGo($companyId, $conn);
            throw $e;
        }
        $db->table(CounterTables::RULES)->where('id', $id)->update(['status' => 'enabled', 'updated_by' => $userId, 'updated_at' => now()]);
    }

    public function disable(string $conn, int $id, int $userId = 0): void
    {
        DB::connection($conn)->table(CounterTables::RULES)->where('id', $id)->update(['status' => 'disabled', 'updated_by' => $userId, 'updated_at' => now()]);
    }

    /** 没有一笔流水的规则才能删 */
    public function delete(int $companyId, string $conn, int $id): void
    {
        DB::connection($conn)->transaction(function () use ($companyId, $conn, $id): void {
            $db = DB::connection($conn);
            $r = $db->table(CounterTables::RULES)->where('id', $id)->lockForUpdate()->first();
            if ($r === null) {
                return;
            }
            if (in_array($r->status, ['enabled', 'opening'], true)) {
                throw new \InvalidArgumentException('请先停用，再删除');
            }
            if ($db->table(CounterTables::LEDGER)->where('rule_id', $id)->exists()) {
                throw new \InvalidArgumentException('这条规则已经有流水，不能删除，只能停用');
            }
            $db->table(CounterTables::VERSIONS)->where('rule_id', $id)->delete();
            $db->table(CounterTables::RULES)->where('id', $id)->delete();
            $this->letGo($companyId, $conn);
        });
    }

    /** 再没有启用过的规则管着的数，还给人手工改 */
    public function letGo(int $companyId, string $conn): void
    {
        $db = DB::connection($conn);
        $used = [];
        foreach ($db->table(CounterTables::VERSIONS.' as v')->join(CounterTables::RULES.' as r', 'r.id', '=', 'v.rule_id')->where('r.status', '!=', 'draft')->pluck('v.config') as $c) {
            foreach ((array) (json_decode((string) $c, true)['lines'] ?? []) as $l) {
                $used[(int) $l['field_id']] = true;
            }
        }
        foreach ($db->table(CounterTables::FIELDS)->where('controlled', 1)->whereNotIn('id', array_keys($used))->get() as $f) {
            $this->book->unmark($companyId, $f);   // 先去记号再放手：去不掉就报错，规则也不会真的删掉
            $db->table(CounterTables::FIELDS)->where('id', $f->id)->update(['controlled' => 0]);
        }
    }

    /** 给一张被改的表里的记录定起点。$given 里有的按给的；没给的按表里现在的数，账一直在管着的不动 */
    private function open(int $companyId, string $conn, object $f, int $userId, ?array $given): void
    {
        $now = $this->shown($companyId, $f);
        foreach (array_chunk($now, 500, true) as $part) {
            $want = [];
            foreach ($part as $rec => $v) {
                $k = $f->id.':'.$rec;
                $want[$k] = isset($given[$k]) ? [$given[$k], true] : [Dec::parse($v) ?? '0', (int) $f->controlled !== 1];
            }
            $this->start($companyId, $conn, $want, $userId);
        }
    }

    /**
     * @param  array<string, array{0: string, 1: bool}>  $want  「数:记录」=> [起点, 已经有账的也改成它]
     */
    private function start(int $companyId, string $conn, array $want, int $userId): void
    {
        $ids = $this->book->balanceIds($conn, array_map('strval', array_keys($want)));
        asort($ids);
        $changed = DB::connection($conn)->transaction(static function () use ($conn, $ids, $want, $userId): array {
            $db = DB::connection($conn);
            $op = bin2hex(random_bytes(12));
            $changed = [];
            foreach ($ids as $k => $id) {
                [$to, $force] = $want[$k];
                $b = $db->table(CounterTables::BALANCES)->where('id', $id)->lockForUpdate()->first();
                if ((int) $b->seq > 0 && ! $force) {
                    continue;
                }
                $changed[$id] = self::put($db, $b, $to, 'opening', $op, $userId, '');
            }

            return $changed;
        }, 3);
        $this->book->show($companyId, $conn, $changed);
    }

    /** 直接把余额定成某个数，记一条流水（起点、校正）；余额行已经锁着 */
    private static function put(\Illuminate\Database\Connection $db, object $b, string $to, string $reason, string $op, int $userId, string $note): array
    {
        $seq = (int) $b->seq + 1;
        $db->table(CounterTables::LEDGER)->insert(['balance_id' => $b->id, 'seq' => $seq, 'delta' => Dec::sub($to, (string) $b->value), 'after_value' => $to, 'reason' => $reason, 'op_id' => $op,
            'actor_id' => max(0, $userId), 'note' => mb_substr($note, 0, 500), 'created_ts' => time()]);
        $db->table(CounterTables::BALANCES)->where('id', $b->id)->update(['value' => $to, 'seq' => $seq, 'stale' => 1, 'updated_at' => now()]);

        return ['field' => (int) $b->field_id, 'record' => (string) $b->record_id, 'value' => $to, 'seq' => $seq];
    }

    /** 商店示例数据这类直接写进来的记录：里面填的数当起点 @param array<string, mixed> $root */
    public function opened(int $companyId, string $conn, int $systemId, int $columnId, string $recordId, array $root, int $userId): void
    {
        $want = [];
        foreach (CounterBook::mode($companyId) === 'off' ? [] : CounterGuard::controlled($conn, $systemId, $columnId) as $f) {
            $want[$f->id.':'.strtolower($recordId)] = [Dec::parse($root[$f->code] ?? $root[$f->field] ?? null) ?? '0', true];
        }
        $want === [] || $this->start($companyId, $conn, $want, $userId);
    }

    /** 盘点对不上：填原因改成实际的数。$seq = 他看到余额时的流水号，之后又变过就不改，免得把刚发生的领用盖掉 */
    public function correct(int $companyId, string $conn, int $balanceId, string $actual, string $reason, int $seq, int $userId): void
    {
        $db = DB::connection($conn);
        $changed = $db->transaction(static function () use ($db, $balanceId, $actual, $reason, $seq, $userId): array {
            $b = $db->table(CounterTables::BALANCES)->where('id', $balanceId)->lockForUpdate()->first();
            if ($b === null) {
                throw new \InvalidArgumentException('找不到这个数，请刷新再试');
            }
            if ((int) $b->seq !== $seq) {
                throw new CounterRejected(CounterRejected::CONFLICT, '你打开以后这个数又变过，请刷新看一下最新的数，再决定改成多少');
            }
            $f = $db->table(CounterTables::FIELDS)->where('id', $b->field_id)->first();
            if (Dec::decimals($actual) > (int) $f->decimals) {
                throw new \InvalidArgumentException((int) $f->decimals === 0 ? '只能填整数' : "最多 {$f->decimals} 位小数");
            }
            // 有单子正占着的，改完也得够它们用，不然落账以后就成负数了
            if ($f->on_exceed === 'block' && (($f->min_value !== null && Dec::cmp(Dec::sub($actual, (string) $b->hold_out), (string) $f->min_value) < 0)
                || ($f->max_value !== null && Dec::cmp(Dec::add($actual, (string) $b->hold_in), (string) $f->max_value) > 0))) {
                throw new \InvalidArgumentException('超出了这个数允许的范围'.(Dec::zero((string) $b->hold_out) && Dec::zero((string) $b->hold_in) ? '' : '（有单子正占着一部分）').'，没有修改');
            }

            return [(int) $b->id => self::put($db, $b, $actual, 'correct', bin2hex(random_bytes(12)), $userId, $reason)];
        }, 3);
        $this->book->show($companyId, $conn, $changed);
    }

    /** 表单上现在显示的数 @return array<string, mixed> 记录 => 值 */
    public function shown(int $companyId, object $f): array
    {
        $cur = (new Manager($this->connections->buildMongoDsn()))->executeQuery($this->connections->tenantMysqlDatabaseName($companyId).'.'.$this->names->mongoFormInstances((int) $f->system_id),
            new Query(['system_id' => (int) $f->system_id, 'column_id' => (int) $f->column_id, 'status' => ['$ne' => 'deleted']], ['projection' => ['root_values.'.$f->code => 1]]));
        $out = [];
        foreach ($cur as $d) {
            $out[(string) $d->_id] = ((array) ($d->root_values ?? []))[$f->code] ?? null;
        }

        return $out;
    }
}
