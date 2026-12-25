<?php

namespace App\Jdy2Counter;

use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Jdy2\GuardedInstanceWrite;
use App\Jdy2Automation\RecordEvents;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Manager;

/**
 * jdy2 overlay 新增文件：占住以后没落账的单子怎么收尾。
 *
 *   正文没写进去 → 先在正文上盖「这次作废」，盖上了就再也写不进去，然后放开占住；
 *   正文写进去了，内容和计划一致 → 照计划落账，索引行、提交记录一起补；
 *   正文写进去了，内容和计划对不上（明细只写了一半）→ 标「待核对」，占住不放，通知管理员。重新保存一次就能对上。
 */
final class CounterRecovery
{
    public function __construct(private readonly CounterBook $book, private readonly TenantConnectionManager $connections, private readonly AppObjectNames $names,
        private readonly TenantMongoWriter $mongo, private readonly CounterNotifier $notifier) {}

    /** @return array{settled: int, cancelled: int, review: int, failed: int} */
    public function company(int $companyId, int $seconds, int $limit = 500): array
    {
        $n = ['settled' => 0, 'cancelled' => 0, 'review' => 0, 'failed' => 0];
        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        try {
            $list = DB::connection($conn)->table(CounterTables::DOCS)->where('state', 'pending')->where('since_ts', '<=', time() - $seconds)->orderBy('since_ts')->limit($limit)->get();
        } catch (QueryException $e) {
            if (CounterTables::missing($e)) {
                return $n;
            }
            throw $e;
        }
        foreach ($list as $doc) {
            try {
                $n[$this->one($companyId, $conn, $doc)]++;
            } catch (\Throwable $e) {
                $n['failed']++;
                Log::error('jdy2.counter.recover_failed', ['company_id' => $companyId, 'doc_id' => $doc->id, 'error' => $e->getMessage()]);
            }
        }
        // 启用到一半断了的规则：来源表单一直提交不了，退回未启用，让管理员重新启用
        DB::connection($conn)->table(CounterTables::RULES)->where('status', 'opening')->where('updated_at', '<=', now()->subSeconds(max(600, $seconds)))->update(['status' => 'disabled', 'updated_at' => now()]);
        // 账已经落了、数还没写回那条记录的（正好断在中间）：补写
        $stale = DB::connection($conn)->table(CounterTables::BALANCES)->where('stale', 1)->where('updated_at', '<=', now()->subSeconds(min(60, $seconds)))->limit($limit)->pluck('id')->all();
        $stale === [] || $this->book->show($companyId, $conn, $this->book->current($conn, $stale));

        return $n;
    }

    /** @return 'settled'|'cancelled'|'review' */
    public function one(int $companyId, string $conn, object $doc): string
    {
        $db = $this->connections->tenantMysqlDatabaseName($companyId);
        $systemId = (int) $doc->system_id;
        $coll = $this->names->mongoFormInstances($systemId);
        $id = (string) $doc->record_id;
        $op = (string) $doc->op_id;
        $bulk = new BulkWrite;
        $bulk->update(['_id' => new ObjectId($id), 'jdy2_counter_op' => ['$ne' => $op]], ['$set' => ['jdy2_counter_void' => $op]], ['multi' => false]);
        if ((new Manager($this->connections->buildMongoDsn()))->executeBulkWrite($db.'.'.$coll, $bulk)->getMatchedCount() === 1) {
            CounterOp::undo($this->book, $conn, $systemId, $id, $op);

            return 'cancelled';
        }
        $main = $this->mongo->findOneById($db, $coll, $id);
        $p = (array) json_decode((string) $doc->plan, true);
        if ($main !== null && $this->same($conn, $db, $systemId, $id, $main, $p)) {
            RecordEvents::enabledFor($companyId) && RecordEvents::createTable($conn);
            $changed = CounterOp::finish($this->book, $conn, $systemId, $id, $op, fn () => $this->index($companyId, $conn, $doc, $p));
            $this->book->show($companyId, $conn, $changed);

            return 'settled';
        }
        $note = '这张单上次保存到一半中断了，内容和已经占住的数量对不上。请打开看一下，改对后重新保存一次；不要了就删掉。';
        $ok = DB::connection($conn)->table(CounterTables::DOCS)->where('id', $doc->id)->where('state', 'pending')->where('op_id', $op)
            ->update(['state' => 'review', 'last_op' => $op, 'note' => $note, 'updated_at' => now()]);
        if ($ok === 1) {
            $this->notifier->review($companyId, ['system_id' => $systemId, 'column_id' => (int) $doc->column_id, 'record_id' => $id, 'message' => $note,
                'targets' => $this->targets($conn, array_keys((array) ($p['holds'] ?? [])))]);
        }

        return 'review';
    }

