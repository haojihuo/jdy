<?php

namespace App\Market\Tasks;

use App\Market\Ports\PortContext;
use App\Support\InstallerException;
use App\Tasks\TaskContext;
use Illuminate\Support\Facades\DB;

/**
 * license_enforce（契约 §7.2；MA Licenses::enforce）：payload {action: suspend|restore|unmanage, reason, installation_ids[], enforce_mode: off|shadow|on}。
 *   suspend  停用实例下会「自己跑」的对象：数据流定时、消息提醒、单据转换、二维码、AI 工具（表单 / 数据都不动；只读由网关闸门管）。
 *            各服务停用口返回的清单原样存 ins_suspend_log，restore 时原样传回（MG：以服务端登记为准精确还原）。
 *   restore  按 ins_suspend_log 还原，没停过的不动。
 *   unmanage 托管转副本：先 restore，再把实例改成 COPY（之后升级按副本三方合并）。
 * enforce_mode != on：只记录将要做什么（dry_run），不调用各服务（契约「只记录不执行」）。
 * 事件：enforce.done，data {action, enforce_mode, executed, objects{installation_id: {suspended, restored, failed}}}。
 */
final class LicenseEnforceHandler extends MarketHandler
{
    private const OBJECTS = ['df' => 'dataflow', 'msg' => 'message', 'dg' => 'docgen', 'qr' => 'qrcode', 'tool' => 'ai_tool'];

    public function validate(array $payload): array
    {
        $this->requireInt($payload, 'company_id');
        if (! in_array($payload['action'] ?? '', ['suspend', 'restore', 'unmanage'], true)) {
            throw new InstallerException('VALIDATION_FAILED', '不支持的动作', 422, ['errors' => ['action' => ['suspend', 'restore', 'unmanage']]]);
        }
        $payload['installation_ids'] = array_values(array_filter(array_map('intval', (array) ($payload['installation_ids'] ?? []))));

        return $payload;
    }

    public function handle(TaskContext $ctx): array
    {
        $this->guardOrigin($ctx);
        $p = (array) $ctx->task->payload;
        $company = (int) $p['company_id'];
        $action = (string) $p['action'];
        $mode = (string) ($p['enforce_mode'] ?? 'off');
        $execute = $mode === 'on';
        $report = [];
        $failed = 0;
        foreach ($p['installation_ids'] as $iid) {
            $inst = $this->installations->forCompany((int) $iid, $company);
            $pc = new PortContext($company, (int) ($p['operator_id'] ?? 0), (int) $ctx->task->id, (int) $inst->id, (bool) $inst->sandbox);
            $r = ['suspended' => 0, 'restored' => 0, 'failed' => [], 'planned' => []];
            if ($action === 'suspend') {
                $r = $this->suspend($ctx, $inst, $pc, $execute, (string) ($p['reason'] ?? 'license'));
                if ($execute && $r['failed'] === []) {
                    $this->installations->update((int) $inst->id, ['status' => 'SUSPENDED']);
                }
            } else {
                $r = $this->restore($ctx, $inst, $pc, $execute);
                if ($execute && $r['failed'] === []) {
                    $upd = $inst->status === 'SUSPENDED' ? ['status' => str_contains((string) $inst->todo_json, '"retry"') ? 'PARTIAL' : 'ACTIVE'] : [];
                    if ($action === 'unmanage') {
                        $upd['mode'] = 'COPY';
                    }
                    if ($upd !== []) {
                        $this->installations->update((int) $inst->id, $upd);
                    }
                }
            }
            $failed += count($r['failed']);
            $report[(string) $inst->id] = $r;
        }
        $ctx->log(($execute ? '已执行 ' : '仅记录（enforce_mode='.$mode.'）').$action.'：'.count($report).' 个实例'.($failed ? '，'.$failed.' 项失败' : ''), $failed ? 'warn' : 'info', 'enforce');
        $data = ['action' => $action, 'reason' => $p['reason'] ?? null, 'enforce_mode' => $mode, 'executed' => $execute, 'objects' => $report];

        return $this->done($ctx, 'SUCCEEDED', ['outcome' => $failed ? 'partial' : 'succeeded'] + $data, 'enforce.done', ['license_id' => $p['license_id'] ?? null], $data);
    }

    private function suspend(TaskContext $ctx, object $inst, PortContext $pc, bool $execute, string $reason): array
    {
        $by = [];
        foreach ($this->installations->keys((int) $inst->id) as $logical) {
            $prefix = (string) strstr($logical, ':', true);
            if (isset(self::OBJECTS[$prefix])) {
                $by[self::OBJECTS[$prefix]][] = (int) substr($logical, strlen($prefix) + 1);
            }
        }
        $out = ['suspended' => 0, 'restored' => 0, 'failed' => [], 'planned' => array_map('count', $by)];
        if (! $execute) {
            return $out;
        }
        foreach ($by as $object => $ids) {
            $already = DB::table('ins_suspend_log')->where('installation_id', $inst->id)->where('object', $object)->whereNull('restored_at')->pluck('object_id')->map(fn ($v) => (int) $v)->all();
            $ids = array_values(array_diff($ids, $already));
            if ($ids === []) {
                continue;
            }
            try {
                $res = $this->ports->enforcer($pc, $object)['suspend']($ids, (int) $inst->system_id);
                foreach ((array) ($res['suspended'] ?? $res['items'] ?? []) as $item) {
                    $item = (array) $item;
                    DB::table('ins_suspend_log')->insert(['installation_id' => $inst->id, 'company_id' => $inst->company_id, 'object' => $object,
                        'object_id' => (string) ($item['id'] ?? $item['flow_id'] ?? $item['rule_id'] ?? ''), 'action' => 'suspend', 'prev_state_json' => json_encode($item, JSON_UNESCAPED_UNICODE),
                        'reason' => mb_substr($reason, 0, 32), 'task_id' => $ctx->task->id, 'created_at' => now(), 'updated_at' => now()]);
                    $out['suspended']++;
                }
            } catch (\Throwable $e) {
                $out['failed'][] = ['object' => $object, 'message' => mb_substr($e->getMessage(), 0, 300)];
            }
        }

        return $out;
    }

    private function restore(TaskContext $ctx, object $inst, PortContext $pc, bool $execute): array
    {
        $rows = DB::table('ins_suspend_log')->where('installation_id', $inst->id)->whereNull('restored_at')->get()->groupBy('object');
        $out = ['suspended' => 0, 'restored' => 0, 'failed' => [], 'planned' => $rows->map->count()->all()];
        if (! $execute) {
            return $out;
        }
        foreach ($rows as $object => $list) {
            try {
                $this->ports->enforcer($pc, (string) $object)['resume']($list->map(fn ($r) => (array) (json_decode((string) $r->prev_state_json, true) ?: ['id' => (int) $r->object_id]))->values()->all());
                DB::table('ins_suspend_log')->whereIn('id', $list->pluck('id'))->update(['restored_at' => now(), 'updated_at' => now()]);
                $out['restored'] += $list->count();
            } catch (\Throwable $e) {
                $out['failed'][] = ['object' => $object, 'message' => mb_substr($e->getMessage(), 0, 300)];
            }
        }

        return $out;
    }
}
