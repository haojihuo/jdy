<?php

namespace App\Http\Controllers;

use App\Domain\Auth\AuthConstants;
use App\Domain\Auth\CreateEnterpriseService;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * 身份桥（jdy2/bridge-service）给 users-service 的 overlay 新增文件（路由由 BridgeTokenServiceProvider 注册）：
 * 服务间内部接口 POST /api/v1/internal/bridge/provision-enterprise —— 《对接契约 v1.1》§4b `tenants/provision`
 * 「一键创建企业」在津点云侧的落点：为机构负责人手机号建（或复用）平台账号，再以他为创建者建企业。
 *
 * 复用上游 CreateEnterpriseService::create（与「注册 → 创建企业」同一条路：company-service 建企业 + 建租户库 + 超管成员关系），
 * 不改上游任何类。create() 顺手签出的会话 Token 这里立刻删掉（桥只负责建，不替用户登录）。
 *
 *  鉴权：X-Internal-Token = .env BRIDGE_INTERNAL_TOKEN
 *  请求：{owner_mobile, owner_name, company_name, company_code, plan_id?}
 *  响应：201 {company_id, company_name, company_code, user_id, account_created, company_created: true, provision_status}
 *        403 口令；409 COMPANY_CODE_TAKEN；422 参数 / 上游校验失败；502 建企业失败
 *        422 PLAN_NOT_ALLOWED：plan_id 不在允许的套餐清单里
 *  审计修复 Z-078：口令改用 config() 读；plan_id 只接受 .env BRIDGE_ALLOWED_PLAN_IDS 里列出的套餐
 *  （原来原样透传，持有桥口令的一方可以给新企业指定任意套餐，包括不限量的内部套餐）。清单为空时不允许指定套餐。
 *  契约要求「不得触发任何短信 / 验证码」：这里全程不发短信。新账号密码为随机值 + must_change_password=1，
 *  首次 SSO 进来由 issue-token 的 reset_initial_password 清掉（用户不会被要求改密）。
 */
class BridgeProvisionController extends Controller
{
    public function __construct(private readonly CreateEnterpriseService $createEnterprise) {}

