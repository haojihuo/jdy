<?php

namespace App\Market\Tasks;

use App\Market\Support\UndoScope;
use App\Market\Support\AccessMembersWriter;
use App\Market\Ports\PortContext;
use App\Market\Services\Lifecycle;
use App\Support\InstallerException;
use App\Tasks\TaskContext;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Archive\Jdpkg;
use Jdy2\TenantKit\Merge3\MigrationExecutor;
use Jdy2\TenantKit\Merge3\ThreeWayMerger;
use Jdy2\TenantKit\Merge3\Upgrader;
use Jdy2\TenantKit\Portable\PackageInstaller;
use Jdy2\TenantKit\Portable\PortablePackage;

/**
 * upgrade（M3 §6）：base = 已装版本包，theirs = 新版本包，ours = 客户现状。
 *   - MANAGED：客户不能改托管系统的设计 → ours = 已装版本包（改过的对象另出报告 ThreeWayMerger::managed）；
 *   - COPY：ours = 客户现状的镜像导出（沿用安装时的业务键）。
 * payload.preview=true：只算合并结果（auto / kept / decide 分桶 + 数据迁移计划），不写库、不占企业锁。
 * 正式升级：升级前快照（镜像包 + 实例状态）→ Upgrader 落库（补偿日志）→ 新加的适配器对象补装 → 二批数据迁移（ins_migration_log）→ 登记新版本。
 * decide 条目没给决策时：require_decisions=true → 不升级（outcome=needs_decision，返回待决清单）；否则按默认（保留客户的）合并。
 * 升级失败：按本次补偿日志回滚，实例保持旧版本。upgrade_rollback 在 7 天内可撤回本次升级。
 */
final class UpgradeHandler extends MarketHandler
{
    public function writeCompanyId(array $payload): int
    {
        return ! empty($payload['preview']) ? 0 : parent::writeCompanyId($payload);
    }

