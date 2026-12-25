<?php

namespace App\Console\Commands;

use App\Domain\Forms\WorkflowRuntimeClient;
use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Jdy2\InstanceWriteState;
use App\Jdy2Automation\RecordEvents;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Manager;

/**
 * jdy2 overlay 新增文件（审计 Z-088）：表单实例的对账命令。
 *
 * 背景：表单数据是 Mongo（正文）+ MySQL（索引行）双写，Mongo 是单机、开不了事务。进程中途被杀
 * （php-fpm reload、超时）或下游抖动时会留下三类对不上的数据，这个命令把它们找出来并收拾：
 *
 *   1. 索引行停在 writing（建单写到一半）：
 *        Mongo 里有主单 → 把索引行改成主单的状态（单子其实已经写完，只差最后一步）；
 *        Mongo 里没有   → 删掉这条索引行和它名下的子表行（孤儿）。
 *   2. Mongo 里有主单、索引表里没有（overlay 改写入顺序之前的老写法留下的）：
 *        把主单标成 deleted（软删，数据还在，可以人工恢复）。只看最近 --window-hours 小时内建的。
 *   3. 流程表单「已提交但没有审批实例」（提交成功、启流失败）：
 *        退回草稿，让提交人能重新提交、重新启流。同样只看最近 --window-hours 小时内动过的。
 *        这一类默认只报告：栏目是后来才改成流程表单的话，之前提交的老数据本来就没有审批实例，不该被退回。
 *        确认报告里的都是启流失败的单子后，再加 --revert-unstarted 一起处理。
 *
 * 默认只报告（dry-run），加 --apply 才动数据。只处理「够旧」的（--older-than 秒，默认 600），
 * 不会碰正在进行中的请求。幂等，可反复执行，适合放进 cron（每个企业一条）。
 *
 * 用法：
 *   php artisan jdy2:forms-reconcile {companyId}                    # 预演
 *   php artisan jdy2:forms-reconcile {companyId} --apply            # 实际处理
 *   php artisan jdy2:forms-reconcile {companyId} --app=15 --apply   # 应用隔离模式下必须指定应用
 */
class Jdy2ReconcileInstances extends Command
{
    protected $signature = 'jdy2:forms-reconcile
        {companyId : 公司 ID（对应租户库 company_{id}）}
        {--app=0 : system_id。应用隔离模式（TENANT_APP_DB_ENABLED=true）下必填；关闭时不用传}
        {--older-than=600 : 只处理多少秒之前的数据，避免碰到进行中的请求}
        {--window-hours=48 : 第 2、3 类只回看最近多少小时}
        {--limit=2000 : 每一类最多处理多少条}
        {--revert-unstarted : 第 3 类（已提交却没有审批实例的流程单）也实际退回草稿；不加只报告}
        {--apply : 实际处理（默认仅预演 dry-run）}';

    protected $description = '表单实例对账：收拾写到一半的索引行、没有索引的主单、已提交却没进审批的流程单';

