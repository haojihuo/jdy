<?php

namespace App\Market\Services;

use App\Market\Support\MarketClient;
use App\Market\Tasks\ChecksUsage;
use App\Market\Support\SandboxRegistry;
use App\Models\Task;
use App\Support\InstallerException;
use App\Tasks\Dispatcher;
use App\Tasks\TaskRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * 市场任务的建、查、重试（契约 §5.3 market → installer）。任务行沿用 W1 的 installer_tasks（通道、企业锁、worker 都是 W1 的机制），
 * 市场字段写 ins_task_ext。建任务不经 W1 的 TaskController，因为要：
 *   ① 在入表前同步核对一次性安装令牌（fail-closed：market 不可用就 503，不留半截任务）；
 *   ② 试装 / 审核沙箱的 install 走 review 通道（MS2 Trial：同一 install 处理器，lane 按 payload.sandbox 改成 review）；
 *   ③ 幂等键加 mkt: 前缀，不和 partner-service 的键撞。
 */
final class MarketTasks
{
    public const KINDS = ['package_export', 'package_verify', 'smoke_install', 'upgrade_drill', 'package_sign', 'install', 'bundle_install', 'upgrade',
        'upgrade_rollback', 'repair', 'uninstall', 'license_enforce', 'data_export'];

    /** 需要安装令牌的任务（企业真实安装 / 升级；审核沙箱与试装除外） */
    private const TOKEN_KINDS = ['install', 'bundle_install', 'upgrade'];

    /** 针对已有安装实例的任务 */
    private const INSTANCE_KINDS = ['upgrade', 'upgrade_rollback', 'repair', 'uninstall', 'data_export'];

    public function __construct(
        private readonly TaskRegistry $registry,
        private readonly Dispatcher $dispatcher,
        private readonly MarketClient $market,
        private readonly SandboxRegistry $sandboxes,
        private readonly Installations $installations,
    ) {}

