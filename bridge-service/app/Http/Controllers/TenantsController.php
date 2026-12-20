<?php

namespace App\Http\Controllers;

use App\Bridge\BridgeException;
use App\Bridge\Payload;
use App\Bridge\TenantOnboarding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 《对接契约 v1.1》§4b 机构自助开通（普惠智巡 → 津点云，HMAC 签名）：
 *   POST /bridge/v1/tenants/match      无感匹配
 *   POST /bridge/v1/tenants/search     关键字搜企业
 *   POST /bridge/v1/tenants/bind       把 tenant 绑到指定企业
 *   POST /bridge/v1/tenants/provision  为 tenant 新建企业
 * 响应体按契约原样（不包 data），错误 {code, message, ...}。tenant 一律 = 普惠智巡机构编号 partner_no。
 */
class TenantsController extends Controller
{
    public function __construct(private readonly TenantOnboarding $onboarding) {}

    public function match(Request $request): JsonResponse
    {
        return $this->run($request, 'match', function (array $b): array {
            $tenant = $this->tenant($b);
            $name = $this->partnerName($b);

            return $this->onboarding->match($tenant, $name, Payload::strOrNull($b, ['creditCode', 'credit_code']), Payload::strOrNull($b, ['ownerPhone', 'owner_phone']), $this->roleMap($b));
        });
    }

    public function search(Request $request): JsonResponse
    {
        return $this->run($request, 'search', function (array $b): array {
            $tenant = $this->tenant($b);
            $keyword = Payload::str($b, ['keyword', 'q']);
            $name = Payload::str($b, ['partnerName', 'partner_name', 'name']);
            if (trim($keyword) === '' && trim($name) === '') {
                throw new BridgeException('VALIDATION', 'keyword 与 partnerName 至少给一个', 400);
            }

            return $this->onboarding->search($tenant, $keyword, $name, Payload::strOrNull($b, ['creditCode', 'credit_code']), Payload::strOrNull($b, ['ownerPhone', 'owner_phone']), Payload::int($b, ['limit'], 10));
        });
    }

    public function bind(Request $request): JsonResponse
    {
        return $this->run($request, 'bind', function (array $b): array {
            $tenant = $this->tenant($b);
            $companyId = Payload::str($b, ['companyId', 'company_id', 'id']);
            if ($companyId === '') {
                throw new BridgeException('VALIDATION', '缺少 companyId', 400);
            }

            return $this->onboarding->bind($tenant, $companyId, $this->partnerName($b), Payload::strOrNull($b, ['creditCode', 'credit_code']), Payload::strOrNull($b, ['ownerPhone', 'owner_phone']), Payload::strOrNull($b, ['operatorPhone', 'operator_phone']), $this->roleMap($b));
        });
    }

    public function provision(Request $request): JsonResponse
    {
        return $this->run($request, 'provision', function (array $b): array {
            $tenant = $this->tenant($b);
            $owner = Payload::get($b, ['owner']);
            $owner = is_array($owner) ? $owner : [];
            $operator = Payload::get($b, ['operator']);
            $operator = is_array($operator) ? $operator : [];

            return $this->onboarding->provision($tenant, $this->partnerName($b), [
                'phone' => Payload::strOrNull($owner, ['phone', 'mobile']) ?? Payload::strOrNull($b, ['ownerPhone', 'owner_phone']),
                'name' => Payload::str($owner, ['name', 'displayName']) ?: Payload::str($b, ['ownerName', 'owner_name']),
            ], Payload::strOrNull($operator, ['phone', 'mobile']) ?? Payload::strOrNull($b, ['operatorPhone', 'operator_phone']), $this->roleMap($b));
        }, 200);
    }

    // ------------------------------------------------------------------ 内部

    /** @param callable(array<string, mixed>): array<string, mixed> $fn */
    private function run(Request $request, string $op, callable $fn, int $okStatus = 200): JsonResponse
    {
        $body = $request->json()->all();
        if (! is_array($body) || $body === []) {
            return response()->json(['code' => 'VALIDATION', 'message' => '报文必须是 JSON 对象'], 400);
        }
        try {
            $out = $fn($body);
            Log::info('bridge.tenants_'.$op, ['tenant' => Payload::str($body, ['tenant']), 'ok' => true] + array_intersect_key($out, ['matched' => 1, 'companyId' => 1, 'verifiedBy' => 1, 'companyCreated' => 1, 'accountCreated' => 1]));

            return response()->json($out, $okStatus);
        } catch (BridgeException $e) {
            Log::info('bridge.tenants_'.$op.'_rejected', ['tenant' => Payload::str($body, ['tenant']), 'code' => $e->errorCode, 'status' => $e->status]);
            $payload = $e->toArray();
            unset($payload['ok']);

            return response()->json($payload, $e->status >= 400 ? $e->status : 400);
        } catch (Throwable $e) {
            Log::error('bridge.tenants_'.$op.'_crashed', ['error' => $e->getMessage(), 'at' => $e->getFile().':'.$e->getLine()]);

            return response()->json(['code' => 'INTERNAL_ERROR', 'message' => '津点云侧处理异常，请稍后重试'], 500);
        }
    }

    /** @param array<string, mixed> $b */
    private function tenant(array $b): string
    {
        $t = trim(Payload::str($b, ['tenant', 'tenantId', 'tenant_id', 'partnerNo', 'partner_no']));
        if ($t === '' || mb_strlen($t) > 64) {
            throw new BridgeException('VALIDATION', 'tenant（机构编号）缺失或超长', 400);
        }

        return $t;
    }

    /** @param array<string, mixed> $b */
    private function partnerName(array $b): string
    {
        $n = trim(Payload::str($b, ['partnerName', 'partner_name', 'name']));
        if ($n === '') {
            throw new BridgeException('VALIDATION', '缺少 partnerName（机构名称）', 400);
        }

        return mb_substr($n, 0, 255);
    }

    /**
     * @param  array<string, mixed>  $b
     * @return array<string, string>|null
     */
    private function roleMap(array $b): ?array
    {
        $m = Payload::get($b, ['roleMap', 'role_map']);

        return is_array($m) && $m !== [] ? $m : null;
    }
}
