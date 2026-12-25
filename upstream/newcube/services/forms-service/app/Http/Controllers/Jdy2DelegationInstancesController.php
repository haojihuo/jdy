<?php

namespace App\Http\Controllers;

use App\Domain\Forms\FormInstanceService;
use App\Jdy2\SubformRows;
use App\Services\Tenant\TenantConnectionManager;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：数据维护委托的回滚（照 DocgenInternalController 的写法，只认内部口令）。
 *
 * partner-service 按变更账本逆序调用这三个口，一条一条撤销委托人做过的写操作：
 *   restore     撤销删除：上游删除是软删（status=deleted），这里把状态改回删除前的值（前镜像里的 status）；
 *   revert      撤销修改：用前镜像的字段值再存一次，**带版本校验**（expect_updated_at = 后镜像的 updated_at）——
 *               委托之后又被别人改过就跳过并报 CHANGED_AFTER，不覆盖别人的修改（P5 §3.6）；
 *   soft-delete 撤销新增：软删（同样先比 updated_at，之后被别人改过就跳过）。
 * 每条独立成败，返回逐条结果；不做发布权限检查（调用方是平台自己，按委托账本操作）。
 *
 * W3（F §5 第 20 条）：同一实例「先改后删」原来只能恢复删除（PARTIAL_RESTORED_ONLY），修改留在库里。
 * restore 现在可以带 revert{实例: {values, subform_values}}（票据里给，内容是第一次修改前的前镜像）：
 * 先把删除撤掉，再以「刚恢复出来的版本」为期望版本、用前镜像走一遍上游 updateInstance（校验、只读裁剪、数字规整都照旧）。
 * 回写失败（流程表单在审批中、前镜像过不了当前定义的校验等）时记录保持恢复状态，照旧回 PARTIAL_RESTORED_ONLY 并带上失败原因，
 * 不会把记录重新删掉、也不会静默当成功。不带 revert 时行为与以前完全一样（partner 旧版本照常可用）。
 *
 * X2（复核 R1 P1-5）：PARTNER_INTERNAL_TOKEN 网关、users、billing 也持有，原来 company_id / 实例 / 回退值都取自请求体，
 * 拿到口令就能改写任意企业的表单。现在请求体只认一次性票据 ticket：回 partner-service 兑换（票据只在企业发起的回滚里生成，
 * 一次性、2 分钟有效、动作绑定），企业号、表单、实例、回退值一律取兑换结果；请求体里的其它字段不采信。
 *
 * 上游 FormInstanceService 没有「恢复软删」的公开方法，restore / soft-delete 的版本比对要读索引表。
 * 这两处通过绑定到服务类作用域的闭包复用它的私有方法（表名解析、租户连接），不复制上游的表名规则；
 * 上游改名 / 删掉这些私有方法时 helpersMissing() 会让入口回 503，而不是猜着写库。
 */
class Jdy2DelegationInstancesController extends Controller
{
    private const HELPERS = ['indexTable', 'instancesColl', 'ensureMysqlIndexTable', 'resolveDefinitionColumnScope', 'updateInstance', 'deleteInstance'];

    public function __construct(private readonly FormInstanceService $instances) {}

