<?php

namespace App\Market\Tasks;

use App\Market\Support\MixedUpColumns;
use App\Market\Support\PlainError;
use App\Market\Support\UndoScope;
use App\Market\Support\UsageCheck;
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
final class UpgradeHandler extends MarketHandler implements ChecksUsage
{
    /** 名单里有被冻结的员工时怎么办，给客户看的 */
    private const FROZEN_HOW = '请到「组织权限 → 内部组织」把他的账号状态改回「正常」；或者到「基础设置 → CUBE系统设置」选中这个栏目，点「发布表单」，在「内部权限」里把他移出名单。处理好以后，回「我的应用」点「管理 → 检查更新 / 升级」再升一次';

    /** 只算新版本多出来的对象 */
    public function checkUsage(array $payload): void
    {
        $inst = $this->installations->forCompany((int) $payload['installation_id'], (int) $payload['company_id']);
        if ((bool) $inst->sandbox) {
            return;
        }
        $pkg = $this->repo->inspect((string) ($payload['package_sha256'] ?? $inst->package_sha256))['package'];
        $usage = app(UsageCheck::class);
        $usage->guard((int) $inst->company_id, $usage->demand($pkg, 'into_system', $this->installations->keys((int) $inst->id)), (int) $inst->system_id);
    }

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
        if (MixedUpColumns::doubled($installed)) {
            throw new InstallerException('UPGRADE_NEEDS_UNDO', '上一次升级把新栏目的内容写到了原有的栏目上，现在升级会错得更多，先不升。'
                .(empty($p['preview']) && MixedUpColumns::reopen($inst) ? '请先点「撤回升级」，原来的内容会改回来，然后再升级' : '请联系平台处理'), 409);
        }
        $ctx->progress(10, '读取现状：'.$from.' → '.$to);
        if (empty($p['preview'])) {
            $this->putBack($ctx, $inst, $op);
        }
        $prodNow = $life->prodNow($inst);
        $managed = $inst->mode === 'MANAGED';
        $ours = $managed ? $old : $life->mirror($inst, $old, $pc, $prodNow, true);
        if (! $managed) {
            $this->assertComparable($old, $new, $ours);
        }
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
                'customer_changes' => $managed ? (new ThreeWayMerger())->managed($old, $life->mirror($inst, $old, $pc, $prodNow, true)) : [],
                'migrations' => ['steps' => count($plan['steps']), 'errors' => $plan['errors'], 'enabled' => $this->ports->batch2()]]);
        }

        try {
            if (! (bool) $inst->sandbox) {
                $this->market->assertNotRecalled([$p['version_id'] ?? null]);
            }
            $this->checkUsage($p);
            if (! (bool) $inst->sandbox) {
                $this->assertNoFrozenViewer($inst, $old, $new, $ours, $decisions, $installed, AccessMembersWriter::wrap($this->writers->make($company, $op), $company, $op), $ctx);
            }
        } catch (InstallerException $e) {
            $ctx->log('升级前检查没通过：'.$e->getMessage(), 'error', 'precheck');

            // 带员工名字的那句单独放，市场只给点升级的那位看；日志、通知、市场的记录里都是不带名字的
            $data = $e->data;
            $own = $data['operator_message'] ?? null;
            unset($data['operator_message']);

            return $this->done($ctx, 'FAILED', ['error' => $e->errorCode, 'message' => $e->getMessage(), 'data' => $data, 'outcome' => 'failed', 'installation_id' => (string) $inst->id]
                + ($own !== null && $op > 0 ? ['operator_only' => ['user_id' => $op, 'message' => $own]] : []),
                'installation.failed', $fields, ['error' => $e->getMessage(), 'code' => $e->errorCode, 'version' => $inst->version]);
        }

        // 升级前快照（7 天，upgrade_rollback 用）
        $snapId = $this->step($ctx, 'snapshot', fn () => $this->snapshot($inst, $ctx, $life->mirror($inst, $old, $pc, $prodNow, true), $from, $to));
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
            ['decisions' => $decisions, 'own_keys' => $managed ? null : $ours->keys, 'require_decisions' => (bool) ($p['require_decisions'] ?? false), 'bindings' => $bindings, 'tag' => self::tag((int) $inst->id, (int) $ctx->task->id), 'installer_iam_user_id' => $iam, 'admin_iam_user_ids' => $this->adminIds($company)], $log));
        if ($up['status'] === 'needs_decision') {
            DB::table('ins_snapshots')->where('id', $snapId)->update(['used_at' => now(), 'expires_at' => now()]);

            return $this->done($ctx, 'FAILED', ['error' => 'UPGRADE_NEEDS_DECISION', 'outcome' => 'needs_decision', 'undecided' => $up['undecided']]);
        }
        if ($up['status'] === 'failed' || $up['errors'] !== []) {
            return $this->fail($ctx, $inst, $journal, $writer, $pc, $snapId, $up['errors'], $fields, self::names($up['errors'], $old, $new, $installed)); // 有一处没升上去就整次撤回，不留一半
        }
        $before = $installed;
        $installed = $up['installed_keys'];

        // 新版本新加的适配器对象（数据流、消息、单据转换、二维码…）补装；改动过的适配器对象沿用客户现有的（见交接单「已知问题」）
        $ctx->progress(60, '补装新版本新加的对象');
        $top = $this->step($ctx, 'adapters', fn () => $life->topUp($new, $installed, (int) $inst->system_id, $pc,
            ['bindings' => $bindings, 'sandbox' => (bool) $inst->sandbox, 'min_schedule_minutes' => app(\App\Market\Support\PlanLimits::class)->scheduleMinutes((int) $inst->company_id), 'installer_iam_user_id' => $iam], $log));
        $installed = $top['installed'];
        $errors = array_merge($up['errors'], $top['errors']);

        if (! (bool) $inst->sandbox && UsageCheck::refusedByQuota($top['errors'])) {
            return $this->fail($ctx, $inst, $journal, $writer, $pc, $snapId, $top['errors'], $fields); // 检查之后又被别处占掉：整次撤回
        }
        // 升级前就缺着的（老版本里有、一直没装上），这次还是没装上：不算这次升级的错，照旧留给「修复」。这次新加的没装上：整次撤回
        $mine = array_values(array_filter($top['errors'], static fn ($e) => ! $old->has((string) ($e['object_key'] ?? '')) || isset($before[(string) $e['object_key']])));
        if ($mine !== []) {
            return $this->fail($ctx, $inst, $journal, $writer, $pc, $snapId, $mine, $fields, self::names($mine, $old, $new, $installed));
        }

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
        // 另放的新看板：真建出来的才说，按真发到的人说
        $data['notices'] = array_values(array_merge([], ...array_column($journal, 'notice')));
        foreach (self::names($errors, $old, $new, $installed) as $n) {
            $data['notices'][] = '「'.$n.'」升级前就没装上，这次也没装上。请回「我的应用」点「管理 → 修复」补装';
        }
        foreach ($data['notices'] as $n) {
            $ctx->log($n, 'warn', 'notice');
        }
        $ctx->log('升级完成：'.$from.' → '.$to.'，'.count($journal).' 处变更'.($errors === [] ? '' : '，'.count($errors).' 项没成功'), $errors === [] ? 'info' : 'warn', 'done');

        return $this->done($ctx, 'SUCCEEDED', ['outcome' => $errors === [] ? 'succeeded' : 'partial', 'installation_id' => (string) $inst->id] + $data, $errors === [] ? 'installation.upgraded' : 'installation.partial', $fields, $data);
    }

    /**
     * 新版要加的栏目 / 表单，客户那边已经登记着一个、现在装的这版里却没有：可能是应用以前删掉又加回来的，也可能是早先的升级多建、登记错的。
     * 没有老版可比，合并就是猜，所以停下，什么都不改。客户自己建的按编号发键，不会落到这里。
     */
    private function assertComparable(PortablePackage $old, PortablePackage $new, PortablePackage $ours): void
    {
        $say = [];
        foreach ($new->objects as $k => $o) {
            $now = $ours->get((string) $k);
            if (in_array($o['type'], ['column', 'form'], true) && $now !== null && $old->get((string) $k) === null && PortablePackage::objectHash($o) !== PortablePackage::objectHash($now)) {
                $say['「'.$o['name'].'」'.($o['name'] === $now['name'] ? '' : '（现在叫「'.$now['name'].'」）')] = true;
            }
        }
        if ($say !== []) {
            throw new InstallerException('UPGRADE_NO_BASE', '这次没有升级，什么都没改。新版要加的'.implode('、', array_keys($say)).'，您这边已经有了，分不清是应用的还是您自己建的。请联系平台处理', 409);
        }
    }

    /**
     * 要更新的看板 / 页面，可见名单里有已冻结的员工时，企业服务会整份拒绝保存，升级就只成一半。所以动手之前先查，有就不升，什么都不改。
     * 名单是客户的，不替他删人。
     *
     * @param  array<string, string>  $decisions
     * @param  array<string, string>  $installed
     */
    private function assertNoFrozenViewer(object $inst, PortablePackage $old, PortablePackage $new, PortablePackage $ours, array $decisions, array $installed, object $writer, TaskContext $ctx): void
    {
        $app = (int) $inst->system_id;
        if ($app <= 0 || ! method_exists($writer, 'frozenMembers') || ! method_exists($writer, 'currentPublishScopes')) {
            return;
        }
        $cols = [];
        foreach ((new ThreeWayMerger())->merge($old, $new, $ours, $decisions)['changed'] as $k) {
            if (preg_match('/^page:(\d+)$/', (string) (str_starts_with($k, 'page:') ? $installed[$k] ?? '' : ''), $m)) {
                $cols[(int) $m[1]] = (string) (($ours->get('col:'.substr($k, 5)) ?? $new->get('col:'.substr($k, 5)))['name'] ?? '');
            }
        }
        if ($cols === []) {
            return;
        }
        $frozen = $writer->frozenMembers($app);
        if ($frozen === null) {
            $ctx->log('没问到哪些员工被冻结，没做这项检查', 'warn', 'precheck');

            return;
        }
        $hit = [];
        $named = [];
        foreach ($cols as $col => $name) {
            $ids = [];
            foreach ($writer->currentPublishScopes($app, $col) ?? [] as $s) {
                $ids = ($s['member_scope'] ?? '') === 'custom' ? array_merge($ids, array_map('intval', (array) ($s['iam_user_ids'] ?? []))) : $ids;
            }
            $who = array_intersect_key($frozen, array_flip($ids));
            if ($who !== []) {
                $hit[] = $h = '「'.$name.'」的可见名单里有 '.count($who).' 位已冻结的员工';
                $named[] = $h.'（'.implode('、', array_slice(array_values($who), 0, 5)).(count($who) > 5 ? ' 等' : '').'）';
            }
        }
        if ($hit !== []) {
            $say = static fn (array $l): string => '这次没有升级，什么都没改。'.implode('；', $l).'。'.self::FROZEN_HOW;
            throw new InstallerException('UPGRADE_FROZEN_MEMBER', $say($hit), 409, ['operator_message' => $say($named)]);
        }
    }

    /** 以前没升成的那几次把客户的老栏目误删了：先放回来再升，不然托管的会多出一个空的，副本的会当成客户自己删的。证明不了是那次误删的，停下 */
    private function putBack(TaskContext $ctx, object $inst, int $op): void
    {
        foreach (MixedUpColumns::removed($this->tenants, $inst) as $r) {
            $entry = ['app' => (int) $inst->system_id, 'snapshot_id' => $r['snapshot_id'], 'col' => $r['col']];
            if (! $r['proven']) {
                if (MixedUpColumns::noted($inst, $entry, ['DISMISSED'])) {
                    continue; // 平台看过，确认不用放回
                }
                MixedUpColumns::stop($inst, (int) $ctx->task->id, 'UPGRADE_NEEDS_PEOPLE', '「'.$r['name'].'」现在是删除状态，分不清是上次升级误删的，还是后来有人删的，先不升级，已经转给平台处理', $entry,
                    '。【平台】问客户：还要就从回收站恢复；不要了就点「忽略」，客户再点升级就不再放回');
            }
            $this->step($ctx, 'put_back:'.$r['col'], function () use ($ctx, $inst, $op, $r): array {
                try {
                    $this->writers->make((int) $inst->company_id, $op)->restoreColumn((int) $inst->system_id, $r['col']);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('installer.upgrade_put_back_failed', ['task_id' => $ctx->task->id, 'col' => $r['col'], 'error' => $e->getMessage()]);
                    throw new InstallerException('UPGRADE_PUT_BACK_FAILED', '「'.$r['name'].'」在上一次升级时被误删，这次没能放回来，先不升级。请稍后再试', 409);
                }

                return ['healed' => 'column', 'app' => (int) $inst->system_id, 'col' => $r['col'], 'name' => $r['name'], 'snapshot_id' => $r['snapshot_id'], 'broken_by_task' => $r['task_id'],
                    'before' => ['deleted_at' => $r['deleted_at']], 'after' => ['deleted_at' => null]];
            });
            $ctx->log('「'.$r['name'].'」在上一次升级时被误删，已经放回来', 'info', 'put_back');
        }
    }

    /**
     * 新栏目的编号前缀，带任务号。每次升级的新栏目都从同一个数开始编，前缀不带任务号时，第二次升级会撞上以前的栏目：
     * 接口把老栏目还回来，新表单就写到了客户的老表单上，撤回时还会把它删掉。
     */
    public static function tag(int $installation, int $task): string
    {
        return 'mk'.$installation.'t'.$task;
    }

    /**
     * 这次建出来、但没来得及记进补偿日志的栏目（建完那一刻被打断，或接口回应超时）。补进去，撤回时一起删，不留空栏目。
     *
     * @param  list<array<string, mixed>>  $journal
     * @return list<array<string, mixed>>
     */
    private function withOrphans(TaskContext $ctx, object $inst, array $journal): array
    {
        $app = (int) $inst->system_id;
        if ($app <= 0) {
            return $journal;
        }
        $have = [];
        foreach ($journal as $e) {
            if (($e['op'] ?? '') === 'column_created') {
                $have[(int) $e['col']] = true;
            }
        }
        try {
            $db = $this->tenants->db((int) $inst->company_id);
            $rows = $db->select('SELECT id, client_node_id FROM '.$db->q($this->tenants->names()->columns($app)).' WHERE system_app_id = ? AND client_node_id LIKE ? AND deleted_at IS NULL ORDER BY id',
                [$app, self::tag((int) $inst->id, (int) $ctx->task->id).':%']);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('installer.upgrade_orphans_unknown', ['task_id' => $ctx->task->id, 'error' => $e->getMessage()]);

            return $journal;
        }
        foreach ($rows as $r) {
            if (! isset($have[(int) $r['id']])) {
                $journal[] = ['op' => 'column_created', 'app' => $app, 'col' => (int) $r['id'], 'key' => 'col:'.substr((string) $r['client_node_id'], (int) strpos((string) $r['client_node_id'], ':') + 1)];
            }
        }

        return $journal;
    }

    /** @return list<int> 在职的超级管理员 */
    private function adminIds(int $company): array
    {
        $db = $this->tenants->db($company);

        return ! $db->hasTable('iam_user') ? [] : array_map('intval', array_column($db->select(
            "SELECT id FROM iam_user WHERE company_id = ? AND employment_status = 1 AND deleted_at IS NULL AND permission_level = 'super_admin'", [$company]), 'id'));
    }

    /** worker 被杀：按快照里的本次补偿日志回滚 */
    public function recover(TaskContext $ctx): array
    {
        $p = (array) $ctx->task->payload;
        $inst = $this->installations->find((int) ($p['installation_id'] ?? 0));
        $journal = $inst === null ? $ctx->task->journal() : $this->withOrphans($ctx, $inst, $ctx->task->journal());
        if ($journal === [] || $inst === null || ! empty($p['preview'])) {
            // 什么都没改就停了：那份升级前快照没有东西可撤，不留着
            DB::table('ins_snapshots')->where('task_id', $ctx->task->id)->where('purpose', 'pre_upgrade')->whereNull('used_at')->update(['used_at' => now(), 'expires_at' => now()]);

            return parent::recover($ctx);
        }
        $pc = new PortContext((int) $inst->company_id, (int) ($p['operator_id'] ?? 0), (int) $ctx->task->id, (int) $inst->id, (bool) $inst->sandbox);
        $snap = DB::table('ins_snapshots')->where('installation_id', $inst->id)->where('task_id', $ctx->task->id)->value('id');

        return $this->fail($ctx, $inst, $journal, $this->writers->make((int) $inst->company_id, (int) ($p['operator_id'] ?? 0)), $pc, (int) $snap, [['step' => 'worker', 'message' => 'WORKER_INTERRUPTED']],
            ['license_id' => $inst->license_id !== null ? (int) $inst->license_id : null, 'installation_id' => (string) $inst->id]);
    }

    private function fail(TaskContext $ctx, object $inst, array $journal, $writer, PortContext $pc, int $snapId, array $errors, array $fields, array $names = []): array
    {
        $journal = $this->withOrphans($ctx, $inst, $journal);
        $rb = (new PackageInstaller($this->ports->registry($pc), $this->ports->assets($pc)))->rollback($journal, UndoScope::limit($writer, $journal));
        $this->installations->residuals((int) $inst->id, (int) $ctx->task->id, (int) $inst->company_id, $rb['incomplete_entries']);
        if ($snapId > 0) {
            DB::table('ins_snapshots')->where('id', $snapId)->update(['used_at' => now(), 'expires_at' => now()]);
        }
        $ctx->log('升级失败，已撤回本次改动'.($rb['ok'] ? '' : '（'.count($rb['incomplete']).' 项撤不掉，进残留队列）').'，实例保持 '.$inst->version, 'error', 'rollback');
        $why = (string) ($errors[0]['message'] ?? '');
        $why = $why === 'WORKER_INTERRUPTED' ? '升级中途被打断' : PlainError::say($why);
        $message = '升级没有成功，还是原来的 '.$inst->version.' 版，'.($rb['ok'] ? '这次的改动已经全部撤回' : '这次的改动有 '.count($rb['incomplete']).' 处没撤干净，平台会处理').'。'
            .($names !== [] ? '没升上去的是「'.implode('」「', array_slice($names, 0, 5)).'」' : '原因').($why !== '' ? '：'.$why : '').'。'
            .(str_contains($why, '冻结') ? self::FROZEN_HOW : '处理好以后，回「我的应用」点「管理 → 检查更新 / 升级」再升一次');
        $ctx->log($message, 'error', 'result');

        return $this->done($ctx, 'FAILED', ['error' => 'UPGRADE_FAILED', 'message' => $message, 'outcome' => 'failed', 'installation_id' => (string) $inst->id, 'errors' => array_slice($errors, 0, 50), 'rollback' => ['ok' => $rb['ok'], 'incomplete' => $rb['incomplete']]],
            $rb['ok'] ? 'installation.failed' : 'installation.rollback_incomplete', $fields, ['error' => (string) ($errors[0]['message'] ?? '升级失败'), 'version' => $inst->version]);
    }

    /**
     * 出错的是哪些东西，用客户看得懂的名字
     *
     * @param  list<array<string, mixed>>  $errors
     * @param  array<string, string>  $installed
     * @return list<string>
     */
    public static function names(array $errors, PortablePackage $old, PortablePackage $new, array $installed): array
    {
        $out = [];
        foreach ($errors as $e) {
            $k = (string) ($e['object_key'] ?? '');
            $k = ctype_digit($k) ? (string) array_search('col:'.$k, $installed, true) : $k; // 写入被拒时记的是栏目号
            $col = 'col:'.substr($k, (int) strpos($k, ':') + 1);
            $o = $new->get($k) ?? $old->get($k);
            $name = (string) (($new->get($col) ?? $old->get($col))['name'] ?? $o['name'] ?? '');
            if ($name !== '') {
                $out[$name] = $name;
            }
        }

        return array_values($out);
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