    /** @return array{task: Task, replayed: bool} */
    public function create(array $b): array
    {
        $kind = (string) ($b['task_type'] ?? '');
        if (! in_array($kind, self::KINDS, true)) {
            throw new InstallerException('VALIDATION_FAILED', '不支持的任务类型', 422, ['errors' => ['task_type' => self::KINDS]]);
        }
        $idem = (string) ($b['idempotency_key'] ?? '');
        if ($idem === '' || strlen($idem) > 120) {
            throw new InstallerException('VALIDATION_FAILED', '缺少幂等键', 422, ['errors' => ['idempotency_key' => ['必填，≤120']]]);
        }
        $key = 'mkt:'.$idem;
        if ($t = Task::query()->where('idempotency_key', $key)->first()) {
            return ['task' => $t, 'replayed' => true];
        }
        $company = (int) ($b['company_id'] ?? 0);
        $payload = (array) ($b['payload'] ?? []);
        $review = in_array($kind, ['package_export', 'package_verify', 'smoke_install', 'upgrade_drill', 'package_sign'], true);
        if ($company <= 0 && ! in_array($kind, ['package_verify', 'package_sign', 'smoke_install', 'upgrade_drill'], true)) {
            throw new InstallerException('VALIDATION_FAILED', '缺少企业', 422, ['errors' => ['company_id' => ['必填']]]);
        }
        $lane = $this->registry->lane($kind);
        if ($kind === 'install' && (! empty($payload['demo']) || ! empty($payload['readonly']) || ($payload['lane'] ?? null) === 'review')) {
            // MS2 试装：demo / readonly / lane=review 一律按沙箱安装处理（只读演示：停用外发、不开定时、实例只许卸载）
            $payload['sandbox'] = true;
            $payload['demo'] = (bool) ($payload['demo'] ?? false);
            $payload['readonly'] = (bool) ($payload['readonly'] ?? false);
        }
        unset($payload['lane']);
        $sandbox = (bool) ($payload['sandbox'] ?? false);
        $token = null;

        if ($kind === 'install' && $sandbox) {
            // 试装 / 审核沙箱：只能装进登记在册的沙箱企业，走 review 通道；没有授权时不要安装令牌，带了令牌（MS2 试装发的 DEMO 授权）照核
            if (! $this->sandboxes->isSandbox($company)) {
                throw new InstallerException('STAFF_FORBIDDEN', 'sandbox 安装只能指向沙箱企业', 403);
            }
            $lane = 'review';
            if (! empty($payload['install_token'])) {
                $token = $this->verifyTokens($kind, $company, $b, $payload);
            }
        } elseif (in_array($kind, self::TOKEN_KINDS, true) && ! ($kind === 'upgrade' && empty($payload['install_token']) && ! empty($payload['preview']))) {
            $token = $this->verifyTokens($kind, $company, $b, $payload);
        }
        if (in_array($kind, self::INSTANCE_KINDS, true)) {
            $inst = $this->installations->forCompany((int) ($payload['installation_id'] ?? 0), $company);
            if (! empty($inst->readonly) && $kind !== 'uninstall') {
                throw new InstallerException('READONLY_DEMO', '只读演示实例只能卸载', 409);
            }
        }
        if ($kind === 'license_enforce') {
            foreach ((array) ($payload['installation_ids'] ?? []) as $iid) {
                $this->installations->forCompany((int) $iid, $company);
            }
        }
        unset($payload['install_token']);
        if (isset($payload['children']) && is_array($payload['children'])) {
            foreach ($payload['children'] as $i => $c) {
                unset($payload['children'][$i]['install_token']); // 令牌一次性、已核过，不留在任务表里
            }
        }
        $payload['company_id'] = $company;
        foreach (['license_id', 'version_id', 'package_sha256'] as $k) {
            if (isset($b[$k]) && $b[$k] !== null && ! isset($payload[$k])) {
                $payload[$k] = $b[$k];
            }
        }
        if ($token !== null && $kind !== 'bundle_install') {
            // 令牌说了算：包、版本、授权、模式以 market 核过的为准（防止调用方传错 / 被改）
            $payload['package_sha256'] = $token['package_sha256'];
            $payload['version_id'] = $token['version_id'];
            $payload['license_id'] = $token['license_id'];
            $payload['mode'] = $token['mode'];
        }
        $handler = $this->registry->handler($kind);
        $payload = $handler->validate($payload);
        if ($handler instanceof ChecksUsage && ! $sandbox && empty($payload['preview'])) {
            $handler->checkUsage($payload); // 装不下当场就说，不用等任务跑起来；任务里拿到企业锁后还会再查一次
        }

        try {
            $task = DB::transaction(function () use ($kind, $lane, $key, $company, $payload, $b, $token) {
                $t = Task::query()->create([
                    'kind' => $kind, 'lane' => $lane, 'status' => 'PENDING', 'idempotency_key' => $key,
                    'lock_company_id' => $this->registry->writeCompanyId($kind, $payload),
                    'company_id' => $company, 'sandbox_company_id' => ! empty($payload['sandbox']) ? $company : 0, 'delegation_id' => 0,
                    'payload' => $payload, 'requested_by' => 'market-service',
                ]);
                DB::table('ins_task_ext')->insert(['task_id' => $t->id, 'task_type' => $kind, 'company_id' => $company,
                    'license_id' => $payload['license_id'] ?? null, 'version_id' => $payload['version_id'] ?? null, 'package_sha256' => $payload['package_sha256'] ?? null,
                    'installation_id' => isset($payload['installation_id']) ? (int) $payload['installation_id'] : null,
                    'parent_task_id' => isset($b['parent_task_id']) ? (int) $b['parent_task_id'] : null,
                    'token_json' => $token !== null ? json_encode($token) : null, 'created_at' => now(), 'updated_at' => now()]);

                return $t;
            });
        } catch (QueryException) {
            return ['task' => Task::query()->where('idempotency_key', $key)->firstOrFail(), 'replayed' => true];
        }
        $this->dispatcher->kick($lane);

        return ['task' => $task->refresh(), 'replayed' => false];
    }