    public function handle(
        TenantConnectionManager $connections,
        TenantMongoWriter $mongo,
        AppObjectNames $names,
        WorkflowRuntimeClient $workflow
    ): int {
        $companyId = (int) $this->argument('companyId');
        $appId = (int) $this->option('app');
        $olderThan = max(60, (int) $this->option('older-than'));
        $windowHours = max(1, (int) $this->option('window-hours'));
        $limit = max(1, (int) $this->option('limit'));
        $apply = (bool) $this->option('apply');
        $revertUnstarted = $apply && (bool) $this->option('revert-unstarted');

        if ($companyId <= 0) {
            $this->error('companyId 必须为正整数');

            return self::FAILURE;
        }
        if (! config('tenant.enabled') || ! (bool) config('tenant.mongodb_enabled', true) || ! class_exists(Manager::class)) {
            $this->error('租户模式或 mongodb 不可用，无法对账。');

            return self::FAILURE;
        }
        if ($names->appDbEnabled() && $appId <= 0) {
            $this->error('应用隔离模式下必须用 --app 指定 system_id。');

            return self::FAILURE;
        }

        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $connections->tenantMysqlDatabaseName($companyId);
        $indexTable = $names->formInstancesIndex($appId);
        $instancesColl = $names->mongoFormInstances($appId);
        $linesColl = $names->mongoFormInstanceLines($appId);
        $before = now()->subSeconds($olderThan);
        $since = now()->subHours($windowHours);
        $mode = $apply ? '处理' : '预演';

        $connections->configureMysql($companyId);
        try {
            if (! Schema::connection($conn)->hasTable($indexTable)) {
                $this->info("索引表 {$indexTable} 不存在，没有可对账的数据。");

                return self::SUCCESS;
            }

            // ---------- 1) 写到一半的索引行 ----------
            $writing = DB::connection($conn)->table($indexTable)
                ->where('status', InstanceWriteState::WRITING)
                ->where('created_at', '<', $before)
                ->orderBy('id')
                ->limit($limit)
                ->get(['id', 'mongo_instance_id', 'system_id', 'column_id', 'created_by', 'created_at']);
            $promoted = 0;
            $removed = 0;
            foreach ($writing as $row) {
                $hex = (string) $row->mongo_instance_id;
                $doc = $this->isHex($hex) ? $mongo->findOneById($dbName, $instancesColl, $hex) : null;
                if ($doc !== null) {
                    $status = (string) ($doc['status'] ?? '');
                    $status = in_array($status, ['draft', 'submitted', 'deleted'], true) ? $status : 'draft';
                    $this->line("  [{$mode}] 索引行 #{$row->id}（{$hex}）主单已写入 → 状态改为 {$status}");
                    if ($apply) {
                        // jdy2-auto: 补成「已提交」的单子也补一条首次提交的记录，不然自动化会漏掉它
                        // jdy2-counter: 有加减规则的，同时把数量补计上；不够扣就转成草稿
                        try {
                            app(\App\Jdy2Counter\CounterRecovery::class)->promote($companyId, $conn, (int) $row->system_id, (int) $row->column_id, $hex, (int) $row->created_by, $doc, $status,
                                fn (string $as) => RecordEvents::commit($conn, $companyId, (int) $row->system_id, (int) $row->column_id, $hex, (int) $row->created_by,
                                    $as === 'submitted', 'recovered',
                                    fn () => DB::connection($conn)->table($indexTable)
                                        ->where('id', (int) $row->id)
                                        ->where('status', InstanceWriteState::WRITING)
                                        ->update(['status' => $as, 'updated_at' => now()]),
                                    \Illuminate\Support\Carbon::parse((string) $row->created_at)->getTimestamp()));
                        } catch (\App\Jdy2Counter\CounterRejected $e) {
                            $this->line("  索引行 #{$row->id}（{$hex}）先不动：".$e->getMessage());

                            continue;
                        }
                    }
                    $promoted++;

                    continue;
                }
                $this->line("  [{$mode}] 索引行 #{$row->id}（{$hex}）没有主单 → 删除索引行和子表行");
                if ($apply) {
                    if ($this->isHex($hex)) {
                        $mongo->deleteManyByFilter($dbName, $linesColl, ['instance_id' => new ObjectId($hex)]);
                    }
                    DB::connection($conn)->table($indexTable)
                        ->where('id', (int) $row->id)
                        ->where('status', InstanceWriteState::WRITING)
                        ->delete();
                }
                $removed++;
            }

            // ---------- 2) 有主单、没有索引行 ----------
            // ObjectId 的前 4 字节是创建时间（秒），按它圈出时间窗，不依赖文档里的 created_at 字段
            $lo = new ObjectId(sprintf('%08x', $since->getTimestamp()).str_repeat('0', 16));
            $hi = new ObjectId(sprintf('%08x', $before->getTimestamp()).str_repeat('0', 16));
            $docs = $mongo->findPaged(
                $dbName,
                $instancesColl,
                ['_id' => ['$gte' => $lo, '$lt' => $hi], 'status' => ['$ne' => 'deleted']],
                ['_id' => 1],
                0,
                $limit
            );
            $orphans = 0;
            foreach (array_chunk($docs, 500) as $chunk) {
                $hexes = [];
                foreach ($chunk as $doc) {
                    $hex = is_string($doc['_id'] ?? null) ? (string) $doc['_id'] : '';
                    if ($this->isHex($hex)) {
                        $hexes[] = $hex;
                    }
                }
                if ($hexes === []) {
                    continue;
                }
                $known = DB::connection($conn)->table($indexTable)
                    ->whereIn('mongo_instance_id', $hexes)
                    ->pluck('mongo_instance_id')
                    ->map(static fn ($v): string => (string) $v)
                    ->all();
                foreach (array_diff($hexes, $known) as $hex) {
                    $this->line("  [{$mode}] 主单 {$hex} 没有索引行 → 标记为 deleted（软删）");
                    if ($apply) {
                        $mongo->updateById($dbName, $instancesColl, $hex, ['status' => 'deleted', 'jdy2_reconciled' => 'orphan_no_index']);
                    }
                    $orphans++;
                }
            }

            // ---------- 3) 流程表单：已提交但没有审批实例 ----------
            $reverted = 0;
            $unknown = 0;
            foreach ($this->flowFormColumns($conn, $names, $appId) as $systemId => $columnIds) {
                $rows = DB::connection($conn)->table($indexTable)
                    ->where('system_id', $systemId)
                    ->whereIn('column_id', $columnIds)
                    ->where('status', 'submitted')
                    ->where('updated_at', '>=', $since)
                    ->where('updated_at', '<', $before)
                    ->orderBy('id')
                    ->limit($limit)
                    ->get(['id', 'mongo_instance_id']);
                foreach ($rows as $row) {
                    $hex = (string) $row->mongo_instance_id;
                    $state = $workflow->instanceState($companyId, (int) $systemId, $hex);
                    if (($state['ok'] ?? false) !== true) {
                        // 问不到审批服务就不动：宁可留着下次再对，也不把正常在审的单子退回草稿
                        $unknown++;

                        continue;
                    }
                    if (($state['status'] ?? null) !== null) {
                        continue;
                    }
                    $this->line('  ['.($revertUnstarted ? '处理' : '仅报告')."] 流程单 #{$row->id}（{$hex}）已提交但没有审批实例 → 退回草稿");
                    if ($revertUnstarted && $this->isHex($hex)) {
                        $mongo->updateById($dbName, $instancesColl, $hex, ['status' => 'draft']);
                        DB::connection($conn)->table($indexTable)
                            ->where('id', (int) $row->id)
                            ->where('status', 'submitted')
                            ->update(['status' => 'draft', 'updated_at' => now()]);
                    }
                    $reverted++;
                }
            }
        } finally {
            DB::purge($conn);
        }

        $this->info(sprintf(
            '%s完成（企业 %d）：写到一半→补状态 %d、删孤儿索引行 %d；无索引主单 %d；已提交却没有审批实例的流程单 %d（审批服务问不到、跳过 %d）。',
            $mode,
            $companyId,
            $promoted,
            $removed,
            $orphans,
            $reverted,
            $unknown
        ));
        if (! $apply && ($promoted + $removed + $orphans + $reverted) > 0) {
            $this->comment('以上只是预演；确认后加 --apply 实际处理。');
        }

        return self::SUCCESS;
    }

    /**
     * 流程表单栏目：system_id => [column_id, ...]。读栏目表的 node_type=flow_form，和提交时判断是否启流用的是同一个口径。
     *
     * @return array<int, list<int>>
     */
    private function flowFormColumns(string $conn, AppObjectNames $names, int $appId): array
    {
        $table = $names->columns($appId);
        if (! Schema::connection($conn)->hasTable($table)) {
            return [];
        }

        $out = [];
        $rows = DB::connection($conn)->table($table)->where('node_type', 'flow_form')->get(['id', 'system_app_id']);
        foreach ($rows as $row) {
            $systemId = (int) ($row->system_app_id ?? 0);
            if ($systemId > 0) {
                $out[$systemId][] = (int) $row->id;
            }
        }

        return $out;
    }

    private function isHex(string $hex): bool
    {
        return strlen($hex) === 24 && ctype_xdigit($hex);
    }
}