    public function restore(Request $request): JsonResponse
    {
        $in = $this->redeem($request, 'restore');
        if ($in instanceof JsonResponse) {
            return $in;
        }
        $v = Validator::make($in, [
            'company_id' => 'required|integer|min:1',
            'system_id' => 'required|integer|min:0',
            'definition_id' => 'required|integer|min:1',
            'instance_ids' => 'required|array|min:1|max:500',
            'instance_ids.*' => ['required', 'string', 'regex:/^[a-f0-9]{24}$/i'],
            'statuses' => 'nullable|array',
            'statuses.*' => 'string|in:draft,submitted',
            // W3：先改后删的实例，恢复后按修改前快照回写（键 = 实例 id）
            'revert' => 'nullable|array|max:500',
            'revert.*' => 'array',
            'revert.*.values' => 'present|array',
            'revert.*.subform_values' => 'nullable|array',
        ]);
        if ($v->fails()) {
            return self::fail('VALIDATION_FAILED', $v->errors()->first(), 422);
        }
        if (($missing = $this->helpersMissing()) !== null) {
            return $missing;
        }
        $d = $v->validated();
        $statuses = (array) ($d['statuses'] ?? []);
        $reverts = array_change_key_case((array) ($d['revert'] ?? []), CASE_LOWER);

        return $this->eachInstance($d, function (array $ctx, string $id) use ($statuses, $reverts, $d): array {
            $idx = $this->indexRow($ctx, $id);
            if ($idx === null) {
                return ['result' => 'failed', 'reason' => 'NOT_FOUND'];
            }
            if ((string) ($idx->status ?? '') !== 'deleted') {
                return ['result' => 'skipped', 'reason' => 'NOT_DELETED'];
            }
            $status = (string) ($statuses[$id] ?? 'submitted');
            $touch = static fn () => DB::connection($ctx['conn'])->table($ctx['indexTable'])->where('id', (int) $idx->id)
                ->update(['status' => $status, 'updated_at' => now()]);
            // jdy2-counter: 删的时候全退了，恢复要重新扣；不够就不让恢复
            $main = (array) $ctx['writer']->findOneById($ctx['dbName'], $ctx['instancesColl'], $id);
            if ($main === [] || ! \App\Jdy2Counter\CounterWrites::run((int) $d['company_id'], $ctx['conn'], $ctx['dbName'], $ctx['instancesColl'], $id, 0, $main, $status, (array) ($main['root_values'] ?? []),
                fn (): array => $this->counterLines($ctx, $id), ['status' => $status], ['table' => $ctx['indexTable'], 'id' => (int) $idx->id, 'status' => $status], $touch, null, 'restore')) {
                $ctx['writer']->updateById($ctx['dbName'], $ctx['instancesColl'], $id, ['status' => $status]);
                $touch();
            }

            if (! isset($reverts[$id])) {
                return ['result' => 'ok'];
            }

            return $this->revertAfterRestore($ctx, $d, $id, (int) $idx->id, (array) $reverts[$id]);
        });
    }

    /**
     * 「先改后删」的第二步：刚恢复的记录按修改前快照回写。
     * 期望版本取恢复后回读的 updated_at：恢复与回写之间要是又被别人改了（极短窗口），上游的版本校验照样拦下，不覆盖。
     * updateInstance 里会 DB::purge 租户连接，所以回写放在本条最后做，之后不再用 $ctx['conn']。
     *
     * @param  array<string, mixed>  $ctx
     * @param  array<string, mixed>  $d
     * @param  array<string, mixed>  $image  {values, subform_values?}
     * @return array<string, string>
     */
    private function revertAfterRestore(array $ctx, array $d, string $id, int $idxId, array $image): array
    {
        $restoredAt = DB::connection($ctx['conn'])->table($ctx['indexTable'])->where('id', $idxId)->value('updated_at');
        try {
            SubformRows::trusted(fn () => $this->instances->updateInstance(
                (int) $d['company_id'],
                (int) $d['definition_id'],
                $id,
                (array) ($image['values'] ?? []),
                isset($image['subform_values']) && is_array($image['subform_values']) ? $image['subform_values'] : null,
                null,
                (int) $d['system_id'],
                null,
                0,
                $restoredAt !== null ? (string) $restoredAt : null
            ));
        } catch (Throwable $e) {
            $why = self::classify($e);
            Log::warning('jdy2.delegation.forms_revert_after_restore_failed', ['instance_id' => $id, 'reason' => $why['reason']]);

            // 删除已撤销、修改没撤掉：照实报「只恢复了删除」，由企业在数据管理里人工处理
            return ['result' => 'skipped', 'reason' => 'PARTIAL_RESTORED_ONLY', 'detail' => $why['reason']];
        }

        return ['result' => 'ok', 'reverted' => 'yes'];
    }

    public function softDelete(Request $request): JsonResponse
    {
        $in = $this->redeem($request, 'soft-delete');
        if ($in instanceof JsonResponse) {
            return $in;
        }
        $v = Validator::make($in, [
            'company_id' => 'required|integer|min:1',
            'system_id' => 'required|integer|min:0',
            'definition_id' => 'required|integer|min:1',
            'instance_ids' => 'required|array|min:1|max:500',
            'instance_ids.*' => ['required', 'string', 'regex:/^[a-f0-9]{24}$/i'],
            'expect_updated_at' => 'nullable|array',
            'expect_updated_at.*' => 'nullable|string',
        ]);
        if ($v->fails()) {
            return self::fail('VALIDATION_FAILED', $v->errors()->first(), 422);
        }
        if (($missing = $this->helpersMissing()) !== null) {
            return $missing;
        }
        $d = $v->validated();
        $expect = (array) ($d['expect_updated_at'] ?? []);

        return $this->eachInstance($d, function (array $ctx, string $id) use ($d, $expect): array {
            $idx = $this->indexRow($ctx, $id);
            if ($idx === null) {
                return ['result' => 'failed', 'reason' => 'NOT_FOUND'];
            }
            if ((string) ($idx->status ?? '') === 'deleted') {
                return ['result' => 'skipped', 'reason' => 'ALREADY_DELETED'];
            }
            if (isset($expect[$id]) && $expect[$id] !== '' && ! self::sameSecond($idx->updated_at ?? null, (string) $expect[$id])) {
                return ['result' => 'skipped', 'reason' => 'CHANGED_AFTER'];
            }
            // 访问参数按「平台自己」给：不受创建人范围限制；流程表单已提交的也能撤（委托人本来就提交不了流程表单）
            $this->instances->deleteInstance((int) $d['company_id'], (int) $d['definition_id'], $id, (int) $d['system_id'], [
                'can_read' => true, 'can_mutate' => true, 'is_super_admin' => true, 'created_by_user_ids' => null,
            ]);

            return ['result' => 'ok'];
        });
    }

