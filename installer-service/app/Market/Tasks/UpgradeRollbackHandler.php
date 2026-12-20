<?php

namespace App\Market\Tasks;

use App\Market\Support\UndoScope;
use App\Market\Ports\PortContext;
use App\Market\Services\Lifecycle;
use App\Support\InstallerException;
use App\Tasks\TaskContext;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Merge3\MigrationExecutor;
use Jdy2\TenantKit\Portable\PackageInstaller;

/**
 * upgrade_rollback（M3 §6.4，7 天内）：取最近一次没用过、没过期的升级前快照 →
 *   ① 数据迁移按 ins_migration_log 逆序还原（同一实例同一字段取最早的 before）；
 *   ② 按快照里的本次升级补偿日志逆序撤回（kit PackageInstaller::rollback）；
 *   ③ 实例的版本、包、对象登记还原成快照里的样子。
 * 事件：installation.upgraded（data.rolled_back=true，version_id = 回到的旧版本），market 据此把实例版本改回去。
 */
final class UpgradeRollbackHandler extends MarketHandler
{
    public function validate(array $payload): array
    {
        $this->requireInt($payload, 'company_id');
        $this->requireInt($payload, 'installation_id');

        return $payload;
    }

    public function handle(TaskContext $ctx): array
    {
        $this->guardOrigin($ctx);
        $p = (array) $ctx->task->payload;
        $company = (int) $p['company_id'];
        $op = (int) ($p['operator_id'] ?? 0);
        $inst = $this->installations->forCompany((int) $p['installation_id'], $company);
        $fields = ['license_id' => $inst->license_id !== null ? (int) $inst->license_id : null, 'installation_id' => (string) $inst->id];
        $snap = DB::table('ins_snapshots')->where('installation_id', $inst->id)->where('purpose', 'pre_upgrade')->whereNull('used_at')
            ->where('expires_at', '>', now())->orderByDesc('id')->first();
        if ($snap === null) {
            throw new InstallerException('STATE_CONFLICT', '没有可撤回的升级（超过 '.config('installer_market.upgrade_rollback_days').' 天或已撤回）', 409, ['state' => $inst->status, 'allowed' => []]);
        }
        $pc = new PortContext($company, $op, (int) $ctx->task->id, (int) $inst->id, (bool) $inst->sandbox);
        $life = app(Lifecycle::class);
        $state = json_decode((string) $snap->state_json, true) ?: [];
        $prev = (array) ($state['installation'] ?? []);

        // ① 数据迁移还原（在结构撤回前做：字段还在）
        $restored = 0;
        $rows = DB::table('ins_migration_log')->where('installation_id', $inst->id)->where('task_id', $snap->task_id)->orderBy('id')->get();
        if ($rows->isNotEmpty()) {
            $restored = $this->step($ctx, 'migration_restore', function () use ($rows, $inst, $life, $company, $pc, $ctx) {
                $sys = (int) $inst->system_id;
                $n = 0;
                $byCol = [];
                foreach ($rows as $r) {
                    $byCol[(int) $r->column_id][] = ['instance_id' => (string) $r->instance_id, 'field' => (string) $r->field, 'before' => json_decode((string) $r->before_json, true)];
                }
                $port = $this->ports->migration($pc, 'rb'.$ctx->task->id);
                $cols = $life->formColumns($inst);
                foreach ($byCol as $col => $items) {
                    // 日志里 column_id=0：按实例的每张表都试一次（字段 code 在表内唯一，对不上的实例 id 服务端会跳过）
                    foreach ($col > 0 ? [$col] : array_values($cols) as $c) {
                        $n += (new MigrationExecutor())->rollbackRows($items, $sys, (int) $c, $life->fieldIdsFn($company), $port);
                    }
                }

                return $n;
            });
        }

        // ② 撤回本次升级
        $journal = json_decode((string) $snap->journal_json, true) ?: [];
        $ctx->progress(40, '撤回升级的 '.count($journal).' 处改动');
        $rb = $this->step($ctx, 'rollback', fn () => (new PackageInstaller($this->ports->registry($pc), $this->ports->assets($pc)))->rollback($journal, UndoScope::limit($this->writers->make($company, $op), $journal),
            fn (string $msg, string $o) => $ctx->log($msg, 'info', mb_substr($o, 0, 40))));
        $this->installations->residuals((int) $inst->id, (int) $ctx->task->id, $company, $rb['incomplete_entries']);

        // ③ 实例登记还原
        $objects = array_map(static fn ($o) => array_diff_key((array) $o, ['installation_id' => 1]), (array) ($state['objects'] ?? []));
        $this->installations->replaceObjects((int) $inst->id, $objects);
        $allJournal = $this->installations->journal($inst);
        $allJournal = array_slice($allJournal, 0, max(0, count($allJournal) - count($journal)));
        $this->installations->update((int) $inst->id, ['version' => $prev['version'] ?? $snap->from_version, 'version_id' => $prev['version_id'] ?? null,
            'package_sha256' => $prev['package_sha256'] ?? $inst->package_sha256, 'status' => $rb['ok'] ? ($prev['status'] ?? 'ACTIVE') : 'PARTIAL',
            'journal_json' => json_encode($allJournal, JSON_UNESCAPED_UNICODE)]);
        DB::table('ins_snapshots')->where('id', $snap->id)->update(['used_at' => now()]);
        $data = ['rolled_back' => true, 'version_id' => isset($prev['version_id']) ? (int) $prev['version_id'] : null, 'version' => $prev['version'] ?? $snap->from_version,
            'from_version' => $snap->to_version, 'system_ids' => (int) $inst->system_id > 0 ? [(int) $inst->system_id] : [], 'target_kind' => $inst->target_kind,
            'restored_rows' => $restored, 'incomplete' => $rb['incomplete']];
        $ctx->log('已撤回到 '.$data['version'].($rb['ok'] ? '' : '（'.count($rb['incomplete']).' 项撤不掉，进残留队列）'), $rb['ok'] ? 'info' : 'error', 'done');

        return $this->done($ctx, $rb['ok'] ? 'SUCCEEDED' : 'FAILED', ['outcome' => $rb['ok'] ? 'succeeded' : 'failed', 'installation_id' => (string) $inst->id] + $data + ($rb['ok'] ? [] : ['error' => 'ROLLBACK_INCOMPLETE']),
            $rb['ok'] ? 'installation.upgraded' : 'installation.rollback_incomplete', $fields, $data);
    }
}
