<?php

namespace App\Http\Controllers;

use App\Domain\Auth\CompanyServiceClient;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\Jdy2\Delegation\DelegateGrants;
use App\Support\Jdy2\Delegation\DelegateSessionReporter;
use App\Support\Jdy2\Delegation\DelegateTokenPolicy;
use App\Support\Jdy2\GatewayAuthCache;
use App\Support\Jdy2\TokenPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：委托身份的接口。路由由 Jdy2DelegationServiceProvider 注册。
 *
 * 内部（Jdy2DelegationInternalToken 无条件验 X-Internal-Service-Token）：
 *   PUT    /api/v1/internal/jdy2/delegate/grants                 整组替换某委托单某目标的授权
 *   DELETE /api/v1/internal/jdy2/delegate/grants/{delegation}    撤销（全部 / 某人 / 某目标）
 *   POST   /api/v1/internal/jdy2/delegate/issue-token            预登记一次性换取码（只收 sha256）
 *   PUT|DELETE /api/v1/internal/jdy2/sandbox-companies/{company} 沙箱企业标记
 * 用户（auth:sanctum）：
 *   POST /api/v1/auth/delegate/exchange   伙伴本人普通 token + 换取码 → 委托 token
 *   POST /api/v1/auth/delegate/exit       委托 token 自己退出
 */