    private function same(string $conn, string $db, int $systemId, string $id, array $main, array $p): bool
    {
        $status = (string) ($main['status'] ?? '');
        if ($status !== 'submitted') {
            return (array) $p['want'] === [];
        }
        try {
            [$rules, $fields] = $this->book->load($conn, (array) $p['locks']);
            $now = CounterCalc::run($rules, $fields, $id, (array) ($main['root_values'] ?? []), $this->lines($db, $systemId, $id))['amounts'];
        } catch (CounterRejected) {
            return false;
        }
        $want = (array) $p['want'];
        ksort($want);

        return array_keys($now) === array_keys($want) && array_filter($now, static fn (string $v, string $k): bool => Dec::cmp($v, (string) $want[$k]) !== 0, ARRAY_FILTER_USE_BOTH) === [];
    }

    /**
     * 新建写到一半、由对账命令转正的单子：该计的补计，和转正在同一个事务里。
     * 现在已经不够扣了：转成草稿，内容都在，人来决定；不能不扣数就算提交成功。
     *
     * @param  array<string, mixed>  $main
     * @param  \Closure(string): void  $write  按这个状态转正
     */
    public function promote(int $companyId, string $conn, int $systemId, int $columnId, string $id, int $actorId, array $main, string $status, \Closure $write): string
    {
        $db = $this->connections->tenantMysqlDatabaseName($companyId);
        try {
            $op = CounterOp::forCreate($companyId, $conn, $systemId, $columnId, $actorId, $status, (array) ($main['root_values'] ?? []),
                CounterBook::mode($companyId) === 'off' ? [] : $this->lines($db, $systemId, $id));
            $op->create($id, static fn () => $write($status));

            return $status;
        } catch (CounterRejected $e) {
            if (in_array($e->reason, [CounterRejected::PAUSED, CounterRejected::BUSY], true)) {
                throw $e;   // 暂停中：先不动，下次再来
            }
            $this->mongo->updateById($db, $this->names->mongoFormInstances($systemId), $id, ['status' => 'draft']);
            $write('draft');

            return 'draft';
        }
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function lines(string $db, int $systemId, string $id): array
    {
        $out = [];
        foreach ($this->mongo->findLimitedSorted($db, $this->names->mongoFormInstanceLines($systemId), ['instance_id' => new ObjectId($id)], ['subform_field_id' => 1, 'line_no' => 1], max(1, (int) config('forms.instance_list_max_lines', 20000))) as $l) {
            $out[(string) ($l['subform_field_id'] ?? '')][] = (array) ($l['values'] ?? []);
        }

        return $out;
    }

    /** 索引行还差的那一下，照计划补上 */
    private function index(int $companyId, string $conn, object $doc, array $p): void
    {
        $x = (array) $p['index'];
        $set = ['updated_at' => GuardedInstanceWrite::nextUpdatedAt($conn)] + (($x['version'] ?? false) ? ['version' => DB::raw('`version` + 1')] : []) + (($x['status'] ?? null) === null ? [] : ['status' => $x['status']]);
        RecordEvents::commit($conn, $companyId, (int) $doc->system_id, (int) $doc->column_id, (string) $doc->record_id, (int) $p['actor'], (bool) ($x['event'] ?? false), ($x['event'] ?? false) ? 'recovered' : null,
            static fn () => DB::connection($conn)->table((string) $x['table'])->where('id', (int) $x['id'])->where('status', '!=', 'deleted')->update($set), (int) $doc->since_ts);
    }

    /** @return list<array{system_id: int, column_id: int, record_id: string, field_label: string}> */
    private function targets(string $conn, array $balances): array
    {
        return DB::connection($conn)->table(CounterTables::BALANCES.' as b')->join(CounterTables::FIELDS.' as f', 'f.id', '=', 'b.field_id')->whereIn('b.id', $balances)
            ->get(['f.system_id', 'f.column_id', 'b.record_id', 'f.label as field_label'])->map(static fn ($r): array => (array) $r)->all();
    }
}
