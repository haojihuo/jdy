<?php

namespace App\Modules\Sandbox\Services;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Core\Services\PartnerLifecycle;
use App\Modules\Delegation\Services\DesignLocks;
use App\Modules\Sandbox\Contracts\SandboxGateway;
use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 契约 §7 SandboxGateway 的实现 + 前端 / 平台端用到的查询。编排顺序（P5 §3.3–3.5）：
 *
 *  create   设计锁（先锁再克隆：基线 = 生产）→ company-service 建沙箱企业 → users-service 沙箱标记（F）→ billing H8 别名（失败不挡，sync 时重试）
 *           → installer sandbox_clone（异步）。失败：state=FAILED 并抛错，F 转 PREPARE_FAILED，可 retryPrepare 再调（幂等键带尝试次数）。
 *  status   顺手同步 installer 任务状态（F 的定时任务轮询它；本模块 sandbox:sync 每分钟也同步一次）。
 *  snapshotForReview  installer delegation_snapshot run_now（只读，同步拿差异与 lint）；没在超时内跑完就先返回 pending，审核页再取。
 *  precheckPublish    installer precheck（冲突，只读）+ billing /check（新系统数、单系统表单数）+ lint error。
 *  publish  installer delegation_publish（异步；生产只经各服务写接口，关键步骤失败自动回滚）。
 *  rollback installer delegation_rollback（按发布任务落库的补偿记录逆序执行，再与发布前快照比对）。
 *  destroy  company-service 删库 + billing 删别名 + users-service 去标记。
 *
 * 非 final：F 的测试按契约签名 mock 接口；本模块测试 mock Upstreams。容器里是 scoped 单例，控制器先 actingAs() 记操作人，
 * 再经 F 的 DelegationService 回调到这里时还能拿到同一个操作人。
 */
class SandboxService implements SandboxGateway
{
    public const IN_FLIGHT_PUBLISH = ['PUBLISHING', 'ROLLING_BACK'];

    private const TASK_FAILED = ['FAILED', 'COMPENSATED', 'COMPENSATE_INCOMPLETE', 'CANCELLED'];

    private ?int $operator = null;

    public function __construct(private readonly Upstreams $up) {}

    public function actingAs(?int $userId): static
    {
        $this->operator = $userId !== null && $userId > 0 ? $userId : null;

        return $this;
    }

    // ================================================================ 契约 §7