class Jdy2DelegationController extends Controller
{
    public function upsertGrants(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'delegation_id' => 'required|integer|min:1',
            'delegation_no' => 'nullable|string|max:64',
            'company_id' => 'required|integer|min:1',
            'target_kind' => 'required|string|in:sandbox,production',
            'status' => 'required|string|in:active,suspended',
            'expires_at' => 'required|date',
            'not_before' => 'nullable|date',
            'partner_subject_id' => 'nullable|integer|min:0',
            'partner_name' => 'nullable|string|max:128',
            'scope_version' => 'nullable|integer|min:0',
            'items' => 'present|array|max:200',
            'items.*.user_id' => 'required|integer|min:1',
            'items.*.role' => 'nullable|string|max:32',
        ]);
        if ($v->fails()) {
            return self::fail('VALIDATION_FAILED', '参数错误', 422, ['errors' => $v->errors()]);
        }
        $data = $v->validated();
        $data['items'] = $data['items'] ?? [];

        // 生产授权不能指向沙箱企业，沙箱授权也不能指向非沙箱企业（后者由 company-service 建影子成员时再挡一次）
        if ($data['target_kind'] === 'production' && DB::table(DelegateGrants::SANDBOX_TABLE)->where('company_id', $data['company_id'])->exists()) {
            return self::fail('TARGET_KIND_MISMATCH', '目标企业是沙箱企业，不能按生产授权', 409);
        }

        $result = DelegateGrants::upsert($data);
        Log::info('jdy2.delegation.grants_upserted', [
            'delegation_id' => $data['delegation_id'], 'kind' => $data['target_kind'], 'status' => $data['status'],
            'users' => count($data['items']), 'revoked' => $result['revoked'], 'tokens' => $result['tokens_revoked'],
        ]);

        return self::ok($result);
    }

    public function deleteGrants(Request $request, int $delegationId): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'user_id' => 'nullable|integer|min:1',
            'target_kind' => 'nullable|string|in:sandbox,production',
            'reason' => 'nullable|string|max:64',
        ]);
        if ($v->fails() || $delegationId <= 0) {
            return self::fail('VALIDATION_FAILED', '参数错误', 422, ['errors' => $v->errors()]);
        }
        $q = $v->validated();

        return self::ok(DelegateGrants::revoke(
            $delegationId,
            isset($q['user_id']) ? (int) $q['user_id'] : null,
            $q['target_kind'] ?? null,
            (string) ($q['reason'] ?? 'revoked')
        ));
    }

    public function issueToken(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'delegation_id' => 'required|integer|min:1',
            'user_id' => 'required|integer|min:1',
            'target_kind' => 'required|string|in:sandbox,production',
            'code_hash' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'ttl_seconds' => 'nullable|integer|min:10|max:'.(int) config('jdy2_delegation.code_max_ttl_seconds', 120),
        ]);
        if ($v->fails()) {
            return self::fail('VALIDATION_FAILED', '参数错误', 422, ['errors' => $v->errors()]);
        }
        $d = $v->validated();
        $grant = DelegateGrants::activeGrantByKind((int) $d['user_id'], (int) $d['delegation_id'], (string) $d['target_kind']);
        if ($grant === null) {
            return self::fail('GRANT_NOT_FOUND', '没有有效的委托授权', 404);
        }

        $now = Carbon::now();
        $expiresAt = $now->copy()->addSeconds((int) ($d['ttl_seconds'] ?? 60));
        // 顺手清掉此人已过期的码
        DB::table(DelegateGrants::CODES_TABLE)->where('user_id', (int) $d['user_id'])->where('expires_at', '<', $now->copy()->subDay())->delete();
        try {
            DB::table(DelegateGrants::CODES_TABLE)->insert([
                'code_hash' => (string) $d['code_hash'],
                'delegation_id' => (int) $d['delegation_id'],
                'user_id' => (int) $d['user_id'],
                'target_kind' => (string) $d['target_kind'],
                'expires_at' => $expiresAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (Throwable) {
            return self::fail('DUPLICATE', '换取码重复', 409);
        }

        return self::ok(['expires_at' => $expiresAt->toIso8601String()]);
    }

    public function markSandbox(Request $request, int $companyId): JsonResponse
    {
        if ($companyId <= 0) {
            return self::fail('VALIDATION_FAILED', '参数错误', 422);
        }
        $now = Carbon::now();
        $exists = DB::table(DelegateGrants::SANDBOX_TABLE)->where('company_id', $companyId)->exists();
        $row = ['delegation_id' => (int) $request->input('delegation_id', 0), 'updated_at' => $now];
        if ($exists) {
            DB::table(DelegateGrants::SANDBOX_TABLE)->where('company_id', $companyId)->update($row);
        } else {
            DB::table(DelegateGrants::SANDBOX_TABLE)->insert($row + ['company_id' => $companyId, 'created_at' => $now]);
        }

        return self::ok(['company_id' => $companyId, 'sandbox' => true]);
    }

    public function unmarkSandbox(int $companyId): JsonResponse
    {
        DB::table(DelegateGrants::SANDBOX_TABLE)->where('company_id', $companyId)->delete();

        return self::ok(['company_id' => $companyId, 'sandbox' => false]);
    }

    public function exchange(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        $current = $user?->currentAccessToken();
        if (! $user instanceof User || ! $current instanceof PersonalAccessToken) {
            return self::fail('UNAUTHENTICATED', '未登录', 401);
        }
        // 只认伙伴本人的普通会话：委托 token 再换（DelegateTokenPolicy 已拦，这里再挡一次）、身份桥 SSO token 都不行
        if (DelegateTokenPolicy::isDelegate($current) || TokenPolicy::isSsoScoped($current)) {
            return self::fail('DELEGATE_EXCHANGE_FORBIDDEN', '请用自己的账号会话进入委托', 403);
        }

        $code = (string) $request->input('code', '');
        if (strlen($code) < 16 || strlen($code) > 128) {
            return self::fail('ENTER_CODE_INVALID', '进入链接无效或已过期，请回到委托工作台重新进入', 403);
        }
        $hash = hash('sha256', $code);
        $now = Carbon::now();

        $row = DB::table(DelegateGrants::CODES_TABLE)->where('code_hash', $hash)->first();
        if ($row === null || (int) $row->user_id !== (int) $user->id || $row->used_at !== null
            || Carbon::parse($row->expires_at)->lte($now)) {
            Log::notice('jdy2.delegation.exchange_rejected', [
                'user_id' => (int) $user->id,
                'reason' => $row === null ? 'not_found' : ((int) $row->user_id !== (int) $user->id ? 'other_user' : ($row->used_at !== null ? 'used' : 'expired')),
            ]);

            return self::fail('ENTER_CODE_INVALID', '进入链接无效或已过期，请回到委托工作台重新进入', 403);
        }
        // 抢占：条件更新只有一个请求能成功（并发同时拿同一个码换，只有一枚 token 出得去）
        $claimed = DB::table(DelegateGrants::CODES_TABLE)->where('id', $row->id)->whereNull('used_at')->update(['used_at' => $now, 'updated_at' => $now]);
        if ($claimed !== 1) {
            return self::fail('ENTER_CODE_INVALID', '进入链接已被使用', 403);
        }

        $delegationId = (int) $row->delegation_id;
        $grant = DelegateGrants::activeGrantByKind((int) $user->id, $delegationId, (string) $row->target_kind);
        if ($grant === null) {
            return self::fail('GRANT_INACTIVE', '委托授权已失效（已暂停、收回或到期）', 403);
        }
        $companyId = (int) $grant->company_id;

        $companyName = null;
        try {
            $lookup = app(CompanyServiceClient::class)->lookupCompany($companyId);
            if (($lookup['state'] ?? '') === 'missing') {
                return self::fail('COMPANY_NOT_FOUND', '目标企业不存在', 409);
            }
            $info = $lookup['company'] ?? null;
            if (is_array($info) && ($info['status'] ?? 'active') !== 'active') {
                return self::fail('COMPANY_SUSPENDED', '目标企业已暂停', 409);
            }
            $companyName = is_array($info) ? ($info['name'] ?? null) : null;
        } catch (Throwable $e) {
            // 与密码登录一致：company 一时答不上来不拦
            Log::warning('jdy2.delegation.company_lookup_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);
        }

        $maxHours = (int) config('jdy2_delegation.max_hours', 8);
        $expiresAt = $now->copy()->addHours($maxHours);
        $grantExpires = Carbon::parse($grant->expires_at);
        if ($grantExpires->lt($expiresAt)) {
            $expiresAt = $grantExpires;
        }

        $no = (string) $grant->delegation_no;
        $newToken = $user->createToken(
            'delegate:'.($no !== '' ? $no : (string) $delegationId),
            ['*', DelegateTokenPolicy::ABILITY, DelegateTokenPolicy::ABILITY_PREFIX.$delegationId],
            $expiresAt
        );
        $access = $newToken->accessToken;
        $access->company_id = $companyId;
        $access->save();

        // 单人单会话：同一人同一张委托单（沙箱 / 生产都算）只留这一枚。不碰普通 token，也不跑上游的 pruneUserTokens
        //（它按「每人最多 N 枚」从旧到新删，会把伙伴自己的登录态删掉）。
        $old = DelegateGrants::deleteTokens((int) $user->id, $delegationId, null, (int) $access->id);
        if ($old > 0) {
            GatewayAuthCache::revokeUser((int) $user->id);
        }
        DB::table(DelegateGrants::CODES_TABLE)->where('id', $row->id)->update(['token_id' => (int) $access->id]);

        $delegate = self::delegateBlock($grant, $user, $expiresAt) + [
            'target_company_name' => $companyName,
            'user_display' => (string) ($user->name ?? $user->username ?? ''),
            'mobile_tail' => substr((string) ($user->mobile ?? ''), -4),
        ];

        DelegateSessionReporter::report([
            'event' => 'issued',
            'delegation_id' => $delegationId,
            'user_id' => (int) $user->id,
            'token_id' => (int) $access->id,
            'target_kind' => (string) $grant->target_kind,
            'ip' => (string) $request->ip(),
            'ua' => mb_substr((string) $request->userAgent(), 0, 255),
            'at' => $now->toIso8601String(),
            'expires_at' => $expiresAt->toIso8601String(),
        ]);
        Log::info('jdy2.delegation.exchanged', [
            'user_id' => (int) $user->id, 'delegation_id' => $delegationId, 'company_id' => $companyId,
            'token_id' => (int) $access->id, 'replaced' => $old,
        ]);

        return self::ok([
            'token' => $newToken->plainTextToken,
            'expires_at' => $expiresAt->toIso8601String(),
            'idle_minutes' => (int) config('jdy2_delegation.idle_minutes', 30),
            'delegate' => $delegate,
        ]);
    }

    public function exit(Request $request): JsonResponse
    {
        $user = $request->user();
        $current = $user?->currentAccessToken();
        if (! $current instanceof PersonalAccessToken) {
            return self::fail('UNAUTHENTICATED', '未登录', 401);
        }
        $delegationId = DelegateTokenPolicy::delegationIdOf($current);
        if ($delegationId <= 0) {
            return self::fail('NOT_DELEGATE_SESSION', '当前不是委托会话', 403);
        }
        $grant = DB::table(DelegateGrants::TABLE)->where('user_id', (int) $user->id)->where('delegation_id', $delegationId)
            ->where('company_id', (int) $current->company_id)->first();
        $tokenId = (int) $current->id;
        $current->delete();

        DelegateSessionReporter::report([
            'event' => 'exited',
            'delegation_id' => $delegationId,
            'user_id' => (int) $user->id,
            'token_id' => $tokenId,
            'target_kind' => (string) ($grant->target_kind ?? ''),
            'ip' => (string) $request->ip(),
            'ua' => mb_substr((string) $request->userAgent(), 0, 255),
            'at' => Carbon::now()->toIso8601String(),
            'expires_at' => null,
        ]);

        return self::ok(['exited' => true]);
    }

    /**
     * /auth/me 与换取结果里的 delegate 块。
     *
     * @return array<string, mixed>
     */
    public static function delegateBlock(object $grant, User $user, ?Carbon $tokenExpiresAt): array
    {
        return [
            'delegation_id' => (int) $grant->delegation_id,
            'delegation_no' => (string) $grant->delegation_no,
            'real_user_id' => (int) $user->id,
            'partner_subject_id' => (int) $grant->partner_subject_id,
            'partner_name' => (string) $grant->partner_name,
            'target_company_id' => (int) $grant->company_id,
            'mode' => (string) $grant->target_kind,
            'role' => (string) $grant->role,
            'scope_version' => (int) $grant->scope_version,
            'expires_at' => $grant->expires_at !== null ? Carbon::parse($grant->expires_at)->toIso8601String() : null,
            'token_expires_at' => $tokenExpiresAt?->toIso8601String(),
        ];
    }

    /** @param array<string, mixed> $data */
    private static function ok(array $data): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data]);
    }

    /** @param array<string, mixed> $extra */
    private static function fail(string $code, string $message, int $status, array $extra = []): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => $extra === [] ? null : $extra], $status);
    }
}
