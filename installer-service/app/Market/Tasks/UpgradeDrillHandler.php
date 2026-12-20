<?php

namespace App\Market\Tasks;

use App\Market\Support\UndoScope;
use App\Market\Support\AccessMembersWriter;
use App\Market\Support\Operator;
use App\Market\Ports\PortContext;
use App\Market\Services\Lifecycle;
use App\Market\Services\ReviewSandbox;
use App\Tasks\TaskContext;
use Jdy2\TenantKit\Merge3\MigrationExecutor;
use Jdy2\TenantKit\Merge3\Upgrader;
use Jdy2\TenantKit\Portable\PackageInstaller;

/**
 * upgrade_drill（G7，版本 ≥ 2，review 通道）：上一版装进审核沙箱（二批开启时带示例数据）→ 升到新版（与企业升级同一条 Upgrader 路径，ours = 沙箱现状镜像）
 *   → 断言：升级成功、新版每个对象都在、再导出与新版包逐对象比（厂商删的字段被隐藏而不是删，属预期差异，只记不判失败）→ 撤回升级 → 撤回安装 → 销毁自建沙箱。
 * payload {previous_sha256, package_sha256, sandbox_company_id? | origin_company_id?, keep_sandbox?, review_id?}。
 * 事件 drill.done，data {passed, upgrade_status, undecided, migrations{steps, errors, patched}, diffs, sandbox_company_id}。
 */
final class UpgradeDrillHandler extends MarketHandler
{
    public function writeCompanyId(array $payload): int
    {
        return max(0, (int) ($payload['sandbox_company_id'] ?? 0));
    }

    public function validate(array $payload): array
    {
        $this->requireSha($payload);
        $this->requireSha($payload, 'previous_sha256');

        return $payload;
    }