    public function validate(array $payload): array
    {
        $this->requireInt($payload, 'company_id');
        $this->requireInt($payload, 'installation_id');
        if (empty($payload['preview']) || ! empty($payload['package_sha256'])) {
            $this->requireSha($payload);
        }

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
        $fields = ['license_id' => $inst->license_id !== null ? (int) $inst->license_id : null, 'installation_id' => (string) $inst->id];
        if (! in_array($inst->status, ['ACTIVE', 'PARTIAL'], true)) {
            throw new InstallerException('STATE_CONFLICT', '实例当前状态不能升级', 409, ['state' => $inst->status, 'allowed' => ['ACTIVE', 'PARTIAL']]);
        }
        $sha = (string) ($p['package_sha256'] ?? $inst->package_sha256);
        $pc = new PortContext($company, $op, (int) $ctx->task->id, (int) $inst->id, (bool) $inst->sandbox);
        $old = $life->installedPackage($inst);
        $new = $this->repo->read($sha, true)['package'];
        if (! in_array($old->kind(), ['system', 'template.form'], true) || $new->kind() !== $old->kind()) {
            throw new InstallerException('UPGRADE_UNSUPPORTED', $old->kind().' 包不支持就地升级（请装新版本后卸载旧的）', 422);
        }
        $from = (string) ($old->manifest['package']['version'] ?? '');
        $to = (string) ($new->manifest['package']['version'] ?? '');
        $installed = $this->installations->keys((int) $inst->id);
        $ctx->progress(10, '读取现状：'.$from.' → '.$to);
        $prodNow = $life->prodNow($inst);
        $managed = $inst->mode === 'MANAGED';
        $ours = $managed ? $old : $life->mirror($inst, $old, $pc, $prodNow);
        $decisions = array_map('strval', (array) ($p['decisions'] ?? []));
        $plan = $this->migrations($new, $from, $to);

        if (! empty($p['preview'])) {
            $m = (new ThreeWayMerger())->merge($old, $new, $ours, $decisions);
            $buckets = ['auto' => [], 'kept' => [], 'decide' => []];
            foreach ($m['items'] as $it) {
                $b = (string) ($it['bucket'] ?? $it['kind'] ?? 'auto');
                $buckets[isset($buckets[$b]) ? $b : 'auto'][] = $it;
            }

            return $this->done($ctx, 'SUCCEEDED', ['outcome' => 'succeeded', 'preview' => true, 'from_version' => $from, 'to_version' => $to, 'mode' => $inst->mode,
                'buckets' => $buckets, 'undecided' => $m['undecided'], 'changed' => $m['changed'], 'stats' => $m['stats'],
                'customer_changes' => $managed ? (new ThreeWayMerger())->managed($old, $life->mirror($inst, $old, $pc, $prodNow)) : [],
                'migrations' => ['steps' => count($plan['steps']), 'errors' => $plan['errors'], 'enabled' => $this->ports->batch2()]]);
        }

        // 升级前快照（7 天，upgrade_rollback 用）
        $snapId = $this->step($ctx, 'snapshot', fn () => $this->snapshot($inst, $ctx, $life->mirror($inst, $old, $pc, $prodNow), $from, $to));
        $writer = AccessMembersWriter::wrap($this->writers->make($company, $op), $company, $op);
        $journal = [];
        $log = function (string $msg, string $opName, array $entry = []) use ($ctx, &$journal, $snapId): void {
            $journal[] = $entry;
            $ctx->saveJournal($journal);
            DB::table('ins_snapshots')->where('id', $snapId)->update(['journal_json' => json_encode($journal, JSON_UNESCAPED_UNICODE)]);
            $ctx->log($msg, 'info', mb_substr($opName, 0, 40));
        };
        $bindings = (array) ((array) ($p['bindings'] ?? []) ?: (json_decode((string) $inst->bindings_json, true) ?: []));
        $iam = $this->installer->iamUserId($this->tenants->db($company), $op);
        $ctx->progress(30, '合并并落库');
        $up = $this->step($ctx, 'merge', fn () => (new Upgrader())->upgrade($old, $new, $ours, $installed, $prodNow, $writer,
            ['decisions' => $decisions, 'require_decisions' => (bool) ($p['require_decisions'] ?? false), 'bindings' => $bindings, 'tag' => 'mk'.$inst->id, 'installer_iam_user_id' => $iam], $log));
        if ($up['status'] === 'needs_decision') {
            DB::table('ins_snapshots')->where('id', $snapId)->update(['used_at' => now(), 'expires_at' => now()]);

            return $this->done($ctx, 'FAILED', ['error' => 'UPGRADE_NEEDS_DECISION', 'outcome' => 'needs_decision', 'undecided' => $up['undecided']]);
        }
        if ($up['status'] === 'failed') {
            return $this->fail($ctx, $inst, $journal, $writer, $pc, $snapId, $up['errors'], $fields);
        }
        $installed = $up['installed_keys'];

        // 新版本新加的适配器对象（数据流、消息、单据转换、二维码…）补装；改动过的适配器对象沿用客户现有的（见交接单「已知问题」）
        $ctx->progress(60, '补装新版本新加的对象');
        $top = $this->step($ctx, 'adapters', fn () => $life->topUp($new, $installed, (int) $inst->system_id, $pc,
            ['bindings' => $bindings, 'sandbox' => (bool) $inst->sandbox, 'min_schedule_minutes' => app(\App\Market\Support\PlanLimits::class)->scheduleMinutes((int) $inst->company_id), 'installer_iam_user_id' => $iam], $log));
        $installed = $top['installed'];
        $errors = array_merge($up['errors'], $top['errors']);

        // 二批：数据迁移
        $migrated = 0;
        if ($this->ports->batch2() && $plan['steps'] !== []) {
            if ($plan['errors'] !== []) {
                return $this->fail($ctx, $inst, $journal, $writer, $pc, $snapId, array_map(static fn ($e) => ['step' => 'migration', 'message' => $e], $plan['errors']), $fields);
            }
            $ctx->progress(75, '数据迁移 '.count($plan['steps']).' 步');
            $mx = $this->step($ctx, 'migration', fn () => (new MigrationExecutor())->execute($plan['steps'], $installed, $life->fieldIdsFn($company), $this->ports->migration($pc, 'up'.$ctx->task->id), (int) $inst->id));
            foreach (array_chunk($mx['log'], 500) as $chunk) {
                DB::table('ins_migration_log')->insert(array_map(fn ($r) => ['installation_id' => (int) $inst->id, 'task_id' => (int) $ctx->task->id, 'migration_id' => $pc->migrationId('up'.$ctx->task->id),
                    'column_id' => 0, 'instance_id' => (string) $r['instance_id'], 'field' => mb_substr((string) $r['field'], 0, 64),
                    'before_json' => json_encode($r['before'], JSON_UNESCAPED_UNICODE), 'after_json' => json_encode($r['after'], JSON_UNESCAPED_UNICODE), 'created_at' => now()], $chunk));
            }
            if ($mx['errors'] !== []) {
                return $this->fail($ctx, $inst, $journal, $writer, $pc, $snapId, array_map(static fn ($e) => ['step' => 'migration', 'message' => $e], $mx['errors']), $fields);
            }
            $migrated = (int) $mx['patched'];
        }

        $this->installations->saveObjects((int) $inst->id, $installed, $new);
        $allJournal = array_merge($this->installations->journal($inst), $journal);
        $this->installations->update((int) $inst->id, ['version' => $to, 'version_id' => $p['version_id'] ?? $inst->version_id, 'package_sha256' => $sha,
            'status' => $errors === [] ? 'ACTIVE' : 'PARTIAL', 'journal_json' => json_encode($allJournal, JSON_UNESCAPED_UNICODE), 'bindings_json' => json_encode($bindings, JSON_UNESCAPED_UNICODE)]);
        DB::table('ins_snapshots')->where('id', $snapId)->update(['journal_json' => json_encode($journal, JSON_UNESCAPED_UNICODE)]);
        $data = ['version_id' => $p['version_id'] ?? null, 'version' => $to, 'from_version' => $from, 'system_ids' => (int) $inst->system_id > 0 ? [(int) $inst->system_id] : [],
            'target_kind' => $inst->target_kind, 'changes' => count($journal), 'undecided' => $up['undecided'], 'migrated_rows' => $migrated, 'added' => $top['added'],
            'errors' => array_slice($errors, 0, 50), 'rollback_until' => now()->addDays((int) config('installer_market.upgrade_rollback_days'))->toIso8601String()];
        $ctx->log('升级完成：'.$from.' → '.$to.'，'.count($journal).' 处变更'.($errors === [] ? '' : '，'.count($errors).' 项没成功'), $errors === [] ? 'info' : 'warn', 'done');

        return $this->done($ctx, 'SUCCEEDED', ['outcome' => $errors === [] ? 'succeeded' : 'partial', 'installation_id' => (string) $inst->id] + $data, 'installation.upgraded', $fields, $data);
    }