    public function revert(Request $request): JsonResponse
    {
        $in = $this->redeem($request, 'revert');
        if ($in instanceof JsonResponse) {
            return $in;
        }
        $v = Validator::make($in, [
            'company_id' => 'required|integer|min:1',
            'system_id' => 'required|integer|min:0',
            'definition_id' => 'required|integer|min:1',
            'instance_id' => ['required', 'string', 'regex:/^[a-f0-9]{24}$/i'],
            'values' => 'present|array',
            'subform_values' => 'nullable|array',
            'expect_updated_at' => 'required|string',
            'operator_user_id' => 'nullable|integer|min:0',
        ]);
        if ($v->fails()) {
            return self::fail('VALIDATION_FAILED', $v->errors()->first(), 422);
        }
        if (($missing = $this->helpersMissing()) !== null) {
            return $missing;
        }
        $d = $v->validated();
        $id = (string) $d['instance_id'];
        try {
            SubformRows::trusted(fn () => $this->instances->updateInstance(
                (int) $d['company_id'],
                (int) $d['definition_id'],
                $id,
                (array) $d['values'],
                isset($d['subform_values']) ? (array) $d['subform_values'] : null,
                null,
                (int) $d['system_id'],
                null,
                (int) ($d['operator_user_id'] ?? 0),
                (string) $d['expect_updated_at']
            ));
            $item = ['instance_id' => $id, 'result' => 'ok'];
        } catch (Throwable $e) {
            $item = ['instance_id' => $id] + self::classify($e);
        }

        return self::ok(['items' => [$item]]);
    }

