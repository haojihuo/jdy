<?php

namespace App\Market\Tasks;

use App\Market\Support\UndoScope;
use App\Market\Support\Operator;
use App\Market\Ports\PortContext;
use App\Market\Services\Lifecycle;
use App\Market\Services\ReviewSandbox;
use App\Tasks\TaskContext;
use Jdy2\TenantKit\Portable\PackageInstaller;

/**
 * smoke_install（review 通道）：审核沙箱里装草稿包（不验签、sandbox 选项：消息不启用、数据流不开定时、AI 只连平台模型）→
 *   G5 回环（再导出逐对象比哈希）→ G6 冒烟（部分实现，见 ReviewSandbox::smoke）→ 按补偿日志撤掉 → 自建的沙箱销毁。
 * payload {package_sha256, sandbox_company_id?（登记在册的沙箱企业）| origin_company_id?, target?, keep_sandbox?, review_id?}。
 * 模板类 / AI 工具包没有独立系统可回环：G5 记 skipped（模板挂到已有表单，需要人审在沙箱里看）。
 * 事件 smoke.done，data {passed, package_sha256, sandbox_company_id, g5{status, compared, diffs}, g6{status, failed}, install_status}。
 */
final class SmokeInstallHandler extends MarketHandler
{
    public function writeCompanyId(array $payload): int
    {
        return max(0, (int) ($payload['sandbox_company_id'] ?? 0));
    }

    public function validate(array $payload): array
    {
        $this->requireSha($payload);

        return $payload;
    }

    public function handle(TaskContext $ctx): array
    {
        $this->guardOrigin($ctx);
        $p = (array) $ctx->task->payload;
        $sb = app(ReviewSandbox::class);
        $life = app(Lifecycle::class);
        [$company, $created] = $this->step($ctx, 'sandbox', fn () => $sb->acquire($p, (int) $ctx->task->id));
        $this->setExt($ctx, ['child_key' => 'sandbox:'.$company.($created ? ':auto' : '')]);
        $pkg = $this->repo->read((string) $p['package_sha256'], false)['package'];
        $system = in_array($pkg->kind(), ['system', 'template.form'], true);
        $g5 = ['status' => 'skipped', 'compared' => 0, 'diffs' => []];
        $g6 = ['status' => 'skipped', 'checks' => [], 'failed' => 0];
        $installStatus = 'skipped';
        $cleanup = ['ok' => true, 'incomplete' => []];
        $instId = null;
        try {
            if ($system || ! empty($p['target'])) {
                $ctx->progress(20, '装进审核沙箱 #'.$company);
                $res = $this->installer->install($ctx, ['company_id' => $company, 'operator_id' => 0, 'package_sha256' => (string) $p['package_sha256'], 'mode' => 'COPY',
                    'sandbox' => true, 'require_signed' => false, 'target' => (array) ($p['target'] ?? []), 'bindings' => $sb->roleBindings($pkg, $company)]);
                $installStatus = $res['status'];
                foreach (array_slice((array) ($res['errors'] ?? []), 0, 5) as $e) {
                    // 冒烟装不上时把原因写进任务日志（审核员 / 伙伴看得到为什么「试装未通过」）
                    $ctx->log('试装出错：'.mb_substr((string) (($e['object_key'] ?? '') !== '' ? $e['object_key'].'：' : '').(string) ($e['message'] ?? ''), 0, 300), 'warn', 'install');
                }
                $instId = (int) $res['installation_id'];
                $this->setExt($ctx, ['installation_id' => $instId]);
                if ($res['status'] !== 'failed') {
                    $inst = $this->installations->find($instId);
                    $pc = new PortContext($company, 0, (int) $ctx->task->id, $instId, true);
                    if ($system) {
                        $ctx->progress(60, 'G5 回环比对');
                        $rt = $this->step($ctx, 'g5', fn () => $sb->roundTrip($pkg, $inst, $pc, $life));
                        unset($rt['package']);
                        $g5 = $rt;
                    }
                    $ctx->progress(75, 'G6 冒烟');
                    $g6 = $this->step($ctx, 'g6', fn () => $sb->smoke($inst, $life, $pkg));
                    $cleanup = $this->undo($ctx, $instId, $company, $pc);
                }
            }
        } finally {
            $destroyErr = $sb->release($company, $created, (bool) ($p['keep_sandbox'] ?? false));
        }
        $passed = $installStatus !== 'failed' && $g5['status'] !== 'fail' && $g6['status'] !== 'fail' && ($installStatus !== 'skipped' || ! $system);
        $data = ['passed' => $passed, 'package_sha256' => (string) $p['package_sha256'], 'sandbox_company_id' => $company, 'sandbox_destroyed' => $created && empty($p['keep_sandbox']) && $destroyErr === null,
            'install_status' => $installStatus, 'g5' => ['status' => $g5['status'], 'compared' => $g5['compared'], 'diffs' => array_slice($g5['diffs'], 0, 200)],
            'g6' => ['status' => $g6['status'], 'failed' => $g6['failed']], 'cleanup' => $cleanup, 'review_id' => $p['review_id'] ?? null];
        $ctx->log('冒烟'.($passed ? '通过' : '不通过').'：G5='.$g5['status'].'，G6='.$g6['status'].($destroyErr ? '；沙箱销毁失败：'.$destroyErr : ''), $passed ? 'info' : 'warn', 'done');

        return $this->done($ctx, 'SUCCEEDED', ['outcome' => 'succeeded', 'g6_checks' => $g6['checks']] + $data, 'smoke.done', [], $data);
    }

    private function undo(TaskContext $ctx, int $instId, int $company, PortContext $pc): array
    {
        $inst = $this->installations->find($instId);
        $rb = (new PackageInstaller($this->ports->registry($pc), $this->ports->assets($pc)))->rollback($this->installations->journal($inst), UndoScope::limit($this->writers->make($company, Operator::id(0)), $this->installations->journal($inst)));
        $this->installations->residuals($instId, (int) $ctx->task->id, $company, $rb['incomplete_entries']);
        $this->installations->update($instId, ['status' => 'ROLLED_BACK']);

        return ['ok' => $rb['ok'], 'incomplete' => $rb['incomplete']];
    }

    public function recover(TaskContext $ctx): array
    {
        $ext = $this->ext($ctx);
        $instId = (int) ($ext?->installation_id ?? 0);
        $journal = $ctx->task->journal();
        if ($instId > 0 && $journal !== []) {
            $inst = $this->installations->find($instId);
            $pc = new PortContext((int) $inst->company_id, 0, (int) $ctx->task->id, $instId, true);
            (new PackageInstaller($this->ports->registry($pc), $this->ports->assets($pc)))->rollback($journal, UndoScope::limit($this->writers->make((int) $inst->company_id, Operator::id(0)), $journal));
            $this->installations->update($instId, ['status' => 'ROLLED_BACK']);
        }
        if (str_ends_with((string) ($ext?->child_key ?? ''), ':auto')) {
            app(ReviewSandbox::class)->release((int) explode(':', (string) $ext->child_key)[1], true, false);
        }

        return parent::recover($ctx);
    }
}
