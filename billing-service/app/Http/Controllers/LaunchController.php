<?php

namespace App\Http\Controllers;

use App\Billing\AuditLogger;
use App\Billing\Launch\LaunchService;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 上线准备 · 收款部分（product/32 C1）。只有网关 /api/v1/ops/launch 会调到这里（网关已做：平台超管、本人二次验证）；
 * 这里再判一次平台企业的超级管理员。返回里没有明文密钥；审计只记掩码和指纹。
 */
class LaunchController extends Controller
{
    public function __construct(
        private readonly LaunchService $launch,
        private readonly AuditLogger $audit,
    ) {}

    public function index(): JsonResponse
    {
        return Api::ok(['items' => array_map(fn (string $i) => $this->launch->present($i), ['BANK_TRANSFER', 'WECHAT_PAY', 'ALIPAY', 'HUIFU'])]);
    }

    public function save(Request $request, string $item): JsonResponse
    {
        $this->assertSuper($request);
        $before = $this->launch->auditView($item);
        $out = $this->launch->save($item, $this->version($request), (array) $request->input('values', []), $this->uid($request), $this->name($request));
        $this->audit->log($request, 'launch.save', 'launch', $item, $before, $this->launch->auditView($item));

        return Api::ok($out);
    }

    public function act(Request $request, string $item, string $action): JsonResponse
    {
        $this->assertSuper($request);
        $version = $this->version($request);
        if ($action === 'preview') {
            $values = $this->launch->preview($item, $version);
            $this->audit->log($request, 'launch.preview', 'launch', $item, null, null);

            return Api::ok(['values' => $values])->header('Cache-Control', 'no-store');
        }
        $out = $action === 'test'
            ? $this->launch->test($item, $version, $request->boolean('confirmed'))
            : $this->launch->disable($item, $version, $this->uid($request), $this->name($request));
        $this->audit->log($request, 'launch.'.$action, 'launch', $item, null, ['state' => $out['state'], 'code' => $out['code'], 'customer_visible' => $out['customer_visible']] + $this->launch->auditView($item));

        return Api::ok($out);
    }

    /** 内部：别的应用机来问「你读得到这一版吗」 */
    public function verify(Request $request): JsonResponse
    {
        return Api::ok(['ok' => $this->launch->hostCheck((string) $request->input('item'), (int) $request->input('rev'))]);
    }

    private function assertSuper(Request $request): void
    {
        if ($request->attributes->get('role') !== 'super_admin') {
            throw new BillingException('SUPER_ADMIN_REQUIRED', '只有平台的超级管理员可以修改', 403);
        }
    }

    private function version(Request $request): int
    {
        $v = $request->input('version');
        if (! is_int($v) || $v < 0) {
            throw BillingException::invalid('VERSION_REQUIRED', '请刷新页面后再操作');
        }

        return $v;
    }

    private function uid(Request $request): int
    {
        return (int) $request->attributes->get('user_id', 0);
    }

    private function name(Request $request): string
    {
        return mb_substr(trim(rawurldecode((string) $request->headers->get('X-Operator-Name', ''))), 0, 64);
    }
}