    /**
     * 用请求体里的 ticket 向 partner-service 换回本次回滚的全部参数（受信上下文）。
     * 票据缺失 422；票据无效 / 用过 / 过期 / 动作不符 403；partner 不可用 503（fail-closed，不回落到请求体）。
     *
     * @return array<string, mixed>|JsonResponse
     */
    private function redeem(Request $request, string $action): array|JsonResponse
    {
        $ticket = $request->input('ticket');
        if (! is_string($ticket) || $ticket === '' || strlen($ticket) > 128) {
            return self::fail('VALIDATION_FAILED', 'ticket required', 422);
        }
        $base = rtrim((string) config('jdy2_delegation.partner_url', ''), '/');
        $token = (string) config('jdy2_delegation.partner_internal_token', '');
        if ($base === '' || $token === '') {
            return self::fail('UPSTREAM_UNAVAILABLE', 'partner-service not configured', 503);
        }
        try {
            $r = Http::timeout(5)->acceptJson()
                ->withHeaders(['X-Partner-Internal-Token' => $token, 'X-Service-Name' => 'forms-service'])
                ->post($base.'/api/v1/internal/partner/data-changes/rollback-tickets/redeem', ['ticket' => $ticket, 'action' => $action]);
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.ticket_redeem_failed', ['error' => $e->getMessage()]);

            return self::fail('UPSTREAM_UNAVAILABLE', '回滚票据暂时无法核验', 503);
        }
        $data = $r->json('data');
        if ($r->status() === 403 || $r->status() === 404 || ($r->successful() && ! is_array($data))) {
            return self::fail('ROLLBACK_TICKET_INVALID', '回滚票据无效、已使用或已过期', 403);
        }
        if (! $r->successful()) {
            return self::fail('UPSTREAM_UNAVAILABLE', '回滚票据暂时无法核验', 503);
        }
        $given = (int) $request->input('company_id', 0);
        if ($given > 0 && $given !== (int) ($data['company_id'] ?? 0)) {
            // 请求体与票据不符：不采信请求体，只记一笔便于排查
            Log::warning('jdy2.delegation.ticket_company_mismatch', ['given' => $given, 'ticket' => (int) ($data['company_id'] ?? 0)]);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $d
     * @param  callable(array<string, mixed>, string): array<string, string>  $fn
     */
    private function eachInstance(array $d, callable $fn): JsonResponse
    {
        try {
            $ctx = $this->context((int) $d['company_id'], (int) $d['system_id'], (int) $d['definition_id']);
        } catch (\InvalidArgumentException $e) {
            return self::fail('VALIDATION_FAILED', $e->getMessage(), 422);
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.forms_context_failed', ['error' => $e->getMessage()]);

            return self::fail('UPSTREAM_UNAVAILABLE', '表单数据暂时无法访问', 503);
        }

        $items = [];
        try {
            foreach (array_values(array_unique(array_map('strtolower', (array) $d['instance_ids']))) as $id) {
                try {
                    $items[] = ['instance_id' => $id] + $fn($ctx, $id);
                } catch (Throwable $e) {
                    $items[] = ['instance_id' => $id] + self::classify($e);
                }
            }
        } finally {
            DB::purge($ctx['conn']);
        }

        return self::ok(['items' => $items]);
    }

    /** @return array<string, mixed> */
    private function context(int $companyId, int $systemId, int $definitionId): array
    {
        $fn = function (int $companyId, int $systemId, int $definitionId): array {
            /** @var FormInstanceService $this */
            $this->connections->configureMysql($companyId);
            $conn = TenantConnectionManager::MYSQL_CONNECTION;
            $indexTable = $this->indexTable($systemId);
            $this->ensureMysqlIndexTable($conn, $indexTable, $systemId);
            $def = $this->resolveDefinitionColumnScope($conn, $systemId, $definitionId);

            return [
                'conn' => $conn,
                'dbName' => $this->connections->tenantMysqlDatabaseName($companyId),
                'indexTable' => $indexTable,
                'instancesColl' => $this->instancesColl($systemId),
                'linesColl' => $this->linesColl($systemId),
                'scope_system_id' => (int) ($def->system_id ?? 0),
                'scope_column_id' => (int) ($def->column_id ?? 0),
                'writer' => $this->mongoWriter,
            ];
        };

        return \Closure::bind($fn, $this->instances, FormInstanceService::class)($companyId, $systemId, $definitionId);
    }

    /** jdy2-counter: 全部明细 @param array<string, mixed> $ctx @return array<string, list<array<string, mixed>>> */
    private function counterLines(array $ctx, string $id): array
    {
        $out = [];
        foreach ($ctx['writer']->findLimitedSorted($ctx['dbName'], $ctx['linesColl'], ['instance_id' => new \MongoDB\BSON\ObjectId($id)], ['subform_field_id' => 1, 'line_no' => 1],
            max(1, (int) config('forms.instance_list_max_lines', 20000))) as $l) {
            $out[(string) ($l['subform_field_id'] ?? '')][] = (array) ($l['values'] ?? []);
        }

        return $out;
    }

    /** @param array<string, mixed> $ctx */
    private function indexRow(array $ctx, string $id): ?object
    {
        return DB::connection($ctx['conn'])->table($ctx['indexTable'])
            ->where('system_id', $ctx['scope_system_id'])
            ->where('column_id', $ctx['scope_column_id'])
            ->where('mongo_instance_id', $id)
            ->first();
    }

    private function helpersMissing(): ?JsonResponse
    {
        foreach (self::HELPERS as $m) {
            if (! method_exists(FormInstanceService::class, $m)) {
                Log::error('jdy2.delegation.forms_helper_missing', ['method' => $m]);

                return self::fail('DELEGATION_PATCH_MISSING', 'forms-service upstream changed: '.$m.' missing', 503);
            }
        }

        return null;
    }

    private static function sameSecond(mixed $current, string $expected): bool
    {
        if ($current === null) {
            return true;
        }
        try {
            return Carbon::parse((string) $current)->getTimestamp() === Carbon::parse($expected)->getTimestamp();
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array{result: string, reason: string} */
    private static function classify(Throwable $e): array
    {
        $msg = $e->getMessage();
        if ($msg === FormInstanceService::ERR_INSTANCE_STALE) {
            return ['result' => 'skipped', 'reason' => 'CHANGED_AFTER'];
        }
        if ($msg === 'instance not found') {
            return ['result' => 'skipped', 'reason' => 'NOT_FOUND'];
        }
        Log::warning('jdy2.delegation.forms_rollback_item_failed', ['error' => $msg]);

        return ['result' => 'failed', 'reason' => mb_substr($msg, 0, 200)];
    }

    /** @param array<string, mixed> $data */
    private static function ok(array $data): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data]);
    }

    private static function fail(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status);
    }
}
