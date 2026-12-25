<?php

namespace App\Support\Jdy2\Sandbox;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** 登记说拆了、库却还在的沙箱：剩下哪种库、多大、最后一次写入是什么时候。只读，不看业务内容。 */
class SandboxLeftovers
{
    public function __construct(private readonly SandboxDatabases $databases) {}

    /** @return list<array{kind: string, kb: ?int, last_write: ?string}> 空 = 都没了。查询失败会抛出，不能当成「没了」 */
    public function of(string $db): array
    {
        return array_map(fn (string $kind): array => ['kind' => $kind] + ($kind === 'mysql' ? $this->mysql($db) : $this->mongo($db)), $this->databases->remaining($db));
    }

    /** @return array{kb: ?int, last_write: ?string} */
    private function mysql(string $db): array
    {
        // update_time 重启 MySQL 以后会清空，那时只剩建表时间
        $r = DB::connection((string) config('tenant.mysql_template_connection', 'mysql'))->selectOne(
            'SELECT ROUND(SUM(data_length + index_length) / 1024) AS kb, MAX(COALESCE(update_time, create_time)) AS at FROM information_schema.TABLES WHERE table_schema = ?', [$db]);

        return ['kb' => $r->kb === null ? 0 : (int) $r->kb, 'last_write' => $r->at === null ? null : (string) $r->at];
    }

    /** @return array{kb: ?int, last_write: ?string} */
    private function mongo(string $db): array
    {
        $m = $this->databases->mongo();
        $command = 'MongoDB\\Driver\\Command';
        $s = $m->executeCommand($db, new $command(['dbStats' => 1]))->toArray()[0];
        $last = null;
        foreach ($m->executeCommand($db, new $command(['listCollections' => 1, 'nameOnly' => true])) as $c) {
            // 自动编号里带着写入的时间；编号不是这种的，就没有时间
            $doc = $m->executeCommand($db, new $command(['find' => $c->name, 'sort' => ['_id' => -1], 'limit' => 1, 'projection' => ['_id' => 1]]))->toArray()[0] ?? null;
            if (is_object($doc->_id ?? null) && method_exists($doc->_id, 'getTimestamp')) {
                $last = max($last ?? 0, $doc->_id->getTimestamp());
            }
        }

        return ['kb' => (int) (($s->storageSize + $s->indexSize) / 1024), 'last_write' => $last === null ? null : Carbon::createFromTimestamp($last, config('app.timezone'))->toDateTimeString()];
    }
}
