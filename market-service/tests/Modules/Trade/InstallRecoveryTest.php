<?php

namespace Tests\Modules\Trade;

use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 安装失败不再卡死（product/fix-handoff/M1 问题 1）。假 installer 照真的行为写：同一个幂等键原样还回旧任务（含已失败的）、
 * 重试 = 新建一条任务并返回新任务号、任务可查状态。
 */
class InstallRecoveryTest extends TestCase
{
    use BillingFake;

    /** @var array<string, array> task_id => 任务 */
    private array $tasks = [];

    /** @var array<string, string> 幂等键 => task_id */
    private array $keys = [];

    private bool $down = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['market.system_operator_id' => 900]);
        Http::fake(function ($r) {
            if (! str_contains($r->url(), 'installer.test') || ! preg_match('#/market/tasks(?:/(\w+)(/retry)?)?(?:\?|$)#', $r->url(), $m)) {
                return null;
            }
            if ($this->down) {
                return Http::response('boom', 500);
            }
            $id = $m[1] ?? '';
            if ($r->method() === 'POST' && $id === '') {
                $hit = $this->keys[$r['idempotency_key']] ?? null;
                $new = $hit ?? $this->newTask(['license_id' => $r['license_id'], 'task_type' => $r['task_type']]);
                $this->keys[$r['idempotency_key']] = $new;

                return Http::response(['code' => 'OK', 'data' => ['task_id' => $new, 'status' => $this->tasks[$new]['status'], 'replayed' => $hit !== null]]);
            }
            if (! isset($this->tasks[$id])) {
                return Http::response(['code' => 'NOT_FOUND', 'message' => '任务不存在'], 404);
            }
            if (isset($m[2])) {
                if ($this->tasks[$id]['status'] !== 'FAILED') {
                    return Http::response(['code' => 'STATE_CONFLICT', 'message' => '只有失败的任务能重试'], 409);
                }
                $new = $this->newTask(['license_id' => $this->tasks[$id]['license_id'], 'task_type' => $this->tasks[$id]['task_type']]);

                return Http::response(['code' => 'OK', 'data' => ['task_id' => $new, 'status' => 'PENDING', 'task_type' => $this->tasks[$new]['task_type'], 'retry_of' => $id]]);
            }

            return Http::response(['code' => 'OK', 'data' => $this->tasks[$id]]);
        });
        $this->fakeServices();
    }

    private function newTask(array $t): string
    {
        $id = (string) (500 + count($this->tasks));
        $this->tasks[$id] = $t + ['task_id' => $id, 'status' => 'PENDING', 'error' => null, 'result' => [], 'installation_id' => null];

        return $id;
    }

    /** installer 那边结束了；$send = false 模拟事件丢了 */
    private function finish(string $id, string $status, array $result = [], bool $send = true): void
    {
        $this->tasks[$id] = ['status' => $status, 'result' => $result, 'installation_id' => $result['installation_id'] ?? null] + $this->tasks[$id];
        if ($send) {
            $ok = $status === 'SUCCEEDED';
            $this->event($id, 'installation.'.($ok ? (($result['outcome'] ?? '') === 'partial' ? 'partial' : 'succeeded') : 'rolled_back'), ['error' => $result['errors'][0]['message'] ?? null]);
        }
    }

    private function event(string $id, string $type, array $data = []): void
    {
        $this->postJson('/api/v1/internal/market/installer-events', ['event_uid' => $id.$type.bin2hex(random_bytes(3)), 'type' => $type, 'company_id' => 5, 'task_id' => $id,
            'license_id' => $this->tasks[$id]['license_id'], 'installation_id' => $this->tasks[$id]['installation_id'], 'data' => $data], $this->internal('installer'))->assertOk();
    }

    private const BOOM = ['outcome' => 'failed', 'errors' => [['message' => 'Server Error']]];

    private function line(string $no, int $lineNo = 1): object
    {
        return DB::table('mkt_order_lines')->where('order_no', $no)->where('line_no', $lineNo)->first();
    }

    /** 免费应用：下单即付，点安装，返回 [订单号, 授权 id, 任务号] */
    private function freeInstall(): array
    {
        [, $sid] = $this->makeProduct([], ['pricing_mode' => 'FREE', 'license_type' => 'FREE', 'list_price_cents' => 0]);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $lid = (int) $this->line($no)->license_id;

        return [$no, $lid, $this->install($lid)];
    }

    private function install(int $lid): string
    {
        return (string) $this->postJson("/api/v1/market/licenses/{$lid}/install", ['target' => ['kind' => 'new_system']], $this->gw(5))->assertOk()->json('data.task_id');
    }

    private function sweep(): void
    {
        $this->artisan('market:trade-sweep')->assertExitCode(0);
    }

    /** 正式站 4 号订单：失败后客户又点一次安装，必须真的重新装，不能拿回旧的失败任务 */
    public function test_reinstall_after_failure_creates_a_new_task(): void
    {
        [$no, $lid, $t1] = $this->freeInstall();
        $this->finish($t1, 'FAILED', self::BOOM);
        $this->assertSame('INSTALL_FAILED', $this->line($no)->status);
        $t2 = $this->install($lid);
        $this->assertNotSame($t1, $t2, '拿回了已经失败的旧任务，不会再有事件来，订单就卡住了');
        $this->assertSame('RUNNING', DB::table('lic_tasks')->where('task_id', $t2)->value('status'));
        $this->finish($t2, 'SUCCEEDED', ['outcome' => 'succeeded', 'installation_id' => '77']);
        $this->assertSame('DELIVERED', $this->line($no)->status);
        $this->assertSame('DELIVERED', DB::table('mkt_orders')->where('order_no', $no)->value('status'));
    }

    /** 正式站 2 号订单：自动重试是 installer 的新任务，任务号要跟着换，旧任务行不能停在 RUNNING */
    public function test_auto_retry_tracks_the_new_task(): void
    {
        [$no, , $t1] = $this->freeInstall();
        $this->finish($t1, 'FAILED', self::BOOM);
        $this->travel(2)->minutes();
        $this->sweep();
        $t2 = (string) $this->line($no)->task_id;
        $this->assertNotSame($t1, $t2);
        $this->assertSame(['FAILED', 'RUNNING'], [DB::table('lic_tasks')->where('task_id', $t1)->value('status'), DB::table('lic_tasks')->where('task_id', $t2)->value('status')]);
        // 旧任务迟到的失败不影响正在装的新任务
        $this->event($t1, 'installation.failed', ['error' => 'late']);
        $this->assertSame('INSTALLING', $this->line($no)->status);
        $this->finish($t2, 'FAILED', self::BOOM);
        $this->assertSame('INSTALL_FAILED', $this->line($no)->status);
        $this->assertSame(0, DB::table('lic_tasks')->where('status', 'RUNNING')->count());
        $this->travelBack();
    }

    /** 事件丢了 / 任务没了：定时任务去问 installer，不会永远「安装中」；installer 连不上时什么都不改 */
    public function test_lost_event_is_reconciled(): void
    {
        [$a, , $ta] = $this->freeInstall();
        [$b, , $tb] = $this->freeInstall();
        [$c, , $tc] = $this->freeInstall();
        [$d] = $this->freeInstall();
        $this->finish($ta, 'SUCCEEDED', ['outcome' => 'succeeded', 'installation_id' => '81'], false);
        $this->finish($tb, 'FAILED', self::BOOM, false);
        unset($this->tasks[$tc]);
        $this->sweep();
        $this->assertSame('INSTALLING', $this->line($a)->status, '没到观察时间不动');
        $this->travel(11)->minutes();
        $this->down = true;
        $this->sweep();
        $this->assertSame('INSTALLING', $this->line($b)->status);
        $this->down = false;
        $this->sweep();
        $this->assertSame(['DELIVERED', 'INSTALL_FAILED', 'INSTALL_FAILED', 'INSTALLING'], [$this->line($a)->status, $this->line($b)->status, $this->line($c)->status, $this->line($d)->status]);
        $this->travelBack();
    }

    /** 三次自动重试用完 → 通知客户（能看懂的原因）和平台 → 48 小时后免费订单也能收场 */
    public function test_customer_and_platform_are_told_and_free_order_ends(): void
    {
        [$no] = $this->freeInstall();
        $this->finish((string) $this->line($no)->task_id, 'FAILED', self::BOOM);
        $this->assertSame(0, DB::table('mkt_notifications')->where('event', 'market.install.customer_failed')->count(), '还会自动重试，先不打扰');
        foreach ([1, 2, 3] as $i) {
            $this->travel(40)->minutes();
            $this->sweep();
            $this->assertSame('INSTALLING', $this->line($no)->status, 'retry '.$i);
            $this->finish((string) $this->line($no)->task_id, 'FAILED', self::BOOM);
        }
        $l = $this->line($no);
        $this->assertNull($l->next_retry_at);
        $n = DB::table('mkt_notifications')->where('event', 'market.install.customer_failed')->first();
        $this->assertSame([5, 10], [(int) $n->company_id, (int) $n->user_id]);
        $this->assertStringContainsString('临时出错', $n->content);
        $this->assertStringNotContainsString('Server Error', $n->content);
        $this->assertSame([1, 900], [(int) DB::table('mkt_notifications')->where('event', 'market.install.failed')->value('company_id'), (int) DB::table('mkt_notifications')->where('event', 'market.install.failed')->value('user_id')]);
        $this->travel(49)->hours();
        $this->sweep();
        $this->assertSame('REFUNDED', DB::table('mkt_orders')->where('order_no', $no)->value('status'));
        $this->travelBack();
    }

    /** 客户在订单里看到原因、能重试；别的企业、普通成员不行；连点两次只装一次 */
    public function test_customer_sees_reason_and_retries(): void
    {
        [$no, , $t1] = $this->freeInstall();
        $this->finish($t1, 'FAILED', self::BOOM);
        $o = $this->getJson("/api/v1/market/orders/{$no}", $this->gw(5))->assertOk()->json('data');
        $this->assertTrue($o['lines'][0]['install']['can_retry']);
        $this->assertStringContainsString('临时出错', $o['lines'][0]['install']['reason']);
        $this->assertStringNotContainsString('Server Error', json_encode($o['logs'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $this->getJson('/api/v1/market/orders', $this->gw(5))->json('data.items.0.failed_lines'));
        $url = "/api/v1/market/orders/{$no}/lines/1/retry-install";
        $this->postJson($url, [], $this->gw(6))->assertStatus(404);
        $this->postJson($url, [], $this->gw(5, 11, 'member'))->assertStatus(403);
        $before = count($this->tasks);
        $t2 = $this->postJson($url, [], $this->gw(5))->assertOk()->json('data.task_id');
        $this->postJson($url, [], $this->gw(5))->assertStatus(409)->assertJsonPath('code', 'INSTALL_IN_PROGRESS');
        $this->assertSame($before + 1, count($this->tasks));
        $this->finish($t2, 'SUCCEEDED', ['outcome' => 'succeeded', 'installation_id' => '90']);
        $this->postJson($url, [], $this->gw(5))->assertStatus(409);
        $this->assertSame('DELIVERED', $this->line($no)->status);
    }

    /** 重试时 installer 连不上：回到「安装失败」，不丢、不算次数；恢复后自动重试能接上 */
    public function test_retry_when_installer_is_down(): void
    {
        [$no, , $t1] = $this->freeInstall();
        $this->finish($t1, 'FAILED', self::BOOM);
        $this->down = true;
        $this->postJson("/api/v1/market/orders/{$no}/lines/1/retry-install", [], $this->gw(5))->assertStatus(503);
        $this->assertSame('INSTALL_FAILED', $this->line($no)->status);
        $this->travel(2)->minutes();
        $this->sweep();
        $this->assertSame(['INSTALL_FAILED', 0], [$this->line($no)->status, (int) $this->line($no)->retry_count]);
        $this->down = false;
        $this->travel(6)->minutes();
        $this->sweep();
        $this->assertSame('INSTALLING', $this->line($no)->status);
        $this->travelBack();
    }

    /** 只装上一部分：也算没装好，能继续补装，不会停在「安装中」 */
    public function test_partial_install_can_be_topped_up(): void
    {
        [$no, , $t1] = $this->freeInstall();
        $this->finish($t1, 'SUCCEEDED', ['outcome' => 'partial', 'installation_id' => '95']);
        $this->assertSame('INSTALL_FAILED', $this->line($no)->status);
        $this->event($t1, 'installation.succeeded');
        $this->assertSame('DELIVERED', $this->line($no)->status);
    }

    /** 授权已收回、售后处理中：不重试 */
    public function test_retry_is_refused_after_refund_or_during_aftersale(): void
    {
        [$no, $lid, $t1] = $this->freeInstall();
        $this->finish($t1, 'FAILED', self::BOOM);
        $url = "/api/v1/market/orders/{$no}/lines/1/retry-install";
        DB::table('mkt_order_lines')->where('order_no', $no)->update(['aftersale_open' => true]);
        $this->postJson($url, [], $this->gw(5))->assertStatus(409);
        DB::table('mkt_order_lines')->where('order_no', $no)->update(['aftersale_open' => false]);
        DB::table('lic_licenses')->where('id', $lid)->update(['state' => 'REVOKED']);
        $this->postJson($url, [], $this->gw(5))->assertStatus(409);
        $this->travel(2)->minutes();
        $this->sweep();
        $this->assertNull($this->line($no)->next_retry_at, '转人工，不再每分钟空转');
        $this->assertSame(1, count($this->tasks));
        $this->travelBack();
    }

    /** 付费订单：自动退款已提交、等平台审批时不能再装，否则审批通过会把刚装好的收回 */
    public function test_retry_is_refused_while_refund_is_pending(): void
    {
        $this->refundMode = 'PENDING';
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 6000]);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->billingPaid($no);
        $this->sweep();
        $lid = (int) $this->line($no)->license_id;
        $t1 = $this->install($lid);
        $this->finish($t1, 'FAILED', self::BOOM);
        DB::table('mkt_order_lines')->where('order_no', $no)->update(['next_retry_at' => null, 'failed_at' => Clock::now()->subHours(49)->format('Y-m-d H:i:s')]);
        $this->sweep();
        $this->assertSame('SUBMITTED', DB::table('mkt_refunds')->where('order_no', $no)->value('status'));
        $this->postJson("/api/v1/market/orders/{$no}/lines/1/retry-install", [], $this->gw(5))->assertStatus(409);
        $this->postJson("/api/v1/market/licenses/{$lid}/install", ['target' => ['kind' => 'new_system']], $this->gw(5))->assertStatus(409);
        $this->assertFalse($this->getJson("/api/v1/market/orders/{$no}", $this->gw(5))->json('data.lines.0.install.can_retry'));
        $this->assertSame(1, count($this->tasks));
    }

    /** 平台：订单里重试、在安装任务页按任务号重试，都会同步到订单 */
    public function test_platform_retry_keeps_order_in_sync(): void
    {
        [$no, , $t1] = $this->freeInstall();
        $this->finish($t1, 'FAILED', self::BOOM);
        $this->postJson("/api/v1/market/admin/installer/tasks/{$t1}/retry", [], $this->gw(5))->assertStatus(403);
        $t2 = $this->postJson("/api/v1/market/admin/installer/tasks/{$t1}/retry", [], $this->admin())->assertOk()->json('data.task_id');
        $this->assertSame([$t2, 'INSTALLING'], [(string) $this->line($no)->task_id, $this->line($no)->status]);
        $this->finish($t2, 'FAILED', self::BOOM);
        $d = $this->getJson("/api/v1/market/admin/orders/{$no}", $this->admin())->assertOk()->json('data');
        $this->assertStringContainsString('Server Error', json_encode($d['logs']), '平台看原文');
        $t3 = $this->postJson("/api/v1/market/admin/orders/{$no}/lines/1/retry-install", [], $this->admin())->assertOk()->json('data.task_id');
        $this->assertSame($t3, (string) $this->line($no)->task_id);
        $this->assertTrue(DB::table('mkt_audit_logs')->where('action', 'order.install.retry')->exists());
    }

    /** 依赖行：前一行失败后重试成功，被挡住的行要继续往下走 */
    public function test_blocked_line_resumes_after_dependency_is_delivered(): void
    {
        [$no, , $t1] = $this->freeInstall();
        $l = (array) $this->line($no);
        unset($l['id']);
        DB::table('mkt_order_lines')->insert(['line_no' => 2, 'depends_on_line_no' => 1, 'status' => 'PENDING', 'license_id' => null, 'task_id' => null] + $l);
        $this->finish($t1, 'FAILED', self::BOOM);
        $this->assertSame('BLOCKED', $this->line($no, 2)->status);
        $t2 = $this->postJson("/api/v1/market/orders/{$no}/lines/1/retry-install", [], $this->gw(5))->assertOk()->json('data.task_id');
        $this->finish($t2, 'SUCCEEDED', ['outcome' => 'succeeded', 'installation_id' => '91']);
        $this->assertSame('TO_INSTALL', $this->line($no, 2)->status);
    }

    /** 早期卡住的订单：定时任务不碰，命令默认只看不改；--apply 后客户重新有 48 小时，不会马上被自动退掉 */
    public function test_reconcile_command_heals_old_stuck_order(): void
    {
        [$no, , $t1] = $this->freeInstall();
        $this->finish($t1, 'FAILED', self::BOOM);
        // 还原 4 号订单的样子：行是安装中，任务行是 FAILED
        DB::table('mkt_order_lines')->where('order_no', $no)->update(['status' => 'INSTALLING']);
        $this->travel(6)->days();
        $this->sweep();
        $this->assertSame('INSTALLING', $this->line($no)->status);
        $this->artisan('market:install-reconcile', ['--order' => $no])->assertExitCode(0);
        $this->assertSame('INSTALLING', $this->line($no)->status);
        $this->artisan('market:install-reconcile', ['--order' => $no, '--apply' => true])->assertExitCode(0);
        $l = $this->line($no);
        $this->assertSame(['INSTALL_FAILED', null], [$l->status, $l->next_retry_at]);
        $this->assertGreaterThan(Clock::now()->subMinute()->format('Y-m-d H:i:s'), $l->failed_at);
        $this->assertSame(1, DB::table('mkt_notifications')->where('event', 'market.install.customer_failed')->count());
        $this->sweep();
        $this->assertSame('INSTALL_FAILED', $this->line($no)->status);
        $this->postJson("/api/v1/market/orders/{$no}/lines/1/retry-install", [], $this->gw(5))->assertOk();
        $this->travelBack();
    }

    /** 卡住的订单，客户自己点安装也能走出来 */
    public function test_customer_can_install_again_from_stuck_state(): void
    {
        [$no, $lid, $t1] = $this->freeInstall();
        $this->finish($t1, 'FAILED', self::BOOM);
        DB::table('mkt_order_lines')->where('order_no', $no)->update(['status' => 'INSTALLING']);
        $this->assertNotSame($t1, $this->install($lid));
        $this->assertSame('INSTALLING', $this->line($no)->status);
    }
}
