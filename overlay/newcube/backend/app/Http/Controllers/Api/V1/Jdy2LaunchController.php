<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2OpsActor;
use App\Support\Jdy2\Jdy2OpsSecondFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 上线准备（overlay 新增文件，product/32 C1）：把收款（billing-service）、发信邮箱 / 审核人 / 测试企业（partner-service）、服务器 IP 拼成一张清单。
 *
 * 权限：看 = 平台企业超管 / 管理员；改 = 只有平台企业的超级管理员（不看 RBAC 是不是还在 shadow），并且每次都要本人的二次验证凭证。
 * 密钥：请求体只转发给对应服务，不落库、不进日志；返回里只有「已填写」和掩码（核对对公账户时例外：超管 + 二次验证后看完整账号，响应不缓存）。
 */
class Jdy2LaunchController extends Controller
{
    /** 卡片顺序 = 重要性；归哪个服务管 */
    private const ITEMS = ['BANK_TRANSFER' => 'billing', 'REVIEWER' => 'partner', 'WECHAT_PAY' => 'billing', 'ALIPAY' => 'billing', 'HUIFU' => 'billing', 'MAIL' => 'partner', 'EGRESS_IP' => 'gateway', 'TEST_COMPANY' => 'partner'];

    public function index(Request $request): JsonResponse
    {
        if (($deny = $this->deny($request, false)) !== null) {
            return $deny;
        }
        $got = [];
        $admins = null;
        foreach (['billing', 'partner'] as $svc) {
            $r = $this->call($request, $svc, 'GET', '');
            $data = $r['status'] === 200 ? ($r['body']['data'] ?? []) : [];
            foreach ((array) ($data['items'] ?? []) as $it) {
                $got[$it['item'] ?? ''] = $it;
            }
            $admins = $svc === 'partner' ? ($data['admins'] ?? null) : $admins;
        }
        $items = [];
        foreach (self::ITEMS as $item => $svc) {
            $items[] = $svc === 'gateway' ? $this->egress()
                : ($got[$item] ?? ['item' => $item, 'state' => 'UNKNOWN', 'version' => 0, 'fields' => (object) [], 'message' => '现在读不到这一项的状态，请稍后刷新。']);
        }
        $super = $this->isSuper($request);

        return $this->out(200, ['code' => 'OK', 'message' => 'ok', 'data' => [
            'items' => $items,
            'can_edit' => $super,
            'admins' => $super ? $admins : null,
            'done' => count(array_filter($items, static fn (array $i): bool => $i['state'] === 'OK')),
            'total' => count($items),
        ]]);
    }

    public function save(Request $request, string $item): JsonResponse
    {
        return $this->write($request, $item, 'PUT', '/'.$item, ['version' => $request->input('version'), 'values' => (object) (array) $request->input('values', [])]);
    }

    public function act(Request $request, string $item, string $action): JsonResponse
    {
        if ($action === 'preview' && $item !== 'BANK_TRANSFER') {
            return $this->fail(404, 'NOT_FOUND', '没有这个操作');
        }

        return $this->write($request, $item, 'POST', '/'.$item.'/'.$action, ['version' => $request->input('version')] + ($request->boolean('confirmed') ? ['confirmed' => true] : []));
    }

    public function reviewer(Request $request): JsonResponse
    {
        return $this->write($request, 'REVIEWER', $request->isMethod('DELETE') ? 'DELETE' : 'POST', '/reviewer', ['user_id' => $request->input('user_id')]);
    }

    private function write(Request $request, string $item, string $method, string $path, array $body): JsonResponse
    {
        if (($deny = $this->deny($request, true)) !== null) {
            return $deny;
        }
        $svc = self::ITEMS[$item] ?? null;
        if ($svc === null || $svc === 'gateway') {
            return $this->fail(404, 'NOT_FOUND', '没有这一项');
        }
        $r = $this->call($request, $svc, $method, $path, $body);

        return $this->out($r['status'], $r['body']);
    }

