<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Jdy2OpsConfigChange as Change;
use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\ConfigChangeCatalog;
use App\Support\Jdy2\Jdy2LogSpool;
use App\Support\Jdy2\Jdy2OpsActor;
use App\Support\Jdy2\Jdy2OpsSecondFactor;
use App\Support\Jdy2\OpsStaff;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 平台后台 Y5：配置变更单（overlay 新增文件；A4 §2.4 B 类 / C9，契约 product/24 Y5、F2、F4、F7；双审接口形状同 admin-handoff/X4-双审组件.md）。
 *
 *   GET  /api/v1/ops/config-changes/catalog            可改键（登记表白名单 × 写死策略）+ 当前值 + 开关 / 2FA 状态
 *   GET  /api/v1/ops/config-changes?status=pending|open|history|all&limit=50
 *   GET  /api/v1/ops/config-changes/{id}
 *   POST /api/v1/ops/config-changes                    提交 {key, value, reason}（L3：要 2FA）
 *   POST /api/v1/ops/config-changes/{id}/approve       复核通过 {note?}（L3：要 2FA；需两位不同员工，且都不是提交人）
 *   POST /api/v1/ops/config-changes/{id}/reject        拒绝 {reason}（非提交人）
 *   POST /api/v1/ops/config-changes/{id}/withdraw      撤回 {reason?}（只提交人；pending / approved 可撤）
 *
 * 状态：pending →（第 2 位复核通过）approved「待执行」→ root 执行器 running → succeeded / failed；rejected / withdrawn / expired 为结单。
 * 网关只写单子，**不碰 jdy2.conf、不跑任何脚本**：执行全在 root 的 server/37-config-executor.sh（只认登记表白名单，库里的一切当不可信输入）。
 * 身份：Jdy2PlatformRouteGuard 的 ops/config* 规则（platform_admin）先拦；控制器再判一次；Y1 上线后由 ops.perm 按权限点
 * ops:system:change:view / create / approve 判（config/jdy2_ops_perm.php，写请求 stepup=always）。
 */