    public function provisionEnterprise(Request $request): JsonResponse
    {
        $expected = (string) config('jdy2.bridge_internal_token', '');
        $given = (string) $request->header('X-Internal-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'FORBIDDEN', 'message' => 'internal token mismatch'], 403);
        }

        $validator = Validator::make($request->all(), [
            'owner_mobile' => ['required', 'string', 'regex:/^1[3-9]\d{9}$/'],
            'owner_name' => 'required|string|max:64',
            'company_name' => 'required|string|max:128', // 和 Jdy2IdentityGuard::COMPANY_NAME_MAX 一致；在建负责人账号之前就拦下
            'company_code' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'plan_id' => 'sometimes|nullable|integer|min:1',
        ], ['company_name.max' => '企业名称最多 128 个字，请改短一点']);
        if ($validator->fails()) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => $validator->errors()->first('company_name') ?: '参数错误', 'errors' => $validator->errors()], 422);
        }
        $data = $validator->validated();
        if (isset($data['plan_id']) && $data['plan_id'] !== null
            && ! in_array((int) $data['plan_id'], (array) config('jdy2.bridge_allowed_plan_ids', []), true)) {
            Log::warning('bridge.provision_enterprise_plan_rejected', ['plan_id' => (int) $data['plan_id']]);

            return response()->json(['code' => 'PLAN_NOT_ALLOWED', 'message' => '不允许为新企业指定该套餐'], 422);
        }
        $mobile = (string) $data['owner_mobile'];
        $ownerName = trim((string) $data['owner_name']);

        // 1) 负责人账号：存在则复用，否则随机密码建号（与上游 UserPlatformProvisionService 同一套字段）
        $accountCreated = false;
        /** @var User|null $user */
        $user = User::query()->where('mobile', $mobile)->first();
        if ($user === null) {
            $user = DB::transaction(function () use ($mobile, $ownerName): User {
                return User::query()->create([
                    'username' => $this->buildUsername($mobile, $ownerName),
                    'mobile' => $mobile,
                    'name' => $ownerName,
                    'email' => $mobile.'@provision.newcube.local',
                    'password' => bin2hex(random_bytes(32)),
                    'must_change_password' => true,
                    'status' => AuthConstants::USER_ACCOUNT_NORMAL,
                ]);
            });
            $accountCreated = true;
        } elseif (trim((string) $user->name) === '' && $ownerName !== '') {
            $user->forceFill(['name' => $ownerName])->save();
        }

        // 2) 建企业（company-service 建企业 + 租户库 + 本服务 UserCompany 超管关系）
        try {
            $payload = $this->createEnterprise->create($user, [
                'name' => (string) $data['company_name'],
                'code' => (string) $data['company_code'],
                'contact' => $ownerName,
                'address' => null,
                'identity_type' => null,
                'plan_id' => isset($data['plan_id']) && $data['plan_id'] !== null ? (int) $data['plan_id'] : null,
            ]);
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $flat = implode('；', array_map(static fn (array $m): string => implode('，', $m), $errors));
            $code = str_contains(mb_strtolower($flat), 'code') || isset($errors['code']) ? 'COMPANY_CODE_TAKEN' : 'UPSTREAM_VALIDATION';
            Log::warning('bridge.provision_enterprise_rejected', ['mobile_tail' => substr($mobile, -4), 'code' => $code, 'errors' => $errors]);

            return response()->json(['code' => $code, 'message' => $flat !== '' ? $flat : '上游校验失败', 'errors' => $errors], $code === 'COMPANY_CODE_TAKEN' ? 409 : 422);
        } catch (Throwable $e) {
            Log::error('bridge.provision_enterprise_failed', ['mobile_tail' => substr($mobile, -4), 'error' => $e->getMessage()]);

            return response()->json(['code' => 'PROVISION_FAILED', 'message' => '创建企业失败：'.$e->getMessage()], 502);
        }

        // 3) create() 顺手签的会话 Token 删掉：桥只建企业，不替用户登录
        if (! empty($payload['token']) && is_string($payload['token'])) {
            try {
                PersonalAccessToken::findToken($payload['token'])?->delete();
            } catch (Throwable) {
                // 删不掉也不影响结果；Token 本身有过期时间
            }
        }

        $companyId = (int) $payload['company_id'];
        /** @var UserCompany|null $membership */
        $membership = UserCompany::query()->where('user_id', (int) $user->id)->where('company_id', $companyId)->first();

        Log::info('bridge.provision_enterprise', ['company_id' => $companyId, 'user_id' => (int) $user->id, 'account_created' => $accountCreated]);

        return response()->json([
            'company_id' => $companyId,
            'company_name' => (string) ($payload['company_name'] ?? $data['company_name']),
            'company_code' => (string) ($payload['company_code'] ?? $data['company_code']),
            'user_id' => (int) $user->id,
            'account_created' => $accountCreated,
            'company_created' => true,
            'permission_level' => $membership !== null ? (string) $membership->permission_level : null,
            'provision_status' => $payload['provision_status'] ?? null,
            'provision_message' => $payload['provision_message'] ?? null,
        ], 201);
    }

    /** 与上游 UserPlatformProvisionService::buildProvisionUsername 同思路：去空白的姓名（≤16）+ 手机尾号保证唯一 */
    private function buildUsername(string $mobile, string $displayName): string
    {
        $candidate = preg_replace('/\s+/u', '', $displayName) ?: $mobile;
        $candidate = mb_substr($candidate, 0, 16);
        $username = $candidate;
        $i = 0;
        while (User::query()->where('username', $username)->exists()) {
            $i++;
            $username = mb_substr($candidate, 0, 12).substr($mobile, -4).($i > 1 ? $i : '');
            if ($i > 20) {
                $username = 'u'.$mobile.bin2hex(random_bytes(2));
                break;
            }
        }

        return $username;
    }
}
