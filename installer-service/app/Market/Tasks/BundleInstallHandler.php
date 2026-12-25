<?php

namespace App\Market\Tasks;

use App\Market\Support\UndoScope;
use App\Market\Support\UsageCheck;
use App\Market\Ports\PortContext;
use App\Support\InstallerException;
use App\Tasks\TaskContext;
use Jdy2\TenantKit\Portable\PackageInstaller;

/**
 * bundle_install（M3 §4.5）：父任务按 depends_on 拓扑排序，**在本任务内依次装子包**（每个子包一个独立的安装实例与补偿日志）。
 * 为什么不派生独立的子任务行：同一企业同时只能跑 1 个写任务（W1 企业锁），父任务持锁时子任务永远领不到锁。
 * 树形进度用 ins_task_steps（child:<license_id>）+ result.children。
 *
 * 部分失败（总控：「组合安装部分失败只补偿失败子项」）：
 *   - 失败的子包由 PackageInstaller 自己按它的补偿日志回滚（只撤它自己写的）；
 *   - 依赖它的子包不装（skipped），其余照装 → PARTIAL；已成功的子包不动，失败 / 跳过的子授权保持「未安装」可单独重试；
 *   - payload.atomic=true（子包强依赖、要么全有要么全无）时，必需子包失败 → 逆序回滚已成功的子包 → ROLLED_BACK。
 * children[i]：{license_id, product_code, version_id, package_sha256, mode, depends_on:[license_id], required?, target?}；
 * target 缺省用父任务的 target；模板子包可写 {"$child": <license_id>, "form": "form:hazard"} 指向同一次安装里另一个子包刚建的表单。
 */
final class BundleInstallHandler extends MarketHandler implements ChecksUsage
{
    /** 整个组合加起来放不下就一个都不装（逐个装的时候 InstallService 还会按当时的数再查） */
    public function checkUsage(array $payload): void
    {
        $usage = app(UsageCheck::class);
        $all = [];
        $systems = [];
        foreach ((array) $payload['children'] as $c) {
            $pkg = $this->repo->inspect((string) $c['package_sha256'])['package'];
            $t = (array) ($c['target'] ?? []) ?: (array) ($payload['target'] ?? []);
            $tk = isset($t['$child']) ? 'onto_form' : $this->installer->targetKind($pkg->kind(), in_array($t['kind'] ?? '', ['', 'bundle'], true) ? '' : (string) $t['kind']);
            $all[] = $usage->demand($pkg, $tk);
            if ($tk === 'into_system') {
                $systems[] = (int) ($t['system_id'] ?? 0);
            }
        }
        $usage->guard((int) $payload['company_id'], UsageCheck::sum($all), count(array_unique($systems)) === 1 ? $systems[0] : 0);
    }

    public function validate(array $payload): array
    {
        $this->requireInt($payload, 'company_id');
        $children = array_values((array) ($payload['children'] ?? []));
        if ($children === []) {
            throw new InstallerException('VALIDATION_FAILED', '组合安装没有子项', 422);
        }
        foreach ($children as $c) {
            if ((int) ($c['license_id'] ?? 0) <= 0 || ! preg_match('/^[0-9a-f]{64}$/', (string) ($c['package_sha256'] ?? ''))) {
                throw new InstallerException('VALIDATION_FAILED', '子项缺 license_id / package_sha256', 422);
            }
        }
        $payload['children'] = $this->order($children);

        return $payload;
    }

