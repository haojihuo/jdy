<?php

namespace App\Market\Tasks;

use App\Market\Support\UndoScope;
use App\Market\Ports\PortContext;
use App\Market\Services\DataExporter;
use App\Support\InstallerException;
use App\Tasks\TaskContext;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Portable\PackageInstaller;

/**
 * uninstall（M3 §7）。payload.uninstall_mode：
 *   keep               只解除市场管理：系统与数据都留给企业（托管转副本也走这里，as_new_copy=true）；停用记录清掉，状态 UNINSTALLED。
 *   delete_now         按累积补偿日志逆序删掉安装出来的全部对象（系统、栏目、数据流、消息…、示例数据）。
 *   export_then_delete 先导出数据（CSV + 配置快照），再删。
 *   export_keep_30d    同上，导出文件保留 MARKET_EXPORT_KEEP_DAYS（默认 30）天；退款卸载用这个（MA uninstallForRefund）。
 * 删不掉的进残留队列（ins_residuals），实例仍记 UNINSTALLED（残留由平台「残留清理」处理）。
 * 事件：installation.uninstalled，data {mode, export?: {task_id, file_name, rows, expires_at}, incomplete[]}。
 */
final class UninstallHandler extends MarketHandler
{
    public const MODES = ['keep', 'delete_now', 'export_then_delete', 'export_keep_30d'];

    public function validate(array $payload): array
    {
        $this->requireInt($payload, 'company_id');
        $this->requireInt($payload, 'installation_id');
        $m = (string) ($payload['uninstall_mode'] ?? $payload['mode'] ?? 'keep');
        if (! in_array($m, self::MODES, true)) {
            throw new InstallerException('VALIDATION_FAILED', '不支持的卸载方式', 422, ['errors' => ['uninstall_mode' => self::MODES]]);
        }
        $payload['uninstall_mode'] = $m;

        return $payload;
    }

    public function handle(TaskContext $ctx): array
    {
        $this->guardOrigin($ctx);
        $p = (array) $ctx->task->payload;
        $company = (int) $p['company_id'];
        $op = (int) ($p['operator_id'] ?? 0);
        $mode = (string) $p['uninstall_mode'];
        $inst = $this->installations->forCompany((int) $p['installation_id'], $company);
        $fields = ['license_id' => $inst->license_id !== null ? (int) $inst->license_id : null, 'installation_id' => (string) $inst->id];
        if ($inst->status === 'UNINSTALLED') {
            return $this->done($ctx, 'SUCCEEDED', ['outcome' => 'succeeded', 'installation_id' => (string) $inst->id, 'already' => true]);
        }
        $pc = new PortContext($company, $op, (int) $ctx->task->id, (int) $inst->id, (bool) $inst->sandbox);
        $data = ['mode' => $mode, 'system_ids' => (int) $inst->system_id > 0 ? [(int) $inst->system_id] : [], 'target_kind' => $inst->target_kind, 'incomplete' => []];

        if (str_starts_with($mode, 'export')) {
            $ctx->progress(10, '导出数据');
            $ex = $this->step($ctx, 'export', fn () => app(DataExporter::class)->export($inst, $pc, (int) $ctx->task->id,
                fn (int $i, int $n) => $ctx->progress(10 + (int) (40 * $i / max(1, $n)), '导出表单 '.$i.'/'.$n)));
            $data['export'] = ['task_id' => (string) $ctx->task->id, 'file_name' => $ex['file_name'], 'rows' => $ex['rows'], 'size' => $ex['size'], 'expires_at' => $ex['expires_at']];
        }

        if ($mode === 'keep') {
            // 解除管理：先把 license_enforce 停掉的对象还原，再清登记；对象全部留给企业
            $this->restoreSuspended($ctx, $inst, $pc);
            if ((bool) ($p['as_new_copy'] ?? false) || $inst->mode === 'MANAGED') {
                $data['converted_to_copy'] = $inst->mode === 'MANAGED';
            }
        } else {
            $ctx->progress(60, '删除安装出来的对象');
            $rb = $this->step($ctx, 'delete', fn () => (new PackageInstaller($this->ports->registry($pc), $this->ports->assets($pc)))->rollback($this->installations->journal($inst), UndoScope::limit($this->writers->make($company, $op), $this->installations->journal($inst)),
                fn (string $msg, string $o) => $ctx->log($msg, 'info', mb_substr($o, 0, 40))));
            $this->installations->residuals((int) $inst->id, (int) $ctx->task->id, $company, $rb['incomplete_entries']);
            $data['incomplete'] = $rb['incomplete'];
            $data['deleted'] = count($rb['done']);
        }
        $this->installations->update((int) $inst->id, ['status' => 'UNINSTALLED', 'uninstalled_at' => now(), 'mode' => $mode === 'keep' ? 'COPY' : $inst->mode]);
        DB::table('ins_snapshots')->where('installation_id', $inst->id)->whereNull('used_at')->update(['used_at' => now()]);
        $ctx->log('卸载完成（'.$mode.'）'.($data['incomplete'] === [] ? '' : '，'.count($data['incomplete']).' 项删不掉，已进残留清理队列'), $data['incomplete'] === [] ? 'info' : 'warn', 'done');

        return $this->done($ctx, 'SUCCEEDED', ['outcome' => $data['incomplete'] === [] ? 'succeeded' : 'partial', 'installation_id' => (string) $inst->id] + $data,
            'installation.uninstalled', $fields, $data);
    }

    private function restoreSuspended(TaskContext $ctx, object $inst, PortContext $pc): void
    {
        $rows = DB::table('ins_suspend_log')->where('installation_id', $inst->id)->whereNull('restored_at')->get()->groupBy('object');
        foreach ($rows as $object => $list) {
            try {
                $items = $list->map(fn ($r) => (array) (json_decode((string) $r->prev_state_json, true) ?: ['id' => (int) $r->object_id]))->values()->all();
                $this->ports->enforcer($pc, (string) $object)['resume']($items);
                DB::table('ins_suspend_log')->whereIn('id', $list->pluck('id'))->update(['restored_at' => now(), 'updated_at' => now()]);
            } catch (\Throwable $e) {
                $ctx->log('还原停用的 '.$object.' 失败：'.$e->getMessage(), 'warn', 'restore');
            }
        }
    }
}