    /** worker 被杀：按快照里的本次补偿日志回滚 */
    public function recover(TaskContext $ctx): array
    {
        $p = (array) $ctx->task->payload;
        $journal = $ctx->task->journal();
        $inst = $this->installations->find((int) ($p['installation_id'] ?? 0));
        if ($journal === [] || $inst === null || ! empty($p['preview'])) {
            return parent::recover($ctx);
        }
        $pc = new PortContext((int) $inst->company_id, (int) ($p['operator_id'] ?? 0), (int) $ctx->task->id, (int) $inst->id, (bool) $inst->sandbox);
        $snap = DB::table('ins_snapshots')->where('installation_id', $inst->id)->where('task_id', $ctx->task->id)->value('id');

        return $this->fail($ctx, $inst, $journal, $this->writers->make((int) $inst->company_id, (int) ($p['operator_id'] ?? 0)), $pc, (int) $snap, [['step' => 'worker', 'message' => 'WORKER_INTERRUPTED']],
            ['license_id' => $inst->license_id !== null ? (int) $inst->license_id : null, 'installation_id' => (string) $inst->id]);
    }

    private function fail(TaskContext $ctx, object $inst, array $journal, $writer, PortContext $pc, int $snapId, array $errors, array $fields): array
    {
        $rb = (new PackageInstaller($this->ports->registry($pc), $this->ports->assets($pc)))->rollback($journal, UndoScope::limit($writer, $journal));
        $this->installations->residuals((int) $inst->id, (int) $ctx->task->id, (int) $inst->company_id, $rb['incomplete_entries']);
        if ($snapId > 0) {
            DB::table('ins_snapshots')->where('id', $snapId)->update(['used_at' => now(), 'expires_at' => now()]);
        }
        $ctx->log('升级失败，已撤回本次改动'.($rb['ok'] ? '' : '（'.count($rb['incomplete']).' 项撤不掉，进残留队列）').'，实例保持 '.$inst->version, 'error', 'rollback');

        return $this->done($ctx, 'FAILED', ['error' => 'UPGRADE_FAILED', 'outcome' => 'failed', 'installation_id' => (string) $inst->id, 'errors' => array_slice($errors, 0, 50), 'rollback' => ['ok' => $rb['ok'], 'incomplete' => $rb['incomplete']]],
            $rb['ok'] ? 'installation.failed' : 'installation.rollback_incomplete', $fields, ['error' => (string) ($errors[0]['message'] ?? '升级失败'), 'version' => $inst->version]);
    }

    /** @return array{steps: list<array>, errors: list<string>} */
    private function migrations(PortablePackage $new, string $from, string $to): array
    {
        if ($new->ofType('migration') === []) {
            return ['steps' => [], 'errors' => []];
        }

        return (new MigrationExecutor())->plan($new, $from, $to);
    }

    private function snapshot(object $inst, TaskContext $ctx, PortablePackage $mirror, string $from, string $to): int
    {
        $dir = (string) config('installer_market.snapshot_dir');
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $zip = Jdpkg::write($mirror);
        $path = $dir.'/inst'.$inst->id.'-t'.$ctx->task->id.'.jdpkg';
        file_put_contents($path, $zip, LOCK_EX);
        @chmod($path, 0600);
        $state = ['installation' => (array) $inst, 'objects' => DB::table('ins_objects')->where('installation_id', $inst->id)->get()->map(fn ($r) => array_diff_key((array) $r, ['id' => 1]))->all()];
        unset($state['installation']['journal_json']);

        return (int) DB::table('ins_snapshots')->insertGetId(['installation_id' => $inst->id, 'purpose' => 'pre_upgrade', 'task_id' => $ctx->task->id, 'path' => $path,
            'hash' => Jdpkg::sha256($zip), 'journal_json' => '[]', 'state_json' => json_encode($state, JSON_UNESCAPED_UNICODE), 'from_version' => $from, 'to_version' => $to,
            'expires_at' => now()->addDays((int) config('installer_market.upgrade_rollback_days')), 'created_at' => now()]);
    }
}