    public function handle(TaskContext $ctx): array
    {
        $this->guardOrigin($ctx);
        $p = (array) $ctx->task->payload;
        $sb = app(ReviewSandbox::class);
        $life = app(Lifecycle::class);
        $old = $this->repo->read((string) $p['previous_sha256'], false)['package'];
        $new = $this->repo->read((string) $p['package_sha256'], false)['package'];
        [$company, $created] = $this->step($ctx, 'sandbox', fn () => $sb->acquire($p, (int) $ctx->task->id));
        $this->setExt($ctx, ['child_key' => 'sandbox:'.$company.($created ? ':auto' : '')]);
        $out = ['upgrade_status' => 'skipped', 'undecided' => [], 'migrations' => ['steps' => 0, 'errors' => [], 'patched' => 0], 'diffs' => [], 'missing' => []];
        $passed = false;
        try {
            $ctx->progress(15, '装上一版 '.($old->manifest['package']['version'] ?? ''));
            $bindings = $sb->roleBindings($new, $company) + $sb->roleBindings($old, $company);
            $res = $this->installer->install($ctx, ['company_id' => $company, 'operator_id' => 0, 'package_sha256' => (string) $p['previous_sha256'], 'mode' => 'COPY',
                'sandbox' => true, 'require_signed' => false, 'bindings' => $bindings]);
            $instId = (int) $res['installation_id'];
            $this->setExt($ctx, ['installation_id' => $instId]);
            if ($res['status'] === 'failed') {
                $out['upgrade_status'] = 'install_failed';
            } else {
                $inst = $this->installations->find($instId);
                $pc = new PortContext($company, 0, (int) $ctx->task->id, $instId, true);
                $installed = $this->installations->keys($instId);
                $prodNow = $life->prodNow($inst);
                $ours = $life->mirror($inst, $old, $pc, $prodNow);
                $upJournal = [];
                $ctx->progress(45, '升级到 '.($new->manifest['package']['version'] ?? ''));
                $up = $this->step($ctx, 'upgrade', fn () => (new Upgrader())->upgrade($old, $new, $ours, $installed, $prodNow, AccessMembersWriter::wrap($this->writers->make($company, Operator::id(0)), $company, Operator::id(0)), ['bindings' => $bindings, 'tag' => 'mk'.$instId],
                    function (string $m, string $o, array $e = []) use (&$upJournal, $ctx) {
                        $upJournal[] = $e;
                        $ctx->log($m, 'info', mb_substr($o, 0, 40));
                    }));
                $out['upgrade_status'] = $up['status'];
                $out['undecided'] = $up['undecided'];
                $out['errors'] = array_slice($up['errors'], 0, 50);
                if (in_array($up['status'], ['succeeded', 'partial'], true)) {
                    $top = $life->topUp($new, $up['installed_keys'], (int) $inst->system_id, $pc, ['bindings' => $bindings, 'sandbox' => true]);
                    $upJournal = array_merge($upJournal, $top['journal']);
                    $this->installations->saveObjects($instId, $top['installed'], $new);
                    $plan = $new->ofType('migration') === [] ? ['steps' => [], 'errors' => []] : (new MigrationExecutor())->plan($new, (string) ($old->manifest['package']['version'] ?? ''), (string) ($new->manifest['package']['version'] ?? ''));
                    $out['migrations'] = ['steps' => count($plan['steps']), 'errors' => $plan['errors'], 'patched' => 0];
                    if ($this->ports->batch2() && $plan['steps'] !== [] && $plan['errors'] === []) {
                        $mx = (new MigrationExecutor())->execute($plan['steps'], $top['installed'], $life->fieldIdsFn($company), $this->ports->migration($pc, 'drill'), $instId);
                        $out['migrations']['patched'] = $mx['patched'];
                        $out['migrations']['errors'] = $mx['errors'];
                    }
                    $ctx->progress(70, '断言：再导出与新版比对');
                    $rt = $sb->roundTrip($new, $this->installations->find($instId), $pc, $life);
                    $out['missing'] = array_values(array_filter($rt['diffs'], static fn ($d) => $d['op'] === 'missing'));
                    $out['diffs'] = array_slice($rt['diffs'], 0, 200);
                    $passed = $out['missing'] === [] && $out['migrations']['errors'] === [];
                    $out['g6'] = $sb->smoke($this->installations->find($instId), $life, $new)['status'];
                }
                // 撤回：先撤升级，再撤安装
                $ctx->progress(85, '撤回演练');
                $pi = new PackageInstaller($this->ports->registry($pc), $this->ports->assets($pc));
                $w = $this->writers->make($company, Operator::id(0));
                $rb1 = $pi->rollback($upJournal, UndoScope::limit($w, $upJournal));
                $rb2 = $pi->rollback($this->installations->journal($this->installations->find($instId)), UndoScope::limit($w, $this->installations->journal($this->installations->find($instId))));
                $this->installations->update($instId, ['status' => 'ROLLED_BACK']);
                $out['cleanup'] = ['ok' => $rb1['ok'] && $rb2['ok'], 'incomplete' => array_merge($rb1['incomplete'], $rb2['incomplete'])];
            }
        } finally {
            $destroyErr = $sb->release($company, $created, (bool) ($p['keep_sandbox'] ?? false));
        }
        $data = ['passed' => $passed, 'package_sha256' => (string) $p['package_sha256'], 'previous_sha256' => (string) $p['previous_sha256'], 'sandbox_company_id' => $company,
            'sandbox_destroyed' => $created && empty($p['keep_sandbox']) && $destroyErr === null, 'review_id' => $p['review_id'] ?? null] + $out;
        $ctx->log('升级演练'.($passed ? '通过' : '不通过').'：'.$out['upgrade_status'], $passed ? 'info' : 'warn', 'done');

        return $this->done($ctx, 'SUCCEEDED', ['outcome' => 'succeeded'] + $data, 'drill.done', [], $data);
    }

    public function recover(TaskContext $ctx): array
    {
        $ext = $this->ext($ctx);
        $instId = (int) ($ext?->installation_id ?? 0);
        if ($instId > 0 && ($inst = $this->installations->find($instId)) !== null) {
            $pc = new PortContext((int) $inst->company_id, 0, (int) $ctx->task->id, $instId, true);
            try {
                (new PackageInstaller($this->ports->registry($pc), $this->ports->assets($pc)))->rollback($this->installations->journal($inst), UndoScope::limit($this->writers->make((int) $inst->company_id, Operator::id(0)), $this->installations->journal($inst)));
            } catch (\Throwable) {
            }
            $this->installations->update($instId, ['status' => 'ROLLED_BACK']);
        }
        if (str_ends_with((string) ($ext?->child_key ?? ''), ':auto')) {
            app(ReviewSandbox::class)->release((int) explode(':', (string) $ext->child_key)[1], true, false);
        }

        return parent::recover($ctx);
    }
}