    public function create(int $delegationId, int $customerCompanyId, array $systemIds, bool $withSampleData): array
    {
        $this->enabled();
        $systemIds = self::ints($systemIds);
        $row = $this->row($delegationId);
        if ($row !== null && (int) $row->customer_company_id !== $customerCompanyId) {
            throw PartnerException::stateConflict((string) $row->state, [], '这张委托单的沙箱属于别的企业');
        }
        if ($row !== null && $row->state === 'DESTROYED') {
            throw PartnerException::stateConflict('DESTROYED', [], '沙箱已销毁，不能重建');
        }
        if ($row !== null && $row->state !== 'FAILED') {
            return ['sandbox_company_id' => (int) $row->sandbox_company_id ?: null, 'task_id' => $row->clone_task_id !== null ? (int) $row->clone_task_id : null];
        }
        if ($row === null) {
            DB::table('sbx_sandboxes')->insertOrIgnore([
                'delegation_id' => $delegationId, 'customer_company_id' => $customerCompanyId, 'system_ids' => json_encode($systemIds),
                'with_sample_data' => $withSampleData, 'state' => 'CREATING', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        // 并发两次 create：只有把 attempt 从 n 改成 n+1 的那一个继续
        $row = $this->row($delegationId);
        $attempt = (int) $row->attempt + 1;
        $n = DB::table('sbx_sandboxes')->where('id', $row->id)->where('attempt', $row->attempt)->whereIn('state', ['CREATING', 'FAILED'])
            ->update(['attempt' => $attempt, 'state' => 'CREATING', 'error' => null, 'progress' => 0, 'system_ids' => json_encode($systemIds), 'with_sample_data' => $withSampleData, 'updated_at' => now()]);
        if ($n === 0) {
            $row = $this->row($delegationId);

            return ['sandbox_company_id' => (int) $row->sandbox_company_id ?: null, 'task_id' => $row->clone_task_id !== null ? (int) $row->clone_task_id : null];
        }
        $d = $this->delegation($delegationId);

        try {
            // 1 设计锁：先锁再克隆，克隆出来的基线才等于生产（P5 §3.3 步骤 11 提前；契约 §7「create 成功后调」—— 见 G.md）
            if ($systemIds !== [] && $row->locked_at === null) {
                $r = (array) app(DesignLocks::class)->lock($delegationId, $customerCompanyId, $systemIds);
                if (($r['conflicts'] ?? []) !== []) {
                    throw new PartnerException('DESIGN_LOCK_CONFLICT', '所选系统正被另一张委托单修改，不能同时委托', 409, ['conflicts' => $r['conflicts']]);
                }
                DB::table('sbx_sandboxes')->where('id', $row->id)->update(['locked_at' => now()]);
            }
            // 2 沙箱企业（company-service 幂等：同一委托单返回同一家）
            $sandboxId = (int) $row->sandbox_company_id;
            if ($sandboxId <= 0) {
                $c = $this->up->createSandboxCompany($customerCompanyId, $delegationId, (string) ($d->no ?? ''));
                $sandboxId = (int) ($c['sandbox_company_id'] ?? 0);
                if ($sandboxId <= 0) {
                    throw PartnerException::upstream('company', '沙箱企业没有建成');
                }
                DB::table('sbx_sandboxes')->where('id', $row->id)->update(['sandbox_company_id' => $sandboxId, 'updated_at' => now()]);
            }
            // 2b users-service 沙箱标记（F：拒绝给沙箱企业建普通成员）。幂等 PUT；失败就不往下克隆（fail-closed）
            $this->up->markUsersSandbox($sandboxId, $delegationId);
            // 3 计费归属（H8）：失败不挡建沙箱，sync 时重试
            $this->ensureBillingAlias($this->row($delegationId));
            // 4 克隆
            $t = $this->up->createTask('sandbox_clone', 'sbx:clone:'.$delegationId.':'.$attempt, [
                'origin_company_id' => $customerCompanyId, 'sandbox_company_id' => $sandboxId,
                'system_ids' => $systemIds, 'with_sample_data' => $withSampleData,
            ], $delegationId);
            DB::table('sbx_sandboxes')->where('id', $row->id)->update(['clone_task_id' => (int) $t['id'], 'progress' => 5, 'updated_at' => now()]);
        } catch (Throwable $e) {
            DB::table('sbx_sandboxes')->where('id', $row->id)->update(['state' => 'FAILED', 'error' => mb_substr($e->getMessage(), 0, 500), 'updated_at' => now()]);
            Log::error('sandbox.create_failed', ['delegation_id' => $delegationId, 'error' => $e->getMessage()]);
            throw $e instanceof PartnerException ? $e : PartnerException::upstream('sandbox', '建沙箱失败');
        }

        return ['sandbox_company_id' => $sandboxId, 'task_id' => (int) $t['id']];
    }

    public function status(int $delegationId): array
    {
        $row = $this->row($delegationId);
        if ($row === null) {
            return ['state' => 'FAILED', 'progress' => 0, 'error' => '这张委托单没有沙箱'];
        }
        $row = $this->sync($row);
        $pub = $this->lastPublish($delegationId);
        $formIds = [];
        if ($pub !== null && $pub->status !== 'PUBLISH_FAILED') {
            foreach ((array) (Clock::decode($pub->report_json)['id_map'] ?? []) as $k => $id) {
                if (str_starts_with((string) $k, 'form:')) {
                    $formIds[] = (int) $id;
                }
            }
        }

        return array_filter([
            'state' => (string) $row->state,
            'progress' => (int) $row->progress,
            'error' => $row->error,
            'sandbox_company_id' => $row->sandbox_company_id !== null ? (int) $row->sandbox_company_id : null,
            'form_ids' => $formIds,
            'publish_status' => $pub?->status,
        ], static fn ($v) => $v !== null);
    }

    public function snapshotForReview(int $delegationId, int $submissionId): array
    {
        $this->enabled();
        $row = $this->usable($delegationId);
        $review = $this->reviewRow($delegationId, $submissionId, true);
        if ($review->status !== 'READY') {
            $review = $this->runSnapshot($row, $review);
        }
        if ($review->status === 'FAILED') {
            throw new PartnerException('SANDBOX_SNAPSHOT_FAILED', '沙箱差异没有算出来：'.$review->error, 502);
        }

        return [
            'diff_id' => (int) $review->id,
            'lint' => array_map(static fn ($l) => ['level' => $l['level'] ?? 'info', 'msg' => $l['msg'] ?? '', 'ref' => $l['ref'] ?? null, 'code' => $l['code'] ?? null], Clock::decode($review->lint_json)),
            'summary' => $review->status === 'READY' ? Clock::decode($review->summary_json) : ['pending' => true],
        ];
    }

    public function precheckPublish(int $delegationId, int $submissionId): array
    {
        $this->enabled();
        $row = $this->usable($delegationId);
        if ($this->inFlight($delegationId)) {
            throw PartnerException::stateConflict((string) $row->state, ['READY', 'PUBLISHED', 'ROLLED_BACK'], '有发布或回滚正在进行');
        }
        $review = $this->readyReview($delegationId, $submissionId);
        $pc = $this->up->precheck([
            'origin_company_id' => (int) $row->customer_company_id,
            'base_package' => Clock::decode($row->base_package),
            'submission_package' => Clock::decode($review->submission_package),
            'reference_only_system_ids' => self::ints(Clock::decode($row->reference_only_system_ids)),
        ]);
        $resolutions = (array) (Clock::decode($review->publish_options_json)['conflict_resolutions'] ?? []);
        $conflicts = array_map(static fn ($c) => $c + ['resolution' => $resolutions[$c['key']] ?? null], (array) ($pc['conflicts'] ?? []));
        $quota = $this->quotaIssues((int) $row->customer_company_id, Clock::decode($review->quota_json));
        $blocking = array_values((array) ($pc['blocking_lint'] ?? []));
        $unresolved = array_filter($conflicts, static fn ($c) => ! in_array($c['resolution'], ['overwrite', 'skip'], true));

        return ['ok' => $quota === [] && $blocking === [] && $unresolved === [], 'quota_issues' => $quota, 'conflicts' => array_values($conflicts), 'blocking_lint' => $blocking];
    }

    public function publish(int $delegationId, int $submissionId, array $options): array
    {
        $this->enabled();
        $row = $this->usable($delegationId);
        $review = $this->readyReview($delegationId, $submissionId);
        $d = $this->delegation($delegationId);
        $stash = Clock::decode($review->publish_options_json);
        $opts = [
            'hidden_fields_mode' => ($options['hidden_fields_mode'] ?? $stash['hidden_fields_mode'] ?? 'hide') === 'remove' ? 'remove' : 'hide',
            'gray_release' => (bool) ($options['gray_release'] ?? $stash['gray_release'] ?? true),
            'field_overrides' => (array) ($options['field_overrides'] ?? $stash['field_overrides'] ?? []),
            'conflict_resolutions' => (array) ($options['conflict_resolutions'] ?? $stash['conflict_resolutions'] ?? []),
            // 灰度只给审核人：平台账号 → installer 按生产 iam_user.user_id 换成成员 id
            'reviewer_user_ids' => self::ints(Clock::decode($d->reviewer_user_ids ?? null)),
        ];
        $operator = $this->operator ?? ((int) ($review->publish_requested_by ?? 0) ?: (int) ($d->created_by ?? 0));

        return DB::transaction(function () use ($row, $review, $delegationId, $submissionId, $opts, $operator) {
            $locked = DB::table('sbx_sandboxes')->where('id', $row->id)->lockForUpdate()->first();
            if ($this->inFlight($delegationId)) {
                throw PartnerException::stateConflict((string) $locked->state, ['READY', 'PUBLISHED', 'ROLLED_BACK'], '已有发布或回滚正在进行');
            }
            $n = DB::table('sbx_publishes')->where('delegation_id', $delegationId)->where('submission_id', $submissionId)->count() + 1;
            $t = $this->up->createTask('delegation_publish', 'sbx:publish:'.$delegationId.':'.$submissionId.':'.$n, [
                'origin_company_id' => (int) $row->customer_company_id, 'operator_user_id' => max(1, $operator), 'delegation_id' => $delegationId,
                // W1：沙箱企业号（installer 复制沙箱里新传的打印模板图片进生产时用）
                'sandbox_company_id' => (int) ($row->sandbox_company_id ?? 0),
                'base_package' => Clock::decode($row->base_package), 'submission_package' => Clock::decode($review->submission_package),
                'reference_only_system_ids' => self::ints(Clock::decode($row->reference_only_system_ids)), 'options' => $opts,
            ], $delegationId);
            $pid = (int) DB::table('sbx_publishes')->insertGetId([
                'delegation_id' => $delegationId, 'submission_id' => $submissionId, 'task_id' => (int) $t['id'], 'status' => 'PUBLISHING',
                'options_json' => json_encode($opts, JSON_UNESCAPED_UNICODE), 'published_by' => $operator ?: null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('sbx_sandboxes')->where('id', $row->id)->update(['state' => 'PUBLISHING', 'progress' => 0, 'error' => null, 'version' => DB::raw('version + 1'), 'updated_at' => now()]);

            return ['task_id' => (int) $t['id'], 'publish_id' => $pid];
        });
    }

    public function rollback(int $delegationId): array
    {
        // 不看总开关：开关关掉后，已发布的委托仍要能回滚
        $row = $this->row($delegationId) ?? throw self::missing();
        $pub = $this->lastPublish($delegationId);
        if ($pub === null || $pub->status !== 'PUBLISHED') {
            throw PartnerException::stateConflict((string) ($pub->status ?? 'NONE'), ['PUBLISHED'], '没有可回滚的发布');
        }
        if ($pub->rollback_until !== null && now()->greaterThan($pub->rollback_until)) {
            throw PartnerException::stateConflict('PUBLISHED', [], '已过回滚期限');
        }
        $d = $this->delegation($delegationId);
        $operator = $this->operator ?? (int) ($d->created_by ?? 0);
        $t = $this->up->createTask('delegation_rollback', 'sbx:rollback:'.$pub->id, ['publish_task_id' => (int) $pub->task_id, 'operator_user_id' => max(1, $operator)], $delegationId);
        $n = DB::table('sbx_publishes')->where('id', $pub->id)->where('status', 'PUBLISHED')
            ->update(['status' => 'ROLLING_BACK', 'rollback_task_id' => (int) $t['id'], 'rollback_by' => $operator ?: null, 'updated_at' => now()]);
        if ($n === 0) {
            throw PartnerException::stateConflict('ROLLING_BACK', ['PUBLISHED'], '回滚已在进行');
        }
        DB::table('sbx_sandboxes')->where('id', $row->id)->update(['state' => 'ROLLED_BACK', 'progress' => 0, 'error' => null, 'updated_at' => now()]);

        return ['task_id' => (int) $t['id']];
    }

    public function destroy(int $delegationId): void
    {
        $row = $this->row($delegationId);
        if ($row === null || $row->state === 'DESTROYED') {
            return;
        }
        if ($this->inFlight($delegationId) || $row->state === 'PUBLISHING') {
            throw PartnerException::stateConflict((string) $row->state, [], '发布或回滚正在进行，不能销毁沙箱');
        }
        if ($row->sandbox_company_id) {
            $this->up->destroySandboxCompany((int) $row->sandbox_company_id);
            // K 包：库删掉之后再收回 installer_rw 的逐库授权（失败只记日志：库已不存在、id 不复用，残留授权无实际读写面）
            foreach (['deleteBillingAlias' => 'billing', 'unmarkUsersSandbox' => 'users', 'revokeSandboxGrant' => 'installer'] as $m => $svc) {
                try {
                    $this->up->{$m}((int) $row->sandbox_company_id);
                } catch (Throwable $e) {
                    // 库已删，别名 / 标记残留不影响安全（标记残留只会让这家已销毁的企业继续拒绝建成员）
                    Log::warning('sandbox.destroy_cleanup_failed', ['delegation_id' => $delegationId, 'service' => $svc, 'error' => $e->getMessage()]);
                }
            }
        }
        DB::table('sbx_sandboxes')->where('id', $row->id)->update(['state' => 'DESTROYED', 'destroyed_at' => now(), 'updated_at' => now()]);
        if (Schema::hasColumn('dlg_delegations', 'sandbox_destroyed_at')) {
            DB::table('dlg_delegations')->where('id', $delegationId)->update(['sandbox_destroyed_at' => now(), 'sandbox_state' => 'DESTROYED']);
        }
        $this->emit('sandbox.destroyed', $delegationId, ['sandbox_company_id' => (int) $row->sandbox_company_id], 'sandbox.destroyed:'.$delegationId);
    }

    // ================================================================ 给前端 / 平台端 / 定时任务

    /** 审核页暂存发布选项（F 的 publish 只传 hidden_fields_mode / gray_release，逐字段覆盖与冲突处理从这里取） */
    public function stashPublishOptions(int $delegationId, int $submissionId, array $options, int $userId): void
    {
        $review = $this->readyReview($delegationId, $submissionId);
        DB::table('sbx_reviews')->where('id', $review->id)->update([
            'publish_options_json' => json_encode([
                'hidden_fields_mode' => ($options['hidden_fields_mode'] ?? 'hide') === 'remove' ? 'remove' : 'hide',
                'gray_release' => (bool) ($options['gray_release'] ?? true),
                'field_overrides' => array_filter((array) ($options['field_overrides'] ?? []), static fn ($v) => in_array($v, ['hide', 'remove'], true)),
                'conflict_resolutions' => array_filter((array) ($options['conflict_resolutions'] ?? []), static fn ($v) => in_array($v, ['overwrite', 'skip'], true)),
            ], JSON_UNESCAPED_UNICODE),
            'publish_requested_by' => $userId, 'updated_at' => now(),
        ]);
    }

    /** 审核页的差异（还在算就顺手同步一次） */
    public function review(int $delegationId, int $submissionId): array
    {
        $review = $this->reviewRow($delegationId, $submissionId, false) ?? throw self::missing('这次提交还没有差异');
        if ($review->status === 'PENDING' && $review->task_id) {
            $review = $this->applySnapshotTask($review, $this->safeTask((int) $review->task_id));
        }

        return $this->reviewShape($review);
    }

    public function refreshReview(int $delegationId, int $submissionId): array
    {
        $this->enabled();
        $row = $this->usable($delegationId);
        $review = $this->reviewRow($delegationId, $submissionId, false) ?? throw self::missing('这次提交还没有差异');
        if (DB::table('sbx_publishes')->where('delegation_id', $delegationId)->where('submission_id', $submissionId)->exists()) {
            throw PartnerException::stateConflict('PUBLISHED', [], '这次提交已经发布过，差异不再重算');
        }

        return $this->reviewShape($this->runSnapshot($row, $review));
    }

    public function latestPublish(int $delegationId): ?array
    {
        $pub = $this->lastPublish($delegationId);
        if ($pub === null) {
            return null;
        }
        $row = $this->row($delegationId);
        if ($row !== null && in_array($pub->status, self::IN_FLIGHT_PUBLISH, true)) {
            $this->sync($row);
            $pub = DB::table('sbx_publishes')->where('id', $pub->id)->first();
        }

        return $this->publishShape($pub);
    }

    /** 任务是不是这张委托单的（前端看日志前校验） */
    public function ownsTask(int $delegationId, int $taskId): bool
    {
        return DB::table('sbx_sandboxes')->where('delegation_id', $delegationId)->where('clone_task_id', $taskId)->exists()
            || DB::table('sbx_reviews')->where('delegation_id', $delegationId)->where('task_id', $taskId)->exists()
            || DB::table('sbx_publishes')->where('delegation_id', $delegationId)->where(fn ($q) => $q->where('task_id', $taskId)->orWhere('rollback_task_id', $taskId))->exists();
    }

    public function delegationOfTask(int $taskId): ?int
    {
        foreach ([['sbx_sandboxes', 'clone_task_id'], ['sbx_reviews', 'task_id'], ['sbx_publishes', 'task_id'], ['sbx_publishes', 'rollback_task_id']] as [$t, $c]) {
            $id = DB::table($t)->where($c, $taskId)->value('delegation_id');
            if ($id !== null) {
                return (int) $id;
            }
        }

        return null;
    }

    public function taskProgress(int $taskId, int $afterSeq): array
    {
        return $this->up->task($taskId, $afterSeq);
    }

    public function statusShape(int $delegationId): array
    {
        $row = $this->row($delegationId) ?? throw self::missing();
        $row = $this->sync($row);
        $taskId = $this->lastTaskId($delegationId, $row);
        $task = $taskId !== null ? $this->safeTask($taskId) : null;

        return [
            'state' => (string) $row->state, 'progress' => (int) $row->progress, 'error' => $row->error,
            'sandbox_company_id' => $row->sandbox_company_id !== null ? (int) $row->sandbox_company_id : null,
            'last_task' => $task !== null ? array_intersect_key($task, array_flip(['id', 'kind', 'status', 'progress', 'error'])) : null,
            'system_ids' => self::ints(Clock::decode($row->system_ids)),
            'reference_only_system_ids' => self::ints(Clock::decode($row->reference_only_system_ids)),
            'ready_at' => self::iso($row->ready_at ?? null), 'destroyed_at' => self::iso($row->destroyed_at ?? null),
        ];
    }

    /** 同步 installer 任务状态（克隆、发布、回滚）；对端不可用时原样返回，不抛错 */
    public function sync(object $row): object
    {
        try {
            if ($row->state === 'CREATING' && $row->clone_task_id) {
                $t = $this->up->task((int) $row->clone_task_id);
                $upd = ['progress' => max(5, min(99, (int) ($t['progress'] ?? 0))), 'updated_at' => now()];
                if (($t['status'] ?? '') === 'SUCCEEDED') {
                    $r = (array) ($t['result'] ?? []);
                    $upd = ['state' => 'READY', 'progress' => 100, 'ready_at' => now(), 'error' => null, 'updated_at' => now(),
                        'base_package' => json_encode($r['base_package'] ?? null), 'base_fingerprint' => mb_substr((string) ($r['base_fingerprint'] ?? ''), 0, 80) ?: null,
                        'reference_only_system_ids' => json_encode(self::ints($r['reference_only_system_ids'] ?? []))];
                    $this->emit('sandbox.ready', (int) $row->delegation_id, ['sandbox_company_id' => (int) $row->sandbox_company_id], 'sandbox.ready:'.$row->delegation_id.':'.$row->attempt);
                } elseif (in_array($t['status'] ?? '', self::TASK_FAILED, true)) {
                    $upd = ['state' => 'FAILED', 'error' => mb_substr('克隆失败：'.($t['error'] ?? $t['status']), 0, 500), 'updated_at' => now()];
                }
                DB::table('sbx_sandboxes')->where('id', $row->id)->where('state', 'CREATING')->update($upd);
            }
            if ($row->billing_alias_at === null && $row->sandbox_company_id && $row->state !== 'DESTROYED') {
                $this->ensureBillingAlias($row);
            }
            $pub = $this->lastPublish((int) $row->delegation_id);
            if ($pub !== null && $pub->status === 'PUBLISHING' && $pub->task_id) {
                $this->syncPublish($row, $pub, $this->up->task((int) $pub->task_id));
            } elseif ($pub !== null && $pub->status === 'ROLLING_BACK' && $pub->rollback_task_id) {
                $this->syncRollback($row, $pub, $this->up->task((int) $pub->rollback_task_id));
            }
        } catch (Throwable $e) {
            Log::info('sandbox.sync_skipped', ['delegation_id' => $row->delegation_id, 'error' => $e->getMessage()]);
        }

        return $this->row((int) $row->delegation_id) ?? $row;
    }

    /** 定时：同步在途任务；委托结束满 keep_days 天的沙箱销毁。@return array{synced:int, destroyed:int} */
    public function tick(): array
    {
        $synced = 0;
        $busy = DB::table('sbx_publishes')->whereIn('status', self::IN_FLIGHT_PUBLISH)->pluck('delegation_id')->all();
        foreach (DB::table('sbx_sandboxes')->where(fn ($q) => $q->whereIn('state', ['CREATING', 'PUBLISHING'])->orWhereIn('delegation_id', $busy ?: [0])
            ->orWhere(fn ($q2) => $q2->whereNull('billing_alias_at')->whereNotNull('sandbox_company_id')->where('state', '!=', 'DESTROYED')))->get() as $row) {
            $this->sync($row);
            $synced++;
        }

        $destroyed = 0;
        if (Schema::hasTable('dlg_delegations')) {
            $final = ['CANCELLED', 'DECLINED', 'EXPIRED', 'TERMINATED', 'CLOSED', 'COMPLETED'];
            $before = now()->subDays((int) config('sandbox.keep_days', 30));
            $due = DB::table('sbx_sandboxes as s')->join('dlg_delegations as d', 'd.id', '=', 's.delegation_id')
                ->where('s.state', '!=', 'DESTROYED')->whereIn('d.status', $final)
                ->whereRaw('COALESCE(d.closed_at, d.completed_at, d.terminated_at, d.updated_at) <= ?', [$before->format('Y-m-d H:i:s')])
                ->pluck('s.delegation_id')->all();
            foreach ($due as $dlg) {
                try {
                    $this->destroy((int) $dlg);
                    $destroyed++;
                } catch (Throwable $e) {
                    Log::warning('sandbox.reap_failed', ['delegation_id' => $dlg, 'error' => $e->getMessage()]);
                }
            }
        }

        return ['synced' => $synced, 'destroyed' => $destroyed];
    }

    /** 退出义务：身份申请退出时，在途的发布 / 回滚必须跑完（结果由 sync 结清） */
    public function registerExitObligations(int $membershipId): int
    {
        if ($membershipId <= 0 || ! Schema::hasTable('dlg_delegations')) {
            return 0;
        }
        $n = 0;
        $rows = DB::table('sbx_publishes as p')->join('dlg_delegations as d', 'd.id', '=', 'p.delegation_id')
            ->where('d.membership_id', $membershipId)->whereIn('p.status', self::IN_FLIGHT_PUBLISH)->get(['p.id', 'd.no']);
        foreach ($rows as $r) {
            app(PartnerLifecycle::class)->registerObligation($membershipId, 'SANDBOX', 'sbx:pub:'.$r->id, 'P5', '委托 '.$r->no.' 的沙箱发布 / 回滚正在进行');
            $n++;
        }

        return $n;
    }

    // ================================================================ 内部

    private function syncPublish(object $row, object $pub, array $t): void
    {
        $status = (string) ($t['status'] ?? '');
        $r = (array) ($t['result'] ?? []);
        $report = ['changes' => $r['changes'] ?? [], 'skipped' => $r['skipped'] ?? [], 'errors' => $r['errors'] ?? [], 'id_map' => $r['id_map'] ?? [],
            'incomplete' => (array) ($r['rollback']['incomplete'] ?? []), 'partial' => (bool) ($r['partial'] ?? false), 'task_status' => $status,
            // W1（G §5 ⑤）：reviewers = 只发布给审核人；super_admins = 没找到审核人，只发布给超管；off = 没开灰度
            'gray_audience' => $r['gray_audience'] ?? null, 'oss_copied' => (int) ($r['oss_copied'] ?? 0)];
        if ($status === 'SUCCEEDED') {
            $until = now()->addDays((int) config('sandbox.rollback_days', 14) + (int) config('delegation.gray_days', 7));
            $n = DB::table('sbx_publishes')->where('id', $pub->id)->where('status', 'PUBLISHING')->update(['status' => 'PUBLISHED', 'report_json' => json_encode($report, JSON_UNESCAPED_UNICODE), 'published_at' => now(), 'rollback_until' => $until, 'updated_at' => now()]);
            DB::table('sbx_sandboxes')->where('id', $row->id)->where('state', 'PUBLISHING')->update(['state' => 'PUBLISHED', 'progress' => 100, 'error' => null, 'updated_at' => now()]);
            if ($n > 0) {
                $this->emit('sandbox.published', (int) $row->delegation_id, ['publish_id' => (int) $pub->id, 'partial' => $report['partial']], 'sandbox.published:'.$pub->id);
                $this->resolveObligation((int) $row->delegation_id, (int) $pub->id);
            }
        } elseif (in_array($status, self::TASK_FAILED, true)) {
            $msg = $status === 'COMPENSATE_INCOMPLETE' ? '发布失败，自动回滚不完整（需平台处理残留）' : '发布失败，已自动回到发布前状态';
            $n = DB::table('sbx_publishes')->where('id', $pub->id)->where('status', 'PUBLISHING')->update(['status' => 'PUBLISH_FAILED', 'report_json' => json_encode($report, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            // 沙箱仍可用（回到 READY），F 看到 READY + error 转 PUBLISH_FAILED
            DB::table('sbx_sandboxes')->where('id', $row->id)->where('state', 'PUBLISHING')->update(['state' => 'READY', 'progress' => 0, 'error' => mb_substr($msg.'：'.($t['error'] ?? ''), 0, 500), 'updated_at' => now()]);
            if ($n > 0 && $status === 'COMPENSATE_INCOMPLETE') {
                // W1（G §5 ⑥）：自动回滚没撤干净的每一条进残留清理队列
                app(ResidualService::class)->harvest($pub, (int) $row->customer_company_id, 'publish_compensate', $r, '发布失败后自动回滚不完整：'.(string) ($t['error'] ?? ''));
            }
            if ($n > 0) {
                $this->emit('sandbox.publish_failed', (int) $row->delegation_id, ['publish_id' => (int) $pub->id, 'task_status' => $status], 'sandbox.publish_failed:'.$pub->id);
                $this->resolveObligation((int) $row->delegation_id, (int) $pub->id);
            }
        } else {
            DB::table('sbx_sandboxes')->where('id', $row->id)->update(['progress' => (int) ($t['progress'] ?? 0), 'updated_at' => now()]);
        }
    }

    private function syncRollback(object $row, object $pub, array $t): void
    {
        $status = (string) ($t['status'] ?? '');
        if ($status !== 'SUCCEEDED' && ! in_array($status, self::TASK_FAILED, true)) {
            DB::table('sbx_sandboxes')->where('id', $row->id)->update(['progress' => (int) ($t['progress'] ?? 0), 'updated_at' => now()]);

            return;
        }
        $r = (array) ($t['result'] ?? []);
        $report = Clock::decode($pub->report_json);
        $report['rollback'] = ['task_status' => $status, 'incomplete' => array_values(array_merge((array) ($r['rollback']['incomplete'] ?? []), array_map(static fn ($m) => '与发布前快照不一致：'.($m['key'] ?? ''), (array) ($r['mismatches'] ?? []))))];
        $ok = $status === 'SUCCEEDED';
        $n = DB::table('sbx_publishes')->where('id', $pub->id)->where('status', 'ROLLING_BACK')->update([
            'status' => $ok ? 'ROLLED_BACK' : 'ROLLBACK_INCOMPLETE', 'report_json' => json_encode($report, JSON_UNESCAPED_UNICODE), 'rolled_back_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sbx_sandboxes')->where('id', $row->id)->update(['progress' => 100, 'error' => $ok ? null : '回滚不完整，已列出残留项（需平台处理）', 'updated_at' => now()]);
        if ($n > 0 && ! $ok) {
            // W1（G §5 ①）：回滚撤不掉的、与快照不一致的进残留清理队列
            app(ResidualService::class)->harvest($pub, (int) $row->customer_company_id, 'rollback', $r, '回滚不完整：'.(string) ($t['error'] ?? ''));
        }
        if ($n > 0) {
            $this->emit($ok ? 'sandbox.rolled_back' : 'sandbox.rollback_incomplete', (int) $row->delegation_id, ['publish_id' => (int) $pub->id], 'sandbox.rollback:'.$pub->id);
            $this->resolveObligation((int) $row->delegation_id, (int) $pub->id);
        }
    }

    private function runSnapshot(object $row, object $review): object
    {
        $attempt = (int) $review->attempt + 1;
        DB::table('sbx_reviews')->where('id', $review->id)->update(['attempt' => $attempt, 'status' => 'PENDING', 'error' => null, 'updated_at' => now()]);
        try {
            $t = $this->up->createTask('delegation_snapshot', 'sbx:snap:'.$row->delegation_id.':'.$review->submission_id.':'.$attempt, [
                'origin_company_id' => (int) $row->customer_company_id, 'sandbox_company_id' => (int) $row->sandbox_company_id,
                'system_ids' => self::ints(Clock::decode($row->system_ids)), 'reference_only_system_ids' => self::ints(Clock::decode($row->reference_only_system_ids)),
                'base_package' => Clock::decode($row->base_package), 'submission_id' => (int) $review->submission_id,
            ], (int) $row->delegation_id, true);
        } catch (Throwable $e) {
            DB::table('sbx_reviews')->where('id', $review->id)->update(['status' => 'FAILED', 'error' => mb_substr($e->getMessage(), 0, 500), 'updated_at' => now()]);

            return DB::table('sbx_reviews')->where('id', $review->id)->first();
        }
        DB::table('sbx_reviews')->where('id', $review->id)->update(['task_id' => (int) $t['id']]);

        return $this->applySnapshotTask(DB::table('sbx_reviews')->where('id', $review->id)->first(), $t);
    }

    private function applySnapshotTask(object $review, ?array $t): object
    {
        if ($t === null) {
            return $review;
        }
        $status = (string) ($t['status'] ?? '');
        if ($status === 'SUCCEEDED') {
            $r = (array) ($t['result'] ?? []);
            DB::table('sbx_reviews')->where('id', $review->id)->update([
                'status' => 'READY', 'error' => null, 'summary_json' => json_encode($r['summary'] ?? [], JSON_UNESCAPED_UNICODE),
                'tree_json' => json_encode($r['tree'] ?? [], JSON_UNESCAPED_UNICODE), 'lint_json' => json_encode($r['lint'] ?? [], JSON_UNESCAPED_UNICODE),
                'quota_json' => json_encode($r['quota'] ?? [], JSON_UNESCAPED_UNICODE), 'submission_package' => json_encode($r['submission_package'] ?? null),
                'generated_at' => now(), 'updated_at' => now(),
            ]);
        } elseif (in_array($status, self::TASK_FAILED, true)) {
            DB::table('sbx_reviews')->where('id', $review->id)->update(['status' => 'FAILED', 'error' => mb_substr((string) ($t['error'] ?? $status), 0, 500), 'updated_at' => now()]);
        }

        return DB::table('sbx_reviews')->where('id', $review->id)->first();
    }

    private function reviewShape(object $review): array
    {
        $pkg = Clock::decode($review->submission_package);

        return [
            'diff_id' => (int) $review->id, 'delegation_id' => (int) $review->delegation_id, 'submission_id' => (int) $review->submission_id,
            'status' => (string) $review->status, 'error' => $review->error,
            'summary' => Clock::decode($review->summary_json) + ['added' => 0, 'modified' => 0, 'removed' => 0],
            'tree' => Clock::decode($review->tree_json), 'lint' => Clock::decode($review->lint_json),
            'package_hash' => $pkg['hash'] ?? null, 'generated_at' => self::iso($review->generated_at),
            'publish_options' => Clock::decode($review->publish_options_json) ?: null,
        ];
    }

    private function publishShape(object $pub): array
    {
        $report = Clock::decode($pub->report_json);
        $incomplete = array_values(array_merge((array) ($report['incomplete'] ?? []), (array) ($report['rollback']['incomplete'] ?? [])));

        return [
            'id' => (int) $pub->id, 'submission_id' => (int) $pub->submission_id, 'status' => (string) $pub->status,
            'task' => $pub->task_id ? ['id' => (int) $pub->task_id, 'kind' => 'delegation_publish'] : null,
            'rollback_task' => $pub->rollback_task_id ? ['id' => (int) $pub->rollback_task_id, 'kind' => 'delegation_rollback'] : null,
            'published_at' => self::iso($pub->published_at), 'rollback_until' => self::iso($pub->rollback_until),
            'can_rollback' => $pub->status === 'PUBLISHED' && ($pub->rollback_until === null || now()->lessThan($pub->rollback_until)),
            'report' => $report === [] ? null : [
                'changes' => array_values((array) ($report['changes'] ?? [])),
                'skipped' => array_values((array) ($report['skipped'] ?? [])),
                'incomplete' => $incomplete,
                'errors' => array_values(array_map(static fn ($e) => is_array($e) ? (($e['object_key'] ?? '').'：'.($e['message'] ?? '')) : (string) $e, (array) ($report['errors'] ?? []))),
                'gray_audience' => $report['gray_audience'] ?? null,
                'residuals_open' => (int) DB::table('sbx_residuals')->where('publish_id', $pub->id)->whereIn('status', ['OPEN', 'EXECUTING'])->count(),
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function quotaIssues(int $companyId, array $quota): array
    {
        $issues = [];
        $checks = [];
        if ((int) ($quota['new_systems'] ?? 0) > 0) {
            $checks[] = ['max_cube_systems', (int) $quota['new_systems'], '系统数'];
        }
        foreach ((array) ($quota['forms_per_system'] ?? []) as $sys => $n) {
            $checks[] = ['max_forms_per_system', (int) $n, '单系统表单数（'.$sys.'）'];
        }
        foreach ($checks as [$meter, $qty, $name]) {
            try {
                $r = $this->up->billingCheck($companyId, $meter, $qty);
            } catch (PartnerException $e) {
                // 计费不可用：预检不放行（宁可晚发布，不能超额）
                $issues[] = ['key' => $meter, 'name' => $name, 'code' => $e->errorCode, 'need' => $qty];

                continue;
            }
            if (array_key_exists('allowed', $r) && ! $r['allowed']) {
                $issues[] = ['key' => $meter, 'name' => $name, 'code' => (string) ($r['reason_code'] ?? 'QUOTA_EXCEEDED'),
                    'limit' => isset($r['limit']) ? (int) $r['limit'] : null, 'used' => isset($r['used']) ? (int) $r['used'] : null, 'need' => $qty];
            }
        }

        return $issues;
    }

    private function ensureBillingAlias(?object $row): void
    {
        if ($row === null || ! $row->sandbox_company_id || $row->billing_alias_at !== null) {
            return;
        }
        $d = $this->delegation((int) $row->delegation_id);
        // 流量类计量记到付款方（P5 §6）：AI 点数客户出 → 客户企业；默认伙伴出 → 伙伴企业
        $payer = strtoupper((string) ($d->ai_payer ?? 'PARTNER')) === 'CUSTOMER' ? (int) $row->customer_company_id : ((int) ($d->partner_company_id ?? 0) ?: (int) $row->customer_company_id);
        try {
            $this->up->putBillingAlias((int) $row->sandbox_company_id, (int) $row->customer_company_id, $payer, (int) $row->delegation_id);
            DB::table('sbx_sandboxes')->where('id', $row->id)->update(['billing_alias_at' => now()]);
        } catch (Throwable $e) {
            Log::warning('sandbox.billing_alias_failed', ['delegation_id' => $row->delegation_id, 'error' => $e->getMessage()]);
        }
    }

    private function resolveObligation(int $delegationId, int $publishId): void
    {
        $mid = Schema::hasTable('dlg_delegations') ? (int) DB::table('dlg_delegations')->where('id', $delegationId)->value('membership_id') : 0;
        if ($mid > 0) {
            try {
                app(PartnerLifecycle::class)->resolveObligationByRef($mid, 'SANDBOX', 'sbx:pub:'.$publishId, '沙箱发布 / 回滚已结束');
            } catch (Throwable $e) {
                Log::info('sandbox.obligation_resolve_skipped', ['delegation_id' => $delegationId, 'error' => $e->getMessage()]);
            }
        }
    }

    private function emit(string $type, int $delegationId, array $payload, string $uid): void
    {
        try {
            PartnerEvents::emit($type, ['delegation_id' => $delegationId] + $payload, $uid);
        } catch (Throwable $e) {
            Log::info('sandbox.emit_failed', ['type' => $type, 'error' => $e->getMessage()]);
        }
    }

    private function lastTaskId(int $delegationId, object $row): ?int
    {
        $pub = $this->lastPublish($delegationId);
        $ids = array_filter([(int) $row->clone_task_id, (int) ($pub->task_id ?? 0), (int) ($pub->rollback_task_id ?? 0)]);

        return $ids === [] ? null : max($ids);
    }

    private function safeTask(int $taskId): ?array
    {
        try {
            return $this->up->task($taskId);
        } catch (Throwable) {
            return null;
        }
    }

    private function enabled(): void
    {
        if (! (bool) config('partner.sandbox_enabled', false)) {
            throw PartnerException::featureDisabled('sandbox');
        }
    }

    private function row(int $delegationId): ?object
    {
        return DB::table('sbx_sandboxes')->where('delegation_id', $delegationId)->first();
    }

    /** 沙箱必须已就绪（克隆完成、有基线包） */
    private function usable(int $delegationId): object
    {
        $row = $this->row($delegationId) ?? throw self::missing();
        if (in_array($row->state, ['CREATING', 'FAILED', 'DESTROYED'], true) || $row->base_package === null) {
            throw PartnerException::stateConflict((string) $row->state, ['READY', 'PUBLISHED', 'ROLLED_BACK'], '沙箱还没有就绪');
        }

        return $row;
    }

    private function inFlight(int $delegationId): bool
    {
        return DB::table('sbx_publishes')->where('delegation_id', $delegationId)->whereIn('status', self::IN_FLIGHT_PUBLISH)->exists();
    }

    private function lastPublish(int $delegationId): ?object
    {
        return DB::table('sbx_publishes')->where('delegation_id', $delegationId)->orderByDesc('id')->first();
    }

    private function reviewRow(int $delegationId, int $submissionId, bool $create): ?object
    {
        if ($create) {
            DB::table('sbx_reviews')->insertOrIgnore(['delegation_id' => $delegationId, 'submission_id' => $submissionId, 'status' => 'PENDING', 'created_at' => now(), 'updated_at' => now()]);
        }

        return DB::table('sbx_reviews')->where('delegation_id', $delegationId)->where('submission_id', $submissionId)->first();
    }

    private function readyReview(int $delegationId, int $submissionId): object
    {
        $review = $this->reviewRow($delegationId, $submissionId, false);
        if ($review === null || $review->status !== 'READY' || $review->submission_package === null) {
            throw PartnerException::stateConflict((string) ($review->status ?? 'NONE'), ['READY'], '这次提交的差异还没有算好');
        }

        return $review;
    }

    private function delegation(int $delegationId): ?object
    {
        return Schema::hasTable('dlg_delegations') ? DB::table('dlg_delegations')->where('id', $delegationId)->first() : null;
    }

    private static function missing(string $message = '这张委托单没有沙箱'): PartnerException
    {
        return new PartnerException('NOT_FOUND', $message, 404);
    }

    private static function iso(mixed $v): ?string
    {
        return $v === null || $v === '' ? null : \Carbon\CarbonImmutable::parse((string) $v, 'Asia/Shanghai')->toIso8601String();
    }

    /** @return list<int> */
    private static function ints(mixed $v): array
    {
        $out = array_values(array_unique(array_filter(array_map('intval', is_array($v) ? $v : []), static fn (int $x) => $x > 0)));
        sort($out);

        return $out;
    }
}
