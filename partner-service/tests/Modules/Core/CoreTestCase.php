<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Services\PartnerLifecycle;
use Database\Seeders\CoreSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Core 测试基类：灌 Core 种子；billing 全部用 Http::fake 模拟，并按顺序记下每次调用（$this->billingCalls），
 * 用来断言退出结算的资金调用顺序等。
 */
abstract class CoreTestCase extends TestCase
{
    /** @var list<array{method:string, path:string, body:array}> */
    protected array $billingCalls = [];

    /** 可在用例里改：GET typed-wallets 返回的余额（分） */
    protected array $wallets = ['DEPOSIT' => 100000000, 'PREPAID' => 300000];

    protected int $orderSeq = 0;

    /**
     * X1（R1 P1-5）：假 billing 记下建过的单，GET /orders/{no} 按这里回（回调要回查 billing 订单）。
     * order_no => [company_id, type, amount_cents, status, penalty?, refunded_cents?]
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $billingOrders = [];

    /** oss 假文件：id => [owner_company_id, mime, bytes] */
    protected array $ossFiles = [];

    /** true 时 billing 一律 503（模拟故障） */
    protected bool $billingDown = false;

    /** true 时建单照常建成、但应答丢失（503），用来重现「钱能付、本地没单号」 */
    protected bool $loseCreateReply = false;

    /** true 时按幂等键反查一律 503 */
    protected bool $lookupDown = false;

    /** true 时假 billing 按真实规则回放幂等键、关单改状态（已付的 409）；默认保持老用例的宽松行为 */
    protected bool $strictBilling = false;

