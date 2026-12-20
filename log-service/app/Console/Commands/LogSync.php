<?php

namespace App\Console\Commands;

use App\Sync\SourceRegistry;
use App\Sync\Syncer;
use Illuminate\Console\Command;
use Throwable;

/**
 * LG4：每分钟按游标把白名单源表增量汇聚进 audit_logs / event_index（schedule 每分钟拉起；见 routes/console.php）。
 *   php artisan log:sync                 跑一轮
 *   php artisan log:sync --only=billing.audit_logs --budget=20
 *   php artisan log:sync --list          只列出能汇聚的表和跳过的原因（不写任何东西）
 */
class LogSync extends Command
{
    protected $signature = 'log:sync {--only=* : 只跑这些来源 key（ops/sync-sources.json 的 key）} {--budget= : 本轮最多跑几秒} {--list : 只列出来源}';

    protected $description = '日志中心：把各服务的审计表和业务事件表增量汇聚进来（只读账号、游标增量、幂等）';

    public function handle(Syncer $syncer): int
    {
        if (! config('logsync.enabled', true)) {
            $this->line('log:sync disabled (LOG_SYNC_ENABLED=false)');

            return self::SUCCESS;
        }
        $conn = (string) config('logsync.connection', 'log_reader');
        if (config("database.connections.{$conn}.driver") === 'mysql' && (string) config("database.connections.{$conn}.password") === '') {
            $this->line('log:sync skipped: reader account not configured (LOG_READER_DB_PASSWORD empty)');

            return self::SUCCESS;
        }
        $only = $this->option('only') ?: null;
        try {
            if ($this->option('list')) {
                [$defs, $skipped] = SourceRegistry::resolve(Syncer::reader(), $only);
                foreach ($defs as $d) {
                    $this->line(sprintf('ok    %-60s %s cols=%d', $d->cursorKey, $d->source, count($d->columns)));
                }
                foreach ($skipped as $s) {
                    $this->line(sprintf('skip  %-60s %s', $s['key'], $s['reason']));
                }

                return self::SUCCESS;
            }
            $r = $syncer->run($only, $this->option('budget') !== null ? (int) $this->option('budget') : null);
        } catch (Throwable $e) {
            // 连不上只读账号等：只报类名（消息里可能有库名、账号名）
            $this->error('log:sync failed: '.(new \ReflectionClass($e))->getShortName());

            return self::FAILURE;
        }
        $this->line(sprintf('log:sync sources=%d rows=%d accepted=%d duplicates=%d rejected=%d errors=%d deferred=%d skipped=%d',
            $r['sources'], $r['rows'], $r['accepted'], $r['duplicates'], $r['rejected'], $r['errors'], $r['deferred'], count($r['skipped'])));

        return $r['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
