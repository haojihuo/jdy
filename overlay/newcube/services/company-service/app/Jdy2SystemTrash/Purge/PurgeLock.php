<?php

namespace App\Jdy2SystemTrash\Purge;

use Illuminate\Support\Facades\DB;

/** 多台机器只有一个在清：MySQL 的命名锁，连接断了自动放开。每一批之前确认锁还在自己手里。 */
final class PurgeLock
{
    private int $connection = 0;

    public function take(): bool
    {
        $r = DB::selectOne('select get_lock(?, 0) as ok, connection_id() as id', [$this->name()]);
        $this->connection = (int) $r->ok === 1 ? (int) $r->id : 0;

        return $this->connection > 0;
    }

    public function assertHeld(): void
    {
        $r = DB::selectOne('select is_used_lock(?) as holder', [$this->name()]);
        if ($this->connection === 0 || (int) $r->holder !== $this->connection) {
            throw new PurgeStop('清理锁丢了，停下', true);
        }
    }

    public function release(): void
    {
        if ($this->connection > 0) {
            DB::selectOne('select release_lock(?) as ok', [$this->name()]);
            $this->connection = 0;
        }
    }

    private function name(): string
    {
        return 'jdy2_trash_purge:'.substr(md5((string) DB::connection()->getDatabaseName()), 0, 16);
    }
}
