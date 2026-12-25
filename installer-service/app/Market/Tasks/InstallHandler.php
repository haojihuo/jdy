<?php

namespace App\Market\Tasks;

use App\Market\Support\UndoScope;
use App\Market\Support\UsageCheck;
use App\Market\Ports\PortContext;
use App\Support\InstallerException;
use App\Tasks\TaskContext;
use Jdy2\TenantKit\Portable\PackageInstaller;

/**
 * install（market 通道；试装 / 审核沙箱走 review 通道，见 MarketTasks）：新系统 / 装进已有系统 / 挂到已有表单 / AI 工具库。
 * payload：company_id, package_sha256, version_id, license_id, mode, target, bindings, field_map, option_overrides, name, operator_id, sandbox?
 *   MS2 试装：lane=review / demo / readonly / trial_no → 按 sandbox 安装（建任务时换算，见 MarketTasks），实例记 demo/readonly，之后只许卸载。
 * 安装令牌在建任务时已核（ins_task_ext.token_json）；sandbox 安装不需要令牌，但只能装进登记在册的沙箱企业，且装完对象一律停用外发（kit sandbox 选项）。
 * 事件：installation.created → succeeded / partial / failed / rolled_back / rollback_incomplete，data 带 system_ids、tool_ids、version_id、target_kind、todo。
 */
final class InstallHandler extends MarketHandler implements ChecksUsage
{
    /** 建任务时的快查；真正算数的那次在 InstallService::install()（拿着企业锁） */
    public function checkUsage(array $payload): void
    {
        $pkg = $this->repo->inspect((string) $payload['package_sha256'])['package'];
        if ($pkg->kind() === 'bundle') {
            return;
        }
        $t = (array) ($payload['target'] ?? []);
        $tk = $this->installer->targetKind($pkg->kind(), (string) ($t['kind'] ?? ''));
        $usage = app(UsageCheck::class);
        $usage->guard((int) $payload['company_id'], $usage->demand($pkg, $tk), in_array($tk, ['into_system', 'onto_form'], true) ? (int) ($t['system_id'] ?? 0) : 0);
    }

    public function validate(array $payload): array
    {
        $this->requireInt($payload, 'company_id');
        $this->requireSha($payload);
        $payload['target'] = (array) ($payload['target'] ?? []);
        $payload['bindings'] = (array) ($payload['bindings'] ?? []);

        return $payload;
    }

    public function handle(TaskContext $ctx): array
    {
        $this->guardOrigin($ctx);
        $p = (array) $ctx->task->payload;
        $company = (int) $p['company_id'];
        $sandbox = (bool) ($p['sandbox'] ?? false);
        $spec = $p + ['operator_id' => (int) ($p['operator_id'] ?? 0), 'require_signed' => ! ($sandbox && ! empty($p['allow_unsigned']))];
        $fields = ['license_id' => $p['license_id'] ?? null];
        try {
            if (! $sandbox || ! empty($p['trial_no'])) { // 审核、冒烟用的沙箱安装不管召回
                $this->market->assertNotRecalled([$p['version_id'] ?? null]);
            }
            $res = $this->step($ctx, 'install', fn () => $this->installer->install($ctx, $spec, $this->ext($ctx)?->installation_id ? (int) $this->ext($ctx)->installation_id : null));
        } catch (InstallerException $e) {
            $ctx->log('安装前检查没通过：'.$e->getMessage(), 'error', 'precheck');

            return $this->done($ctx, 'FAILED', ['error' => $e->errorCode, 'message' => $e->getMessage(), 'data' => $e->data, 'outcome' => 'failed'],
                'installation.failed', $fields, ['error' => $e->getMessage(), 'code' => $e->errorCode]);
        }
        $instId = (int) $res['installation_id'];
        $this->setExt($ctx, ['installation_id' => $instId]);
        $inst = $this->installations->find($instId);
        $brief = $this->installations->brief($inst);
        $fields += ['installation_id' => (string) $instId];
        $this->market->emit('installation.created', (int) $ctx->task->id, $company, $fields, ['version_id' => $p['version_id'] ?? null, 'target_kind' => $inst->target_kind], 'ins:'.$ctx->task->id.':created');
        $data = ['version_id' => $p['version_id'] ?? null, 'version' => $inst->version, 'target_kind' => $inst->target_kind, 'system_ids' => $brief['system_ids'], 'tool_ids' => $brief['tool_ids'],
            'mode' => $inst->mode, 'sandbox' => $sandbox, 'demo' => (bool) ($p['demo'] ?? false), 'readonly' => (bool) ($p['readonly'] ?? false), 'todo' => $res['todo'], 'errors' => array_slice((array) $res['errors'], 0, 50)];
        if ($res['status'] === 'failed') {
            $clean = (bool) ($res['rollback']['ok'] ?? false);

            return $this->done($ctx, 'FAILED', ['error' => 'INSTALL_FAILED', 'outcome' => 'failed', 'installation_id' => (string) $instId, 'errors' => $res['errors'], 'rollback' => $res['rollback']],
                $clean ? 'installation.rolled_back' : 'installation.rollback_incomplete', $fields, $data + ['error' => (string) ($res['errors'][0]['message'] ?? '安装失败')]);
        }

        return $this->done($ctx, 'SUCCEEDED', ['outcome' => $res['status'], 'installation_id' => (string) $instId] + $data,
            $res['status'] === 'succeeded' ? 'installation.succeeded' : 'installation.partial', $fields, $data);
    }

    /** worker 被杀：按已落库的补偿日志回滚（安装不留半截） */
    public function recover(TaskContext $ctx): array
    {
        $p = (array) $ctx->task->payload;
        $instId = (int) ($this->ext($ctx)?->installation_id ?? 0);
        $journal = $ctx->task->journal();
        if ($journal === [] || $instId <= 0) {
            return parent::recover($ctx);
        }
        $company = (int) $p['company_id'];
        $op = (int) ($p['operator_id'] ?? 0);
        $pc = new PortContext($company, $op, (int) $ctx->task->id, $instId, (bool) ($p['sandbox'] ?? false));
        $rb = (new PackageInstaller($this->ports->registry($pc), $this->ports->assets($pc)))->rollback($journal, UndoScope::limit($this->writers->make($company, $op), $journal));
        $this->installations->residuals($instId, (int) $ctx->task->id, $company, $rb['incomplete_entries']);
        $this->installations->update($instId, ['status' => $rb['ok'] ? 'ROLLED_BACK' : 'FAILED']);
        $ctx->log('worker 中途退出，已按补偿日志回滚'.($rb['ok'] ? '' : '（不完整，已进残留队列）'), 'error', 'recover');

        return $this->done($ctx, 'FAILED', ['error' => 'WORKER_INTERRUPTED', 'outcome' => 'failed', 'installation_id' => (string) $instId],
            $rb['ok'] ? 'installation.rolled_back' : 'installation.rollback_incomplete', ['license_id' => $p['license_id'] ?? null, 'installation_id' => (string) $instId], ['error' => 'WORKER_INTERRUPTED']);
    }
}