    public function handle(TaskContext $ctx): array
    {
        $this->guardOrigin($ctx);
        $p = (array) $ctx->task->payload;
        $company = (int) $p['company_id'];
        try {
            $this->checkUsage($p);
        } catch (InstallerException $e) {
            $ctx->log('安装前检查没通过：'.$e->getMessage(), 'error', 'precheck');

            return $this->done($ctx, 'FAILED', ['error' => $e->errorCode, 'message' => $e->getMessage(), 'data' => $e->data, 'outcome' => 'failed'],
                'installation.failed', ['license_id' => $p['license_id'] ?? null], ['error' => $e->getMessage(), 'code' => $e->errorCode]);
        }
        $tokens = (array) (json_decode((string) ($this->ext($ctx)?->token_json ?? ''), true)['children'] ?? []);
        $atomic = (bool) ($p['atomic'] ?? false);
        $results = [];
        $done = [];
        $failed = [];
        $n = count($p['children']);
        $prior = []; // 重试时：上一次已经装好的子项（MarketTasks::retry），只用来给后面的子项找安装目标
        foreach ((array) ($p['installed_children'] ?? []) as $lid => $iid) {
            $prior[(int) $lid] = ['installed_keys' => $this->installations->keys((int) $this->installations->forCompany((int) $iid, $company)->id)];
        }
        foreach ($p['children'] as $i => $c) {
            $lid = (int) $c['license_id'];
            $tok = $tokens[(string) $lid] ?? null;
            $required = (bool) ($c['required'] ?? true);
            $deps = array_map('intval', (array) ($c['depends_on'] ?? []));
            if (array_intersect($deps, $failed) !== []) {
                $results[$lid] = ['license_id' => $lid, 'status' => 'skipped', 'error' => '依赖的子项没装上'];
                $failed[] = $lid;
                $this->stepMark($ctx, 'child:'.$lid, 'SKIPPED', $results[$lid]);

                continue;
            }
            if ($tok !== null && ($tok['package_sha256'] !== $c['package_sha256'] || (int) $tok['company_id'] !== $company)) {
                $results[$lid] = ['license_id' => $lid, 'status' => 'failed', 'error' => '安装令牌与子项不符'];
                $failed[] = $lid;

                continue;
            }
            $ctx->progress((int) (10 + 80 * $i / max(1, $n)), '安装子项 '.($i + 1).'/'.$n.'：'.($c['product_code'] ?? $lid));
            $spec = ['company_id' => $company, 'operator_id' => (int) ($p['operator_id'] ?? 0), 'package_sha256' => (string) $c['package_sha256'],
                'version_id' => $tok['version_id'] ?? ($c['version_id'] ?? null), 'license_id' => $lid, 'mode' => $tok['mode'] ?? ($c['mode'] ?? 'COPY'),
                'target' => $this->targetOf($c, (array) ($p['target'] ?? []), $results + $prior), 'bindings' => (array) ($p['bindings'] ?? []),
                'field_map' => (array) ($c['field_map'] ?? []), 'option_overrides' => (array) ($p['option_overrides'] ?? []), 'name' => $i === 0 ? ($p['name'] ?? null) : null];
            try {
                $r = $this->step($ctx, 'child:'.$lid, function () use ($ctx, $spec): array {
                    $this->market->assertNotRecalled([$spec['version_id']]);

                    return $this->installer->install($ctx, $spec);
                });
            } catch (InstallerException $e) {
                $r = ['status' => 'failed', 'installation_id' => null, 'errors' => [['message' => $e->getMessage(), 'code' => $e->errorCode]]];
            }
            $inst = isset($r['installation_id']) && $r['installation_id'] ? $this->installations->find((int) $r['installation_id']) : null;
            $results[$lid] = ['license_id' => $lid, 'installation_id' => $inst ? (string) $inst->id : null, 'status' => $r['status'],
                'system_ids' => $inst && $inst->system_id ? [(int) $inst->system_id] : [], 'tool_ids' => $r['tool_ids'] ?? [], 'installed_keys' => $r['installed_keys'] ?? [],
                'version_id' => $spec['version_id'], 'target_kind' => $inst?->target_kind, 'error' => $r['status'] === 'failed' ? (string) ($r['errors'][0]['message'] ?? '安装失败') : null,
                'rollback_ok' => $r['status'] === 'failed' ? (bool) ($r['rollback']['ok'] ?? true) : null, 'todo' => $r['todo'] ?? []];
            if ($r['status'] === 'failed') {
                $failed[] = $lid;
                if ($atomic && $required) {
                    $ctx->log('必需子项失败，组合是原子的：逆序回滚已装好的子项', 'error', 'bundle');
                    foreach (array_reverse($done) as $okLid) {
                        $results[$okLid]['status'] = $this->undoChild($ctx, $company, (int) $results[$okLid]['installation_id'], (int) ($p['operator_id'] ?? 0)) ? 'rolled_back' : 'rollback_incomplete';
                    }
                    $done = [];
                    break;
                }
            } else {
                $done[] = $lid;
            }
        }
        foreach ($p['children'] as $c) {
            $results[(int) $c['license_id']] ??= ['license_id' => (int) $c['license_id'], 'status' => 'skipped', 'error' => '组合已回滚，未安装'];
        }
        $children = array_values(array_map(static function ($r) {
            unset($r['installed_keys']);

            return $r;
        }, $results));
        $ok = count(array_filter($children, static fn ($r) => in_array($r['status'], ['succeeded', 'partial'], true)));
        $dirty = count(array_filter($children, static fn ($r) => $r['status'] === 'rollback_incomplete' || ($r['rollback_ok'] ?? true) === false));
        $allOk = $ok === count($children) && count(array_filter($children, static fn ($r) => $r['status'] === 'partial')) === 0;
        $type = $dirty > 0 ? 'installation.rollback_incomplete' : ($allOk ? 'installation.succeeded' : ($ok > 0 ? 'installation.partial' : 'installation.rolled_back'));
        $outcome = $allOk ? 'succeeded' : ($ok > 0 ? 'partial' : 'failed');
        $ctx->log('组合安装结束：成功 '.$ok.' / '.count($children), $outcome === 'succeeded' ? 'info' : 'error', 'bundle');

        // MA 按 data.children 逐个更新子授权（Installations::onInstallerEvent）
        return $this->done($ctx, $outcome === 'failed' ? 'FAILED' : 'SUCCEEDED', ['outcome' => $outcome, 'children' => $children, 'atomic' => $atomic] + ($outcome === 'failed' ? ['error' => 'BUNDLE_FAILED'] : []),
            $type, ['license_id' => $p['license_id'] ?? null], ['children' => array_map(static fn ($r) => ['status' => $r['status'] === 'skipped' ? 'failed' : $r['status'], 'skipped' => $r['status'] === 'skipped'] + $r, $children)]);
    }