    /** 测试自定义 billing 应答：fn (string $method, string $path, array $body, int $companyId): ?\Illuminate\Http\Client\Response|PromiseInterface，返回 null 走默认 */
    protected ?\Closure $billingHook = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreSeeder::class);
        // V2（N1）：旧档位不再由生产种子创建；Core 引擎的老用例用旧目录当「配了收费档的平台」测（见 Tests\Fixtures\LegacyCatalogSeeder）
        $this->seed(\Tests\Fixtures\LegacyCatalogSeeder::class);
        $this->fakeBilling();
    }

    protected function fakeBilling(): void
    {
        Http::fake([
            'billing.test/*' => function (HttpRequest $r) {
                $path = (string) preg_replace('#^.*/api/v1/internal/billing#', '', $r->url());
                if ($this->billingDown) {
                    return Http::response(['code' => 'ERR', 'message' => 'down'], 503);
                }
                $this->billingCalls[] = ['method' => $r->method(), 'path' => strtok($path, '?'), 'body' => $r->data()];
                $ok = fn (array $data) => Http::response(['code' => 'OK', 'message' => 'ok', 'data' => $data]);
                if ($this->billingHook !== null && ($custom = ($this->billingHook)($r->method(), (string) strtok($path, '?'), $r->data(), (int) ($r->header('X-Company-Id')[0] ?? 0))) !== null) {
                    return $custom;
                }
                if ($r->method() === 'GET' && str_starts_with($path, '/typed-wallets/')) {
                    $list = [];
                    foreach ($this->wallets as $code => $cents) {
                        $list[] = ['wallet_code' => $code, 'available_cents' => $cents, 'gift_cents' => 0, 'frozen_cents' => 0];
                    }

                    return $ok(['wallets' => $list]);
                }
                if ($r->method() === 'GET' && strtok($path, '?') === '/orders-by-key') {
                    if ($this->lookupDown) {
                        return Http::response(['code' => 'ERR', 'message' => 'down'], 503);
                    }
                    parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
                    $o = collect($this->billingOrders)->first(fn ($o) => ($o['idempotency_key'] ?? null) === ($q['idempotency_key'] ?? ''));

                    return $ok(['found' => $o !== null, 'order' => $o]);
                }
                if ($this->strictBilling && $r->method() === 'POST' && preg_match('#^/orders/([^/?]+)/close$#', $path, $mm) && isset($this->billingOrders[$mm[1]])) {
                    if ($this->billingOrders[$mm[1]]['status'] === 'PAID') {
                        return Http::response(['code' => 'STATE_CONFLICT', 'message' => '只有待支付的订单能关闭', 'data' => ['state' => 'PAID']], 409);
                    }
                    $this->billingOrders[$mm[1]]['status'] = 'CLOSED';

                    return $ok($this->billingOrders[$mm[1]]);
                }
                if ($this->strictBilling && $r->method() === 'POST' && $path === '/orders') {
                    $old = collect($this->billingOrders)->first(fn ($o) => ($o['idempotency_key'] ?? null) === $r->data()['idempotency_key']);
                    if ($old !== null && $this->loseCreateReply) {
                        return Http::response('', 504);
                    }
                    if ($old !== null) {
                        return $old['amount_cents'] === (int) $r->data()['amount_cents'] ? $ok($old + ['duplicate' => true])
                            : Http::response(['code' => 'IDEMPOTENCY_CONFLICT', 'message' => '这个幂等键已经建过另一张单', 'data' => ['order_no' => $old['order_no']]], 409);
                    }
                }
                if ($r->method() === 'POST' && ($path === '/orders' || $path === '/penalties')) {
                    $this->orderSeq++;
                    $no = ($path === '/penalties' ? 'PN' : 'BO').str_pad((string) $this->orderSeq, 6, '0', STR_PAD_LEFT);
                    $this->billingOrders[$no] = [
                        'order_no' => $no, 'company_id' => (int) ($r->data()['company_id'] ?? $r->header('X-Company-Id')[0] ?? 0),
                        'type' => $path === '/penalties' ? 'PENALTY' : ($r->data()['type'] ?? null), 'amount_cents' => (int) ($r->data()['amount_cents'] ?? 0),
                        'status' => 'PENDING', 'refunded_cents' => 0,
                        'idempotency_key' => $r->data()['idempotency_key'] ?? null, 'ref_type' => $r->data()['ref_type'] ?? null, 'ref_id' => $r->data()['ref_id'] ?? null,
                    ] + ($path === '/penalties' ? ['penalty' => ['status' => 'FROZEN']] : []);

                    if ($this->loseCreateReply) {
                        return Http::response('', 504);
                    }

                    return $ok(['order_no' => $no, 'status' => 'PENDING', 'amount_cents' => $r->data()['amount_cents'] ?? 0, 'pay_url' => '/pay']
                        + ($path === '/penalties' ? ['type' => 'PENALTY', 'penalty' => ['status' => 'FROZEN']] : []));
                }
                if ($r->method() === 'GET' && preg_match('#^/orders/([^/?]+)$#', (string) strtok($path, '?'), $mm)) {
                    $o = $this->billingOrders[rawurldecode($mm[1])] ?? null;

                    return $o === null ? Http::response(['code' => 'ORDER_NOT_FOUND', 'message' => '订单不存在'], 404) : $ok($o);
                }
                if ($r->method() === 'POST' && $path === '/gifts') {
                    $items = [];
                    foreach ((array) ($r->data()['items'] ?? []) as $i => $it) {
                        // H.md：ref = 幂等键@序号；kind 按物品（COUPON 的 ref 是券 id）
                        $kind = match ($it['type'] ?? '') { 'COUPON' => 'COUPON', 'EDITION_MONTHS' => 'EDITION', 'CASH' => 'GIFT_CASH', default => 'PACK' };
                        $items[] = ['item_code' => $it['item_code'] ?? (string) $i, 'ref' => $kind === 'COUPON' ? 'CP'.(900 + $i) : ($r->data()['idempotency_key'] ?? 'k').'@'.$i, 'kind' => $kind];
                    }

                    return $ok(['items' => $items]);
                }

                return $ok(['ok' => true]);
            },
            'oss.test/*' => function (HttpRequest $r) {
                if (preg_match('#/internal/jdy2/oss/files/(\d+)/owner$#', $r->url(), $mm)) {
                    $f = $this->ossFiles[(int) $mm[1]] ?? null;

                    return Http::response($f ? ['found' => true, 'enterprise_id' => $f[0], 'trashed' => false] : ['found' => false]);
                }
                if (preg_match('#/oss/files/(\d+)/content$#', $r->url(), $mm) && isset($this->ossFiles[(int) $mm[1]])) {
                    $f = $this->ossFiles[(int) $mm[1]];

                    return Http::response(['content_base64' => base64_encode($f[2]), 'mime_type' => $f[1]]);
                }

                return Http::response(['message' => 'not found'], 404);
            },
            '*' => Http::response(['code' => 'OK', 'data' => []]),
        ]);
    }

    /** 假 billing 里登记 / 改一张单（回调回查用）；没建过的单直接登记 */
    protected function billingOrder(string $no, array $attrs): void
    {
        $this->billingOrders[$no] = $attrs + ($this->billingOrders[$no] ?? ['order_no' => $no, 'refunded_cents' => 0]);
    }

    /** 本地 pt_billing_orders 有这张单时，假 billing 里把它标成 PAID（金额 / 企业 / 类型和本地一致） */
    protected function markBillingPaid(string $no, array $extra = []): void
    {
        $l = DB::table('pt_billing_orders')->where('order_no', $no)->first();
        $this->billingOrder($no, $extra + ($l !== null ? ['company_id' => (int) $l->company_id, 'type' => $l->type, 'amount_cents' => (int) $l->amount_cents] : []) + ['status' => 'PAID']);
    }

    /** billing → partner 回调专用口令的请求头（R1 P1-5） */
    protected function callbackHeaders(): array
    {
        return ['X-Partner-Internal-Token' => 'test-billing-callback-token', 'X-Service-Name' => 'billing-service', 'Accept' => 'application/json'];
    }

    /**
     * 模拟 billing 发回调：先让假 billing 里这张单和回调说的一致（回调会回查 billing），再用回调专用口令 POST。
     * 想测「回查对不上」的用例直接用 postJson + callbackHeaders()。
     */
    protected function billingCallback(array $cb): \Illuminate\Testing\TestResponse
    {
        $no = (string) ($cb['order_no'] ?? '');
        $st = strtoupper((string) ($cb['status'] ?? ''));
        $local = DB::table('pt_billing_orders')->where('order_no', $no)->first();
        $base = $local !== null ? ['company_id' => (int) $local->company_id, 'type' => $local->type, 'amount_cents' => (int) $local->amount_cents]
            : ['company_id' => (int) ($cb['company_id'] ?? 100), 'type' => $cb['type'] ?? null, 'amount_cents' => (int) ($cb['amount_cents'] ?? 0)];
        $attrs = match ($st) {
            'PAID', 'SUCCESS' => ['status' => 'PAID'],
            'REFUNDED' => ['status' => 'PAID', 'refunded_cents' => PHP_INT_MAX],
            'CLOSED', 'CANCELLED', 'CANCELED', 'EXPIRED' => ['status' => 'CLOSED'],
            'FROZEN' => ['type' => 'PENALTY', 'status' => 'PENDING', 'penalty' => ['status' => 'FROZEN'] + (array) ($cb['penalty'] ?? [])],
            'EXECUTED' => ['type' => 'PENALTY', 'status' => 'PENDING', 'penalty' => ['status' => 'EXECUTED'] + (array) ($cb['penalty'] ?? [])],
            'REVERSED' => ['type' => 'PENALTY', 'status' => 'CANCELLED', 'penalty' => ['status' => 'REVERSED'] + (array) ($cb['penalty'] ?? [])],
            default => [],
        };
        if ($no !== '' && $attrs !== []) {
            $this->billingOrder($no, $attrs + $base);
        }

        return $this->postJson('/api/v1/internal/partner/billing-callback', $cb, $this->callbackHeaders());
    }

    /** 把用户放进资金审核岗（打开岗位校验的用例用） */
    protected function reviewPostMembers(array $userIds, string $post = 'PARTNER_REVIEW'): void
    {
        config(['partner.dual_review_post' => $post]);
        $pid = DB::table('pf_review_posts')->where('code', $post)->value('id')
            ?? DB::table('pf_review_posts')->insertGetId(['code' => $post, 'name' => '资金复核岗', 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        foreach ($userIds as $u) {
            DB::table('pf_review_post_members')->insertOrIgnore(['post_id' => $pid, 'user_id' => $u, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** @return list<string> 形如 "POST /typed-wallets/freeze" */
    protected function callSeq(?string $prefix = null): array
    {
        $out = [];
        foreach ($this->billingCalls as $c) {
            $line = $c['method'].' '.$c['path'];
            if ($prefix === null || str_contains($line, $prefix)) {
                $out[] = $line;
            }
        }

        return $out;
    }

    protected function lifecycle(): PartnerLifecycle
    {
        return app(PartnerLifecycle::class);
    }

    /** 建一个生效中的身份（缴费由平台豁免，等同 B 的流程通过） */
    protected function activeMembership(int $companyId, string $role = 'SW_SP', string $plan = 'SW_STD', ?string $subjectType = 'ENTERPRISE'): int
    {
        $sid = $this->lifecycle()->ensureSubject($companyId, null, $subjectType, '测试企业'.$companyId);
        $mid = $this->lifecycle()->createApplication($sid, $role, $plan, ['operator_id' => 10, 'invited' => true]);
        $this->lifecycle()->activate($mid, ['payment_waived' => true, 'operator_id' => 900]);

        return $mid;
    }

    /** 直接把身份放到某个状态（只用于状态机矩阵测试） */
    protected function forceStatus(int $mid, string $status): void
    {
        DB::table('pt_memberships')->where('id', $mid)->update([
            'status' => $status,
            'live_key' => in_array($status, ['EXITED', 'REJECTED', 'WITHDRAWN'], true) ? null : 1,
            'expires_at' => now()->addMonths(6),
        ]);
    }

    protected function subjectId(int $mid): int
    {
        return (int) DB::table('pt_memberships')->where('id', $mid)->value('subject_id');
    }
}