    /** 一次性安装令牌：建任务时核一次，结果存 ins_task_ext.token_json（重试不再核；令牌已用掉） */
    private function verifyTokens(string $kind, int $company, array $b, array $payload): array
    {
        $one = function (?string $tok, ?int $licenseId, ?string $sha) use ($company): array {
            if ($tok === null || $tok === '') {
                throw new InstallerException('VALIDATION_FAILED', '缺少安装令牌', 422, ['errors' => ['install_token' => ['必填']]]);
            }
            $v = $this->market->verifyToken($tok);
            if ($v['company_id'] !== $company || ($licenseId !== null && $licenseId > 0 && $v['license_id'] !== $licenseId) || ($sha !== null && $sha !== '' && $v['package_sha256'] !== $sha)) {
                throw new InstallerException('STAFF_FORBIDDEN', '安装令牌与企业 / 授权 / 包不符', 403);
            }

            return $v;
        };
        if ($kind === 'bundle_install') {
            $out = [];
            foreach ((array) ($payload['children'] ?? []) as $c) {
                $out[(string) ($c['license_id'] ?? '')] = $one($c['install_token'] ?? null, (int) ($c['license_id'] ?? 0), (string) ($c['package_sha256'] ?? ''));
            }
            if ($out === []) {
                throw new InstallerException('VALIDATION_FAILED', '组合安装没有子项', 422);
            }

            return ['children' => $out];
        }

        return $one($payload['install_token'] ?? null, isset($b['license_id']) ? (int) $b['license_id'] : null, isset($b['package_sha256']) ? (string) $b['package_sha256'] : null);
    }

    /** 树形进度（MZ14：market 代理给企业端）：任务 + 步骤 + 增量日志 + 组合子项 */
    public function detail(Task $t, int $afterSeq): array
    {
        $logs = DB::table('installer_task_logs')->where('task_id', $t->id)->where('seq', '>', $afterSeq)->orderBy('seq')->limit(500)->get()
            ->map(fn ($l) => ['seq' => (int) $l->seq, 'level' => $l->level, 'step' => $l->step, 'msg' => $l->msg, 'at' => (string) $l->created_at])->all();
        $ext = DB::table('ins_task_ext')->where('task_id', $t->id)->first();
        $steps = DB::table('ins_task_steps')->where('task_id', $t->id)->orderBy('id')->get()
            ->map(fn ($s) => ['key' => $s->step_key, 'status' => $s->status, 'detail' => json_decode((string) $s->detail_json, true), 'started_at' => (string) $s->started_at, 'finished_at' => $s->finished_at ? (string) $s->finished_at : null])->all();
        $result = (array) ($t->result ?? []);
        unset($result['journal']);

        return [
            'task_id' => (string) $t->id, 'task_type' => $t->kind, 'lane' => $t->lane, 'status' => $t->status, 'progress' => (int) $t->progress, 'error' => $t->error,
            'company_id' => (int) $t->company_id, 'installation_id' => $ext?->installation_id !== null && $ext?->installation_id !== '' ? (string) $ext->installation_id : ($result['installation_id'] ?? null),
            'license_id' => $ext?->license_id, 'steps' => $steps, 'children' => array_values((array) ($result['children'] ?? [])),
            'logs' => $logs, 'next_seq' => $logs === [] ? $afterSeq : (int) end($logs)['seq'], 'result' => $result, 'attempts' => (int) $t->attempts,
            'created_at' => optional($t->created_at)->toIso8601String(), 'finished_at' => optional($t->finished_at)->toIso8601String(),
        ];
    }