    private function undoChild(TaskContext $ctx, int $company, int $instId, int $op): bool
    {
        $inst = $this->installations->find($instId);
        if ($inst === null) {
            return true;
        }
        $pc = new PortContext($company, $op, (int) $ctx->task->id, $instId);
        $rb = (new PackageInstaller($this->ports->registry($pc), $this->ports->assets($pc)))->rollback($this->installations->journal($inst), UndoScope::limit($this->writers->make($company, $op), $this->installations->journal($inst)));
        $this->installations->residuals($instId, (int) $ctx->task->id, $company, $rb['incomplete_entries']);
        $this->installations->update($instId, ['status' => $rb['ok'] ? 'ROLLED_BACK' : 'FAILED']);

        return $rb['ok'];
    }

    /** 子包目标：显式 target 优先；{"$child": license_id, form: 业务键} 解析成前一个子包刚建的系统 / 表单 */
    private function targetOf(array $c, array $parent, array $results): array
    {
        $t = (array) ($c['target'] ?? []);
        if (isset($t['$child'])) {
            $prev = $results[(int) $t['$child']] ?? null;
            $keys = (array) ($prev['installed_keys'] ?? []);
            $sys = (int) substr((string) ($keys['sys'] ?? 'sys:0'), 4);
            $col = isset($t['form']) ? (int) preg_replace('/^[a-z]+:/', '', (string) ($keys['col:'.substr((string) $t['form'], strpos((string) $t['form'], ':') + 1)] ?? '0')) : 0;

            return ['kind' => 'onto_form', 'system_id' => $sys, 'column_id' => $col, 'enable' => (bool) ($t['enable'] ?? true)];
        }

        return $t !== [] ? $t : ($parent !== [] ? $parent : []);
    }

    /** 拓扑排序（depends_on）；环 → 422 */
    private function order(array $children): array
    {
        $by = [];
        foreach ($children as $c) {
            $by[(int) $c['license_id']] = $c;
        }
        $out = [];
        $state = [];
        $visit = function (int $id) use (&$visit, &$out, &$state, $by): void {
            if (($state[$id] ?? 0) === 2) {
                return;
            }
            if (($state[$id] ?? 0) === 1) {
                throw new InstallerException('VALIDATION_FAILED', '组合子项的依赖成环', 422);
            }
            $state[$id] = 1;
            foreach ((array) ($by[$id]['depends_on'] ?? []) as $d) {
                if (isset($by[(int) $d])) {
                    $visit((int) $d);
                }
            }
            $state[$id] = 2;
            $out[] = $by[$id];
        };
        foreach (array_keys($by) as $id) {
            $visit($id);
        }

        return $out;
    }

    private function stepMark(TaskContext $ctx, string $key, string $status, array $detail): void
    {
        \Illuminate\Support\Facades\DB::table('ins_task_steps')->updateOrInsert(['task_id' => $ctx->task->id, 'step_key' => $key],
            ['status' => $status, 'detail_json' => json_encode($detail, JSON_UNESCAPED_UNICODE), 'started_at' => now(), 'finished_at' => now()]);
    }
}
