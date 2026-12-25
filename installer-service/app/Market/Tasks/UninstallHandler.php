<?php

namespace App\Market\Tasks;

use App\Market\Support\AutoUninstall;
use App\Market\Support\ClosedForms;
use App\Market\Support\GoneSystems;
use App\Market\Support\Operator;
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
 * 没带操作人的（退款、撤销授权）见 AutoUninstall：有客户的数据或自己搭的内容、或企业没有能用的超级管理员时一样都不删，任务记 FAILED，error = HAS_DATA / HAS_BUILT / COUNT_FAILED / NO_OPERATOR / STATUS_UNKNOWN / REOPEN_FAILED / CLOSE_FAILED。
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
        $mode = (string) $p['uninstall_mode'];
        $inst = $this->installations->forCompany((int) $p['installation_id'], $company);
        $undoing = \App\Market\Support\GoneSystems::undoing($company, $this->installations->journal($inst)); // jdy2-close: undo scope
        $op = (int) ($p['operator_id'] ?? 0);
        $fields = ['license_id' => $inst->license_id !== null ? (int) $inst->license_id : null, 'installation_id' => (string) $inst->id];
        if ($inst->status === 'UNINSTALLED') {
            return $this->done($ctx, 'SUCCEEDED', ['outcome' => 'succeeded', 'installation_id' => (string) $inst->id, 'already' => true]);
        }
        $auto = $op <= 0 && $mode !== 'keep'; // 退款、撤销授权：系统自己发起的，没有人点
        if ($auto && $inst->sandbox) {
            $op = Operator::id((int) $inst->created_by);
        } elseif ($auto) {
            // 上一次中途断了、填写权限还没放回去的，先放回去，再从头数
            $bad = array_filter(app(ClosedForms::class)->reopen($company, (int) $inst->id), static fn ($x) => ! str_contains($x, ClosedForms::NOBODY)); // 原来能填的人都冻结了的，本来就收着，不耽误卸
            if ($bad !== []) {
                return $this->stopped($ctx, $inst, 'REOPEN_FAILED', implode('；', $bad).'。先不卸载');
            }
            if (($why = $this->guarded($ctx, $company, $inst)) !== null) {
                return $why;
            }
            try {
                $op = AutoUninstall::operator($this->tenants->db($company), $company, (int) $inst->created_by);
            } catch (\Throwable $e) {
                $ctx->log('查超级管理员时出错：'.mb_substr($e->getMessage(), 0, 300), 'warn', 'auto');

                return $this->stopped($ctx, $inst, 'STATUS_UNKNOWN', AutoUninstall::STATUS_UNKNOWN.'。一样东西都没删');
            }
            if ($op <= 0) {
                return $this->stopped($ctx, $inst, 'NO_OPERATOR', AutoUninstall::NO_OPERATOR.'。一样东西都没删');
            }
            $ctx->log('系统因「'.((string) ($p['reason'] ?? '') ?: '授权收回').'」自动卸载，不是企业的人点的。删除时借用企业超级管理员（用户 '.$op.'）的权限', 'info', 'auto');
        }
        $pc = new PortContext($company, $op, (int) $ctx->task->id, (int) $inst->id, (bool) $inst->sandbox);
        $data = ['mode' => $mode, 'system_ids' => (int) $inst->system_id > 0 ? [(int) $inst->system_id] : [], 'target_kind' => $inst->target_kind, 'incomplete' => []];
        if ($auto) {
            $data['by'] = 'SYSTEM'; // 谁卸的：系统。带上原因，页面和对账都看得到
            $data['reason'] = (string) ($p['reason'] ?? '');
        }

        if (str_starts_with($mode, 'export')) {
            $ctx->progress(10, '导出数据');
            $ex = $this->step($ctx, 'export', fn () => app(DataExporter::class)->export($inst, $pc, (int) $ctx->task->id,
                fn (int $i, int $n) => $ctx->progress(10 + (int) (40 * $i / max(1, $n)), '导出表单 '.$i.'/'.$n)));
            $data['export'] = ['task_id' => (string) $ctx->task->id, 'file_name' => $ex['file_name'], 'rows' => $ex['rows'], 'size' => $ex['size'], 'expires_at' => $ex['expires_at']];
        }

        if ($auto && ! $inst->sandbox && ($why = $this->guarded($ctx, $company, $inst)) !== null) {
            return $why; // 导出要花时间，动手前再查一次
        }

        if ($mode === 'keep') {
            // 解除管理：先把 license_enforce 停掉的对象还原，再清登记；对象全部留给企业
            $this->restoreSuspended($ctx, $inst, $pc);
            if ((bool) ($p['as_new_copy'] ?? false) || $inst->mode === 'MANAGED') {
                $data['converted_to_copy'] = $inst->mode === 'MANAGED';
            }
        } else {
            $ctx->progress(60, '删除安装出来的对象');
            $inst->journal_json = json_encode(GoneSystems::trim($company, $this->installations->journal($inst)), JSON_UNESCAPED_UNICODE); // jdy2-close: gone system
            $rb = $this->step($ctx, 'delete', fn () => $this->undo($ctx, $company, $inst, $pc, $op, $auto && ! $inst->sandbox));
            if (isset($rb['stop'])) {
                return $rb['stop'];
            }
            $this->installations->residuals((int) $inst->id, (int) $ctx->task->id, $company, $rb['incomplete_entries']);
            $data['incomplete'] = $rb['incomplete'];
            ($rb['closed_left'] ?? []) !== [] && $data['closed_left'] = $rb['closed_left'];
            $data['deleted'] = count($rb['done']);
        }
        $this->installations->update((int) $inst->id, ['status' => 'UNINSTALLED', 'uninstalled_at' => now(), 'mode' => $mode === 'keep' ? 'COPY' : $inst->mode]);
        DB::table('ins_snapshots')->where('installation_id', $inst->id)->whereNull('used_at')->update(['used_at' => now()]);
        $ctx->log('卸载完成（'.$mode.'）'.($data['incomplete'] === [] ? '' : '，'.count($data['incomplete']).' 项删不掉，已进残留清理队列'), $data['incomplete'] === [] ? 'info' : 'warn', 'done');

        return $this->done($ctx, 'SUCCEEDED', ['outcome' => $data['incomplete'] === [] ? 'succeeded' : 'partial', 'installation_id' => (string) $inst->id] + $data,
            'installation.uninstalled', $fields, $data);
    }

    /** 有客户的数据、有客户自己搭的内容、或者数不清，就停下。null = 查过了，没有 */
    private function guarded(TaskContext $ctx, int $company, object $inst): ?array
    {
        try {
            $held = $this->held($company, $inst);
        } catch (\Throwable $e) {
            $ctx->log('数客户的东西时出错：'.mb_substr($e->getMessage(), 0, 300), 'warn', 'auto');

            return $this->stopped($ctx, $inst, 'COUNT_FAILED', AutoUninstall::COUNT_FAILED.'，没有卸载，一样东西都没删');
        }

        return $held === null ? null : $this->stopped($ctx, $inst, $held[0], $held[1].'，没有卸载，一样东西都没删', $held[2]);
    }

    private function held(int $company, object $inst, bool $after = false): ?array
    {
        return AutoUninstall::held($this->tenants->db($company), $this->tenants->names(), GoneSystems::trim($company, $this->installations->journal($inst)),
            fn (int $sys) => $this->ports->links(new PortContext($company, (int) $inst->created_by, 0, (int) $inst->id), $sys), $after);
    }

    /**
     * 按补偿日志逆序撤。系统自己发起的分两段：先收回填写权限（只剩借用的超级管理员）再查一次，有就停下、一样都没删；
     * 没有就撤流程、消息这些，再查一次有没有客户的东西，还是没有才删栏目和系统；这中间冒出来的，栏目和系统都留下，进残留队列。
     */
    private function undo(TaskContext $ctx, int $company, object $inst, PortContext $pc, int $op, bool $auto): array
    {
        $journal = $this->installations->journal($inst);
        $w = UndoScope::limit($this->writers->make($company, $op), $journal);
        $pi = new PackageInstaller($this->ports->registry($pc), $this->ports->assets($pc));
        $log = fn (string $msg, string $o) => $ctx->log($msg, 'info', mb_substr($o, 0, 40));
        if (! $auto) {
            return $pi->rollback($journal, $w, $log);
        }
        $base = static fn ($e): bool => ! isset($e['adapter']) && in_array($e['op'] ?? '', ['app_created', 'column_created'], true);
        $forms = app(ClosedForms::class);
        $reopen = function () use ($forms, $company, $inst, $ctx): array { // 没放成的已经记着，每分钟接着放
            $bad = $forms->reopen($company, (int) $inst->id);
            array_map(static fn ($x) => $ctx->log($x, 'warn', 'auto'), $bad);

            return $bad;
        };
        try {
            $n = $forms->close($w, $journal, $company, (int) $inst->id, (int) $ctx->task->id, $op);
        } catch (\Throwable $e) {
            $ctx->log('收回填写权限没成功：'.mb_substr($e->getMessage(), 0, 300), 'warn', 'auto');

            return ['stop' => $this->stopped($ctx, $inst, 'CLOSE_FAILED', '收回填写权限没成功，没有卸载，一样东西都没删')];
        }
        $n > 0 && $ctx->log('先收回 '.$n.' 张表单的填写权限，再删', 'info', 'auto');
        if (($stop = $this->guarded($ctx, $company, $inst)) !== null) { // 收回之前那一刻填进来的
            $reopen();

            return ['stop' => $stop];
        }
        $a = $pi->rollback(array_values(array_filter($journal, static fn ($e) => ! $base($e))), $w, $log);
        $rest = array_values(array_filter($journal, $base));
        try {
            $held = $this->held($company, $inst, true);
            $why = $held === null ? null : $held[1].'，未删除，请企业确认后手工处理';
        } catch (\Throwable $e) {
            $why = AutoUninstall::COUNT_FAILED.'，未删除：'.mb_substr($e->getMessage(), 0, 200);
        }
        $b = $why === null ? $pi->rollback($rest, $w, $log) : ['done' => [], 'incomplete' => array_map(static fn ($e) => 'kit:'.$e['op'].'：'.$why, $rest),
            'incomplete_entries' => array_map(static fn ($e) => ['label' => 'kit:'.$e['op'], 'message' => $why, 'entry' => $e], array_reverse($rest))];
        $out = ['done' => [...$a['done'], ...$b['done']], 'incomplete' => [...$a['incomplete'], ...$b['incomplete']], 'incomplete_entries' => [...$a['incomplete_entries'], ...$b['incomplete_entries']]];

        return ['ok' => $out['incomplete'] === [], 'closed_left' => $reopen()] + $out; // 没删掉的表单放回原来的范围；删掉的不用放
    }

    /** 任务中途断了（程序被杀、出异常）：先把收回的填写权限放回去，别把员工关在外面 */
    public function recover(TaskContext $ctx): array
    {
        $p = (array) $ctx->task->payload;
        try {
            foreach (app(ClosedForms::class)->reopen((int) ($p['company_id'] ?? 0), (int) ($p['installation_id'] ?? 0)) as $x) {
                $ctx->log($x, 'warn', 'auto');
            }
        } catch (\Throwable $e) {
            report($e); // 记录还在，installer:market-events 每分钟接着放
        }

        return parent::recover($ctx);
    }

    /** 还没动手就停下：安装记录不变。不发「安装失败」事件，免得商城把它当成装坏了 */
    private function stopped(TaskContext $ctx, object $inst, string $code, string $msg, array $more = []): array
    {
        $ctx->log('系统自动卸载停下了：'.$msg, 'warn', 'auto');

        return $this->done($ctx, 'FAILED', ['error' => $code, 'message' => $msg, 'outcome' => 'failed', 'installation_id' => (string) $inst->id, 'by' => 'SYSTEM'] + $more);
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