    /**
     * 重试：失败的任务按原规格新建一条（幂等键 retry:<原任务>:<次数>）；令牌已核过，沿用 token_json。
     * 部分成功（PARTIAL）的安装重试 = repair（只补建缺失对象）。
     * 组合安装重试只装没装上的子项（已装好的再装一遍会多出一套系统），已装好的放进 installed_children 供依赖它的子项找目标。
     * 上一次重试还在跑 / 已经成功：直接还回那一条，不再新建（调用方请求超时后会再调一次）。
     */
    public function retry(Task $t): Task
    {
        $result = (array) ($t->result ?? []);
        if (! in_array($t->status, ['FAILED', 'COMPENSATED', 'COMPENSATE_INCOMPLETE', 'CANCELLED'], true) && ($result['outcome'] ?? '') !== 'partial') {
            throw new InstallerException('STATE_CONFLICT', '只有失败或部分成功的任务能重试', 409, ['state' => $t->status, 'allowed' => ['FAILED', 'COMPENSATED', 'COMPENSATE_INCOMPLETE', 'CANCELLED']]);
        }
        $ext = DB::table('ins_task_ext')->where('task_id', $t->id)->first();
        $kind = $t->kind;
        $payload = (array) $t->payload;
        if (($result['outcome'] ?? '') === 'partial' && in_array($kind, ['install', 'bundle_install'], true) && ! empty($result['installation_id'])) {
            $kind = 'repair';
            $payload = ['company_id' => (int) $t->company_id, 'installation_id' => (int) $result['installation_id'], 'operator_id' => (int) ($payload['operator_id'] ?? 0)];
        }
        if ($kind === 'bundle_install') {
            $kept = [];
            $partial = null;
            foreach ((array) ($result['children'] ?? []) as $c) {
                if (in_array($c['status'] ?? '', ['succeeded', 'partial'], true) && ! empty($c['installation_id'])) {
                    $kept[(string) $c['license_id']] = (int) $c['installation_id'];
                    $partial ??= $c['status'] === 'partial' ? (int) $c['installation_id'] : null;
                }
            }
            $left = array_values(array_filter((array) ($payload['children'] ?? []), static fn ($c) => ! isset($kept[(string) ($c['license_id'] ?? '')])));
            if ($left === [] && $partial !== null) {
                $kind = 'repair';
                $payload = ['company_id' => (int) $t->company_id, 'installation_id' => $partial, 'operator_id' => (int) ($payload['operator_id'] ?? 0)];
            } elseif ($left !== []) {
                $payload['children'] = $left;
                $payload['installed_children'] = $kept + (array) ($payload['installed_children'] ?? []);
            }
        }
        $prev = Task::query()->where('idempotency_key', 'like', 'mkt:retry:'.$t->id.':%')->orderByDesc('id')->first();
        if ($prev !== null && (in_array($prev->status, ['PENDING', 'RUNNING', 'COMPENSATING'], true)
            || ($prev->status === 'SUCCEEDED' && (((array) $prev->result)['outcome'] ?? '') !== 'partial'))) {
            return $prev;
        }
        $n = DB::table('installer_tasks')->where('idempotency_key', 'like', 'mkt:retry:'.$t->id.':%')->count() + 1;
        $key = 'mkt:retry:'.$t->id.':'.$n;
        $lane = $kind === $t->kind ? (string) $t->lane : $this->registry->lane($kind);
        // 组合里某个子项的补装：任务归那个子项的授权（组合任务自己记的是父授权）
        $license = $kind === 'repair' ? ($this->installations->find((int) $payload['installation_id'])?->license_id ?? $ext?->license_id) : $ext?->license_id;
        $new = DB::transaction(function () use ($kind, $lane, $key, $t, $payload, $ext, $license) {
            $task = Task::query()->create(['kind' => $kind, 'lane' => $lane, 'status' => 'PENDING', 'idempotency_key' => $key,
                'lock_company_id' => $this->registry->writeCompanyId($kind, $payload), 'company_id' => (int) $t->company_id,
                'sandbox_company_id' => (int) $t->sandbox_company_id, 'delegation_id' => 0, 'payload' => $payload, 'requested_by' => 'market-service']);
            DB::table('ins_task_ext')->insert(['task_id' => $task->id, 'task_type' => $kind, 'company_id' => (int) $t->company_id,
                'license_id' => $license, 'version_id' => $ext?->version_id, 'package_sha256' => $ext?->package_sha256,
                'installation_id' => $kind === 'repair' ? (int) $payload['installation_id'] : $ext?->installation_id, 'parent_task_id' => null,
                'child_key' => 'retry-of:'.$t->id, 'token_json' => $ext?->token_json, 'created_at' => now(), 'updated_at' => now()]);

            return $task;
        });
        $this->dispatcher->kick($lane);

        return $new;
    }
}