class Jdy2ConfigChangeController extends Controller
{
    public function catalog(Request $request): JsonResponse
    {
        if (($deny = $this->deny($request)) !== null) {
            return $deny;
        }
        $current = ConfigChangeCatalog::currentValues();
        $open = Change::query()->whereNotNull('open_key')->pluck('id', 'open_key')->all();
        $items = [];
        foreach (ConfigChangeCatalog::all() as $key => $item) {
            $items[] = $item + [
                'current' => $current[$key] ?? ['state' => 'UNKNOWN', 'value' => null],
                'open_change_id' => isset($open[$key]) ? (int) $open[$key] : null,
            ];
        }

        return $this->ok([
            'enabled' => true,
            'executor_enabled' => (bool) config('jdy2_config_changes.executor_enabled', false),
            'required_approvals' => Change::REQUIRED_APPROVALS,
            'approve_ttl_hours' => (int) config('jdy2_config_changes.approve_ttl_hours', 24),
            'second_factor_header' => (string) config('jdy2_config_changes.second_factor.header', 'X-Ops-Verify-Token'),
            'second_factor_ready' => Jdy2OpsSecondFactor::ready($request),
            'snapshot_fresh' => $current !== [],
            'keys' => $items,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        if (($deny = $this->deny($request)) !== null) {
            return $deny;
        }
        $status = (string) $request->query('status', 'all');
        $limit = max(1, min(100, (int) $request->query('limit', 50)));
        $q = Change::query()->orderByDesc('id');
        match ($status) {
            'pending' => $q->where('status', 'pending'),
            'open' => $q->whereIn('status', Change::OPEN),
            'history' => $q->whereNotIn('status', ['pending']),
            default => null,
        };
        $actor = Jdy2OpsActor::of($request);
        $items = $q->limit($limit)->get()->map(fn (Change $c) => $this->present($c, $actor))->all();

        return $this->ok(['items' => $items, 'pending_count' => Change::query()->where('status', 'pending')->count()]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        if (($deny = $this->deny($request)) !== null) {
            return $deny;
        }
        $c = $this->find($id);

        return $c === null ? $this->err(404, 'CHANGE_NOT_FOUND', '没有这张变更单') : $this->ok($this->present($c, Jdy2OpsActor::of($request)));
    }

    public function store(Request $request): JsonResponse
    {
        if (($deny = $this->deny($request)) !== null) {
            return $deny;
        }
        if (! (bool) config('jdy2_config_changes.executor_enabled', false)) {
            return $this->err(409, 'EXECUTOR_DISABLED', '配置执行器未开启（OPS_CONFIG_EXECUTOR_ENABLED=false），暂不能提交变更单');
        }
        $key = $request->input('key');
        $value = $request->input('value');
        $reason = $request->input('reason');
        if (! is_string($key) || ! is_string($value) || ! is_string($reason)) {
            return $this->err(422, 'INVALID_INPUT', 'key、value、reason 都必须是字符串');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $reason) === 1) {
            return $this->err(422, 'REASON_REQUIRED', '请填写变更原因（5–500 字）');
        }
        $item = ConfigChangeCatalog::all()[$key] ?? null;
        if ($item === null) {
            return $this->err(422, 'KEY_NOT_ALLOWED', '这个配置项不在可在线修改的白名单里');
        }
        if (! in_array($value, $item['values'], true)) {
            return $this->err(422, 'VALUE_NOT_ALLOWED', '新值只能从给定选项里选');
        }
        $cur = ConfigChangeCatalog::currentValues()[$key] ?? ['state' => 'UNKNOWN', 'value' => null];
        if ($cur['state'] === 'SET' && $cur['value'] === $value) {
            return $this->err(422, 'NO_CHANGE', '新值与当前值相同');
        }
        $actor = Jdy2OpsActor::of($request);
        if (($why = OpsStaff::refusal(null, $actor['user_id'])) !== null) {
            return $this->err(409, ...$why);
        }
        $tfa = Jdy2OpsSecondFactor::check($request, $actor['staff_id']);
        if (! $tfa['ok']) {
            return $this->err(403, $tfa['code'], $tfa['message']);
        }
        if (Change::query()->where('open_key', $key)->exists()) {
            return $this->err(409, 'CHANGE_PENDING', '这个配置项已有一张未完成的变更单');
        }
        $now = $this->now();
        try {
            $c = Change::query()->create([
                'config_key' => $key,
                'module_id' => $item['module_id'],
                'label' => $item['label'],
                'new_value' => $value,
                'old_state' => $cur['state'],
                'old_value' => $cur['value'],
                'script' => $item['script'],
                'level' => 'L3',
                'reason' => $reason,
                'status' => 'pending',
                'open_key' => $key,
                'requested_by' => $actor['staff_id'],
                'requested_user' => $actor['user_id'],
                'requested_name' => $actor['name'],
                'requested_at' => $now,
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (QueryException) {
            return $this->err(409, 'CHANGE_PENDING', '这个配置项已有一张未完成的变更单');
        }
        $this->audit($request, $c, 'submit', $actor, $reason);

        return $this->ok($this->present($c->refresh(), $actor), 201);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        if (($deny = $this->deny($request)) !== null) {
            return $deny;
        }
        if (! (bool) config('jdy2_config_changes.executor_enabled', false)) {
            return $this->err(409, 'EXECUTOR_DISABLED', '配置执行器未开启，暂不能复核通过');
        }
        $note = $request->input('note');
        if ($note !== null && (! is_string($note) || mb_strlen($note) > 500)) {
            return $this->err(422, 'INVALID_INPUT', '说明最多 500 字');
        }
        $actor = Jdy2OpsActor::of($request);
        $pre = $this->find($id);
        if ($pre === null) {
            return $this->err(404, 'CHANGE_NOT_FOUND', '没有这张变更单');
        }
        // 先判职责分离再要 2FA（自己的单子不必先验证一遍才被拒）
        if ($this->isRequester($pre, $actor)) {
            return $this->err(403, 'TWO_PERSON_REQUIRED', '不能复核自己提交的变更单，请另外两位平台员工复核');
        }
        if (($why = OpsStaff::refusal((int) $pre->requested_user, $actor['user_id'])) !== null) {
            return $this->err(409, ...$why);
        }
        $tfa = Jdy2OpsSecondFactor::check($request, $actor['staff_id']);
        if (! $tfa['ok']) {
            return $this->err(403, $tfa['code'], $tfa['message']);
        }
        $cur = ConfigChangeCatalog::currentValues()[$pre->config_key] ?? null;
        $result = DB::transaction(function () use ($pre, $actor, $note, $cur) {
            /** @var Change|null $c */
            $c = Change::query()->whereKey($pre->id)->lockForUpdate()->first();
            if ($c === null) {
                return [404, 'CHANGE_NOT_FOUND', '没有这张变更单'];
            }
            if ($c->status !== 'pending') {
                return [409, 'CHANGE_NOT_PENDING', '这张变更单已不在待复核状态'];
            }
            if ($this->isRequester($c, $actor)) {
                return [403, 'TWO_PERSON_REQUIRED', '不能复核自己提交的变更单'];
            }
            if ($c->review1_by !== null && Jdy2OpsActor::same((int) $c->review1_by, (int) $c->review1_user, $actor)) {
                return [403, 'ALREADY_REVIEWED', '你已复核过这张单，需要另一位员工做第二次复核'];
            }
            if ($c->review1_by !== null && OpsStaff::refusal((int) $c->review1_user, $actor['user_id']) !== null) {
                return [409, 'REVIEWER_NOT_REGISTERED', '第一位复核人的账号没有登记为平台员工，这张单不能通过。请先到员工管理里登记他，或者拒绝后重新提交'];
            }
            // 基线：提交时记下的值与现在的快照对不上（期间被 SSH 改过）→ 409，单子保持 pending，由复核人拒绝后重提
            if ($cur !== null && $c->old_state !== 'UNKNOWN' && $cur['state'] !== 'UNKNOWN'
                && ($cur['state'] !== $c->old_state || ($cur['state'] === 'SET' && $cur['value'] !== $c->old_value))) {
                return [409, 'STALE_VERSION', '提交后这个配置项已被改过，请拒绝本单并重新提交'];
            }
            $now = $this->now();
            $slot = $c->review1_by === null ? 'review1' : 'review2';
            $c->forceFill([
                $slot.'_by' => $actor['staff_id'],
                $slot.'_user' => $actor['user_id'],
                $slot.'_name' => $actor['name'],
                $slot.'_at' => $now,
                $slot.'_note' => is_string($note) && trim($note) !== '' ? trim($note) : null,
                'version' => $c->version + 1,
                'updated_at' => $now,
            ]);
            if ($slot === 'review2') {
                $c->status = 'approved';
                $c->approved_at = $now;
            }
            $c->save();

            return $c;
        });
        if (is_array($result)) {
            return $this->err(...$result);
        }
        $this->audit($request, $result, $result->status === 'approved' ? 'approve_final' : 'approve', $actor, is_string($note) ? $note : null);

        return $this->ok($this->present($result, $actor));
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        if (($deny = $this->deny($request)) !== null) {
            return $deny;
        }
        $reason = $request->input('reason');
        if (! is_string($reason) || trim($reason) === '' || mb_strlen($reason) > 500) {
            return $this->err(422, 'REASON_REQUIRED', '拒绝必须写原因（≤500 字）');
        }
        $actor = Jdy2OpsActor::of($request);

        return $this->close($request, $id, $actor, 'rejected', trim($reason), function (Change $c) use ($actor) {
            return $this->isRequester($c, $actor) ? [403, 'NOT_REVIEWER', '提交人请用「撤回」'] : null;
        });
    }

    public function withdraw(Request $request, string $id): JsonResponse
    {
        if (($deny = $this->deny($request)) !== null) {
            return $deny;
        }
        $reason = $request->input('reason');
        if ($reason !== null && (! is_string($reason) || mb_strlen($reason) > 500)) {
            return $this->err(422, 'INVALID_INPUT', '原因最多 500 字');
        }
        $actor = Jdy2OpsActor::of($request);

        return $this->close($request, $id, $actor, 'withdrawn', is_string($reason) ? trim($reason) : null, function (Change $c) use ($actor) {
            return $this->isRequester($c, $actor) ? null : [403, 'NOT_REQUESTER', '只有提交人能撤回'];
        });
    }

    // ------------------------------------------------------------------------------------------------

    /** @param callable(Change): ?array $guard */
    private function close(Request $request, string $id, array $actor, string $to, ?string $reason, callable $guard): JsonResponse
    {
        if ($this->find($id) === null) {
            return $this->err(404, 'CHANGE_NOT_FOUND', '没有这张变更单');
        }
        $result = DB::transaction(function () use ($id, $actor, $to, $reason, $guard) {
            /** @var Change|null $c */
            $c = Change::query()->whereKey((int) $id)->lockForUpdate()->first();
            if ($c === null) {
                return [404, 'CHANGE_NOT_FOUND', '没有这张变更单'];
            }
            if (! in_array($c->status, ['pending', 'approved'], true)) {
                return [409, 'CHANGE_NOT_PENDING', $c->status === 'running' ? '执行器正在执行，不能再撤回 / 拒绝' : '这张变更单已结束'];
            }
            if (($g = $guard($c)) !== null) {
                return $g;
            }
            $now = $this->now();
            $c->forceFill([
                'status' => $to,
                'open_key' => null,
                'closed_by' => $actor['staff_id'],
                'closed_name' => $actor['name'],
                'closed_at' => $now,
                'close_reason' => $reason !== '' ? $reason : null,
                'version' => $c->version + 1,
                'updated_at' => $now,
            ])->save();

            return $c;
        });
        if (is_array($result)) {
            return $this->err(...$result);
        }
        $this->audit($request, $result, $to === 'rejected' ? 'reject' : 'withdraw', $actor, $reason);

        return $this->ok($this->present($result, $actor));
    }

    private function isRequester(Change $c, array $actor): bool
    {
        return Jdy2OpsActor::same((int) $c->requested_by, (int) $c->requested_user, $actor);
    }

    private function find(string $id): ?Change
    {
        if (! ctype_digit($id) || strlen($id) > 18 || (int) $id <= 0) {
            return null;
        }

        return Change::query()->find((int) $id);
    }

    /** @return array<string, mixed> X4 ReviewChange 同形 + 本模块字段 */
    private function present(Change $c, array $actor): array
    {
        $mine = $this->isRequester($c, $actor);
        $reviewedByMe = ($c->review1_by !== null && Jdy2OpsActor::same((int) $c->review1_by, (int) $c->review1_user, $actor))
            || ($c->review2_by !== null && Jdy2OpsActor::same((int) $c->review2_by, (int) $c->review2_user, $actor));
        $reviews = [];
        foreach (['review1', 'review2'] as $s) {
            if ($c->{$s.'_by'} !== null) {
                $reviews[] = ['by' => (int) $c->{$s.'_by'}, 'name' => $c->{$s.'_name'}, 'at' => $this->iso($c->{$s.'_at'}), 'note' => $c->{$s.'_note'}];
            }
        }
        $executorOn = (bool) config('jdy2_config_changes.executor_enabled', false);
        $last = $reviews === [] ? null : $reviews[count($reviews) - 1];
        $old = $c->old_state === 'SET' ? $c->old_value : ($c->old_state === 'UNKNOWN' ? null : '（未设置）');

        return [
            'id' => (int) $c->id,
            'status' => (string) $c->status,
            'title' => '「'.($c->label ?: $c->config_key).'」改为 '.$c->new_value,
            'summary' => $c->config_key.'：'.($old ?? '当前值未知').' → '.$c->new_value.' · 执行脚本 '.($c->script ?: '-').' · 已复核 '.count($reviews).' / '.Change::REQUIRED_APPROVALS,
            'effect' => '两位不同的平台员工复核通过后，由 root 执行器在约 1 分钟内执行：备份 jdy2.conf → 写入这个键 → 重跑 '.($c->script ?: '对应脚本')
                .' → 健康检查；任何一步失败都会自动恢复原值并重跑脚本。批准后 '.(int) config('jdy2_config_changes.approve_ttl_hours', 24).' 小时内未执行则作废。',
            'subject' => ['type' => 'config_key', 'id' => $c->config_key, 'label' => $c->label ?: $c->config_key],
            'note' => $c->reason,
            'requested_by' => (int) $c->requested_by,
            'requested_by_name' => $c->requested_name,
            'requested_at' => $this->iso($c->requested_at),
            'requested_by_me' => $mine,
            'reviewed_by' => $last['by'] ?? null,
            'reviewed_by_name' => $last['name'] ?? null,
            'reviewed_at' => $last['at'] ?? null,
            'review_note' => $c->status === 'rejected' ? $c->close_reason : ($last['note'] ?? null),
            'reviews' => $reviews,
            'diff' => [[
                'key' => $c->config_key, 'label' => $c->label ?: $c->config_key, 'kind' => 'value',
                'before' => $old, 'after' => $c->new_value,
            ]],
            'actions' => [
                'approve' => $c->status === 'pending' && ! $mine && ! $reviewedByMe && $executorOn,
                'reject' => in_array($c->status, ['pending', 'approved'], true) && ! $mine,
                'withdraw' => in_array($c->status, ['pending', 'approved'], true) && $mine,
            ],
            'closed' => $c->closed_at === null ? null : ['by_name' => $c->closed_name, 'at' => $this->iso($c->closed_at), 'reason' => $c->close_reason],
            'exec' => [
                'claimed_at' => $this->iso($c->exec_claimed_at),
                'finished_at' => $this->iso($c->exec_finished_at),
                'result' => $c->exec_result,
                'rc' => $c->exec_rc,
                'detail' => $c->exec_detail,
                'backup' => $c->exec_backup,
            ],
            'meta' => [
                'config_key' => $c->config_key, 'module_id' => $c->module_id, 'script' => $c->script, 'level' => $c->level,
                'old_state' => $c->old_state, 'approvals' => count($reviews), 'required_approvals' => Change::REQUIRED_APPROVALS,
                'approved_at' => $this->iso($c->approved_at), 'version' => (int) $c->version,
            ],
        ];
    }

    private function audit(Request $request, Change $c, string $step, array $actor, ?string $reason): void
    {
        $fields = [
            'side' => 'platform',
            'company_id' => \App\Support\Jdy2\GatewayIdentity::companyId($request) ?: null,
            'actor_company_id' => \App\Support\Jdy2\GatewayIdentity::companyId($request) ?: null,
            'actor_user_id' => $actor['user_id'] ?: null,
            'actor_name' => $actor['name'],
            'module' => 'ops_config',
            'action' => 'config.change.'.$step,
            'target_type' => 'config_change',
            'target_id' => (string) $c->id,
            'target_name' => $c->config_key,
            'method' => $request->method(),
            'route' => mb_substr('/'.$request->path(), 0, 255),
            'status' => 200,
            'result' => 'success',
            'level' => 3,
            'reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
            'approval_id' => 'cfgchg-'.$c->id,
            'diff' => ['key' => $c->config_key, 'before' => $c->old_state === 'SET' ? $c->old_value : $c->old_state, 'after' => $c->new_value, 'status' => $c->status, 'staff_id' => $actor['staff_id']],
        ];
        Jdy2LogSpool::record('audit', array_filter($fields, static fn ($v) => $v !== null));
        Log::info('jdy2_config_change.'.$step, ['id' => $c->id, 'key' => $c->config_key, 'status' => $c->status, 'staff_id' => $actor['staff_id'], 'user_id' => $actor['user_id']]);
    }

    private function deny(Request $request): ?JsonResponse
    {
        if (! (bool) config('jdy2_config_changes.enabled', true) || ! (bool) config('jdy2_ops_config.enabled', true)) {
            return $this->err(404, 'NOT_FOUND', '功能未开启');
        }
        if (! BillingContext::isPlatformAdmin($request)) {
            return $this->err(403, 'PLATFORM_ONLY', '该功能仅平台管理员可用');
        }

        return null;
    }

    private function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
    }

    private function iso(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }

        return CarbonImmutable::parse((string) $v, 'UTC')->setTimezone('Asia/Shanghai')->toIso8601String();
    }

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data], $status)->header('Cache-Control', 'no-store');
    }

    private function err(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status)->header('Cache-Control', 'no-store');
    }
}