    private function deny(Request $request, bool $write): ?JsonResponse
    {
        if (! (bool) config('jdy2_launch.enabled', true)) {
            return $this->fail(404, 'HTTP_404', '资源不存在');
        }
        if (! BillingContext::isPlatformAdmin($request)) {
            return $this->fail(403, 'PLATFORM_ONLY', '只有平台企业的管理员可以查看。');
        }
        if (! $write) {
            return null;
        }
        if (! $this->isSuper($request)) {
            Log::warning('jdy2_launch.denied', ['user_id' => GatewayIdentity::userId($request), 'path' => $request->path()]);

            return $this->fail(403, 'SUPER_ADMIN_REQUIRED', '只有平台的超级管理员可以修改。');
        }
        $tfa = Jdy2OpsSecondFactor::check($request, Jdy2OpsActor::of($request)['staff_id']);

        return $tfa['ok'] ? null : $this->fail(403, $tfa['code'], $tfa['message']);
    }

    /** 代客 / 委托会话不算本人 */
    private function isSuper(Request $request): bool
    {
        return ! is_array($request->attributes->get('jdy2_delegate')) && BillingContext::isPlatformAdmin($request) && BillingContext::companyRole($request) === BillingContext::ROLE_SUPER_ADMIN;
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function call(Request $request, string $svc, string $method, string $path, ?array $body = null): array
    {
        $base = rtrim((string) config('atomic.'.$svc.'_url', ''), '/');
        $token = (string) config('atomic.'.$svc.'_gateway_token', '');
        $down = ['status' => 503, 'body' => ['code' => 'UPSTREAM_UNAVAILABLE', 'message' => '服务暂时不可用，没有做任何修改，请稍后再试。', 'data' => null]];
        if ($base === '' || $token === '') {
            return $down;
        }
        $me = (array) $request->attributes->get('jdy2_me', []);
        $name = (string) ($me['display_name'] ?? $me['username'] ?? '');
        $email = (string) ($me['email'] ?? '');
        try {
            $r = Http::withHeaders([
                'Accept' => 'application/json',
                $svc === 'billing' ? 'X-Billing-Gateway-Token' : 'X-Partner-Gateway-Token' => $token,
                'X-Company-Id' => (string) GatewayIdentity::companyId($request),
                'X-User-Id' => (string) GatewayIdentity::userId($request),
                'X-Company-Role' => BillingContext::companyRole($request),
                'X-Platform-Admin' => '1',
                'X-Operator-Name' => rawurlencode(mb_substr($name, 0, 64)),
                'X-Operator-Email' => filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '',
                'X-Forwarded-For' => (string) $request->ip(),
            ])->connectTimeout(3)->timeout($method === 'GET' ? 8 : 50)->send($method, $base.'/api/v1/launch'.$path, $body === null ? [] : ['json' => $body]);
            $json = $r->json();
        } catch (Throwable $e) {
            // 只记异常类型：消息里可能带请求内容
            Log::warning('jdy2_launch.unavailable', ['service' => $svc, 'error' => $e::class]);

            return $method === 'GET' ? $down : ['status' => 504, 'body' => ['code' => 'UPSTREAM_TIMEOUT', 'message' => '等太久没有结果，请刷新页面看看最新状态。', 'data' => null]];
        }

        return is_array($json) && isset($json['code']) ? ['status' => $r->status(), 'body' => $json] : $down;
    }

    /** @return array<string, mixed> */
    private function egress(): array
    {
        $ips = (array) config('jdy2_launch.egress_ips', []);

        return ['item' => 'EGRESS_IP', 'state' => $ips === [] ? 'EMPTY' : 'OK', 'version' => 0, 'fields' => (object) [], 'ips' => $ips,
            'message' => $ips === [] ? '还没有登记服务器的出口 IP，请联系技术人员在部署配置里填写。' : null];
    }

    private function out(int $status, array $body): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_UNICODE);
    }

    private function fail(int $status, string $code, string $message): JsonResponse
    {
        return $this->out($status, ['code' => $code, 'message' => $message, 'data' => null]);
    }
}
