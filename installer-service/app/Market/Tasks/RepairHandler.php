<?php

namespace App\Market\Tasks;

use App\Market\Support\AccessMembersWriter;
use App\Market\Ports\PortContext;
use App\Market\Services\Lifecycle;
use App\Market\Support\DeptPlaceholders;
use App\Market\Support\UsageCheck;
use App\Support\InstallerException;
use App\Tasks\TaskContext;
use Jdy2\TenantKit\Portable\InstallScope;
use Jdy2\TenantKit\Portable\PostInstaller;

/**
 * repair（「我的应用」里的修复 / 重新绑定 / 全员上线；部分成功安装的「重试」也落到这里）：
 *   - 补装：包里有、实例里没有的适配器对象（数据流、消息、单据转换、二维码、AI 工具、示例数据）；
 *   - 重新绑定：payload.bindings（role:* 与 dept:*）存到实例上，后续升级 / 补装按新绑定（已装对象里的成员不回写，见交接单已知问题）；
 *   - go_live=true：把灰度挂起的发布范围放开给全员（PostInstaller::goLive）。
 * 事件：installation.succeeded / installation.partial（data.repaired=true）。
 */
final class RepairHandler extends MarketHandler implements ChecksUsage
{
    /** 只算还没装上、这次要补的（补装只建适配器对象，不建表单和报表） */
    public function checkUsage(array $payload): void
    {
        $inst = $this->installations->forCompany((int) $payload['installation_id'], (int) $payload['company_id']);
        if ((bool) $inst->sandbox) {
            return;
        }
        $pkg = app(Lifecycle::class)->installedPackage($inst);
        $usage = app(UsageCheck::class);
        $usage->guard((int) $inst->company_id, $usage->demand($pkg, 'into_system', $this->installations->keys((int) $inst->id), ['dataflow', 'message', 'docgen', 'qrcode', 'ai_tool', 'demo']), (int) $inst->system_id);
    }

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
        $life = app(Lifecycle::class);
        $inst = $this->installations->forCompany((int) $p['installation_id'], $company);
        if (! in_array($inst->status, ['ACTIVE', 'PARTIAL'], true)) {
            throw new InstallerException('STATE_CONFLICT', '实例当前状态不能修复', 409, ['state' => $inst->status, 'allowed' => ['ACTIVE', 'PARTIAL']]);
        }
        try {
            $this->checkUsage($p);
        } catch (InstallerException $e) {
            $ctx->log('补装前检查没通过：'.$e->getMessage(), 'error', 'precheck');

            return $this->done($ctx, 'FAILED', ['error' => $e->errorCode, 'message' => $e->getMessage(), 'data' => $e->data, 'outcome' => 'failed', 'installation_id' => (string) $inst->id]);
        }
        $fields = ['license_id' => $inst->license_id !== null ? (int) $inst->license_id : null, 'installation_id' => (string) $inst->id];
        $pc = new PortContext($company, $op, (int) $ctx->task->id, (int) $inst->id, (bool) $inst->sandbox);
        $pkg = $life->installedPackage($inst);
        $installed = $this->installations->keys((int) $inst->id);
        $iam = $this->installer->iamUserId($this->tenants->db($company), $op);

        [$roles, $depts] = DeptPlaceholders::splitBindings((array) ($p['bindings'] ?? []));
        $roles = $roles + (json_decode((string) $inst->bindings_json, true) ?: []);
        $depts = $depts + (array) ($p['dept_bindings'] ?? []) + (json_decode((string) $inst->dept_bindings_json, true) ?: []);
        $this->installations->update((int) $inst->id, ['bindings_json' => json_encode($roles, JSON_UNESCAPED_UNICODE), 'dept_bindings_json' => json_encode($depts, JSON_UNESCAPED_UNICODE)]);

        $journal = $this->installations->journal($inst);
        $log = function (string $msg, string $o, array $entry = []) use ($ctx, &$journal): void {
            $journal[] = $entry;
            $ctx->saveJournal($journal);
            $ctx->log($msg, 'info', mb_substr($o, 0, 40));
        };
        $ctx->progress(20, '补装缺少的对象');
        $top = $this->step($ctx, 'top_up', fn () => $life->topUp($pkg, $installed, (int) $inst->system_id, $pc,
            ['bindings' => $roles, 'sandbox' => (bool) $inst->sandbox, 'min_schedule_minutes' => app(\App\Market\Support\PlanLimits::class)->scheduleMinutes((int) $inst->company_id), 'installer_iam_user_id' => $iam], $log));
        $installed = $top['installed'];
        $errors = $top['errors'];

        $wentLive = false;
        $pending = json_decode((string) $inst->pending_publish_json, true) ?: [];
        if (! empty($p['go_live']) && $pending !== []) {
            $ctx->progress(70, '发布范围放开给全员');
            $w = AccessMembersWriter::wrap($this->writers->make($company, $op), $company, $op);
            $scope = new InstallScope($installed, $roles, [], [], InstallScope::ID, static fn (int $a, int $c): ?int => $w->latestDefinitionId($a, $c));
            try {
                foreach ($this->step($ctx, 'go_live', fn () => (new PostInstaller())->goLive($pkg, $pending, $installed, $w, $scope)) as $e) {
                    $log('全员上线', (string) ($e['op'] ?? 'go_live'), $e);
                }
                $wentLive = true;
            } catch (\Throwable $e) {
                $errors[] = ['step' => 'go_live', 'object_key' => 'publish', 'message' => $e->getMessage()];
            }
        }

        $this->installations->saveObjects((int) $inst->id, $installed, $pkg);
        $todo = array_values(array_filter(json_decode((string) $inst->todo_json, true) ?: [], static function ($t) use ($top, $wentLive) {
            return ! (($t['kind'] ?? '') === 'retry' && in_array($t['key'] ?? '', $top['added'], true)) && ! ($wentLive && ($t['kind'] ?? '') === 'go_live');
        }));
        foreach ($errors as $e) {
            $todo[] = ['kind' => 'retry', 'key' => (string) ($e['object_key'] ?? ''), 'title' => '「'.($e['object_key'] ?? '').'」还是没装上（'.mb_substr((string) ($e['message'] ?? ''), 0, 120).'）'];
        }
        $stillMissing = count(array_filter($todo, static fn ($t) => ($t['kind'] ?? '') === 'retry'));
        $status = $stillMissing === 0 ? 'ACTIVE' : 'PARTIAL';
        $this->installations->update((int) $inst->id, ['status' => $status, 'todo_json' => json_encode($todo, JSON_UNESCAPED_UNICODE), 'journal_json' => json_encode($journal, JSON_UNESCAPED_UNICODE),
            'pending_publish_json' => $wentLive ? '[]' : $inst->pending_publish_json]);
        $brief = $this->installations->brief($this->installations->find((int) $inst->id));
        $data = ['repaired' => true, 'added' => $top['added'], 'went_live' => $wentLive, 'version_id' => $inst->version_id !== null ? (int) $inst->version_id : null,
            'system_ids' => $brief['system_ids'], 'tool_ids' => $brief['tool_ids'], 'target_kind' => $inst->target_kind, 'todo' => $todo, 'errors' => array_slice($errors, 0, 50)];

        return $this->done($ctx, 'SUCCEEDED', ['outcome' => $status === 'ACTIVE' ? 'succeeded' : 'partial', 'installation_id' => (string) $inst->id] + $data,
            $status === 'ACTIVE' ? 'installation.succeeded' : 'installation.partial', $fields, $data);
    }
}
