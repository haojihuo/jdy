<?php

namespace Tests\Modules\Refund;

use App\Modules\Refund\Services\FirstInstalls;
use App\Modules\Refund\Services\RefundPrep;
use App\Modules\Refund\Services\RefundSwitches;
use App\Support\Clock;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Http;
use Jdy2\OpsClient\SameStaff;
use Tests\TestCase;

/** 退款规则（product/69）：开关、先卸载再退钱、断点续跑、特批、同意留证 */
class RefundRulesTest extends TestCase
{
    use \Tests\Modules\Trade\BillingFake;

    private array $tasks = [];

    /** @var array<string, array> 实例号 => 实例 */
    private array $insts = [];

    private array $residuals = [];

    private bool $down = false;

    /** @var list<string> 自动重试过的残留 */
    private array $retried = [];

    private bool $retryWorks = false;

    /** 安装服务还没动手就停下的原因：HAS_DATA / HAS_BUILT / COUNT_FAILED / NO_OPERATOR */
    private ?string $stopWhy = null;

    /** 卸载任务收下了，但回话丢了 */
    private bool $loseReply = false;

    /** 卸载任务的结果：done 马上卸完；run 一直在跑；fail 每次失败 */
    private string $uninstall = 'done';

    /** @var list<string> 发出去的卸载任务编号（去重后才算真的卸了一次） */
    private array $keys = [];

    /** 问安装记录的时候插进来做的事 */
    private ?\Closure $onAsk = null;

    /** billing 收到退款请求时直接拒绝 */
    private bool $billingRefuses = false;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(function (Request $r) {
            $url = $r->url();
            if ($this->billingRefuses && $r->method() === 'POST' && str_ends_with($url, '/refunds')) {
                return Http::response(['code' => 'STATE_CONFLICT', 'message' => '订单不能退'], 409);
            }
            if (! str_contains($url, 'installer.test')) {
                return null;
            }
            $this->onAsk !== null && str_contains($url, '/market/installations') && ($this->onAsk)();
            if ($this->down) {
                throw new ConnectionException('installer down');
            }
            $ok = fn ($d) => Http::response(['code' => 'OK', 'data' => $d]);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            if ($r->method() === 'POST' && str_ends_with($url, '/tasks') && $r['task_type'] === 'uninstall') {
                $k = (string) $r['idempotency_key'];
                $id = 'U'.substr(md5($k), 0, 8);
                if (! in_array($k, $this->keys, true)) {
                    $this->keys[] = $k;
                    $this->tasks[$id] = ['task_id' => $id, 'task_type' => 'uninstall', 'status' => ['done' => 'SUCCEEDED', 'run' => 'RUNNING', 'fail' => 'FAILED'][$this->uninstall], 'company_id' => 5, 'installation_id' => (string) $r['payload']['installation_id'], 'error' => $this->uninstall === 'fail' ? ($this->stopWhy ?? 'WORKER_INTERRUPTED') : null, 'license_id' => (int) $r['license_id'], 'result' => $this->uninstall === 'fail' && $this->stopWhy !== null ? ['error' => $this->stopWhy, 'rows' => 3, 'built' => '自己建的栏目 1 个'] : []];
                    $this->uninstall === 'done' && $this->insts[$r['payload']['installation_id']]['status'] = 'UNINSTALLED';
                }

                if ($this->loseReply) {
                    throw new ConnectionException('reply lost');
                }

                return $ok(['task_id' => $id, 'status' => 'PENDING']);
            }
            if (preg_match('#/residuals/(\d+)/retry#', $url, $m)) {
                $this->retried[] = $m[1];
                $this->retryWorks && $this->residuals = array_values(array_filter($this->residuals, fn ($x) => $x['id'] !== $m[1]));

                return $ok(['id' => $m[1], 'status' => $this->retryWorks ? 'RESOLVED' : 'OPEN', 'incomplete' => []]);
            }
            if ($r->method() !== 'GET') {
                return null;
            }
            if (preg_match('#/tasks/(\w+)\?#', $url, $m)) {
                return isset($this->tasks[$m[1]]) ? $ok($this->tasks[$m[1]]) : Http::response(['code' => 'NOT_FOUND', 'message' => '没有'], 404);
            }
            if (str_contains($url, '/market/tasks')) {
                $all = array_values(array_filter($this->tasks, fn ($t) => $t['license_id'] === (int) $q['license_id'] && (empty($q['status']) || in_array($t['status'], explode(',', $q['status']), true))
                    && (empty($q['task_type']) || in_array($t['task_type'], explode(',', $q['task_type']), true))));

                return $ok(['items' => $all, 'total' => count($all)]);
            }
            if (str_contains($url, '/market/installations')) {
                return $ok(['items' => array_values(array_filter($this->insts, fn ($i) => $i['license_id'] === (int) ($q['license_id'] ?? 0)))]);
            }
            if (str_contains($url, '/market/residuals')) {
                $rows = array_values(array_filter($this->residuals, fn ($x) => ($x['status'] ?? 'OPEN') === ($q['status'] ?? 'OPEN')));

                return $ok(['items' => $rows, 'total' => count($rows)]);
            }

            return null;
        });
        $this->fakeServices();
        $this->refundMode = 'PENDING';
    }

    protected function tearDown(): void
    {
        SameStaff::useMap(null);
        parent::tearDown();
    }

    // ---------- 小工具 ----------
    private function paid(int $cents = 8000, array $p = []): string
    {
        [, $sid] = $this->makeProduct($p, ['list_price_cents' => $cents]);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->billingPaid($no);
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'ref_id' => $no, 'status' => 'PAID'])->assertOk();

        return $no;
    }

    private function line(string $no): object
    {
        return DB::table('mkt_order_lines')->where('order_no', $no)->first();
    }

    private function refundRow(string $no): ?object
    {
        return DB::table('mkt_refunds')->where('order_no', $no)->orderByDesc('id')->first();
    }

    private function license(string $no): string
    {
        return (string) DB::table('lic_licenses')->where('id', $this->line($no)->license_id)->value('state');
    }

    private function make(string $no, string $outcome): string
    {
        $l = $this->line($no);
        $task = (string) (9000 + (int) $l->id);
        $iid = '7'.$l->id;
        $ok = $outcome === 'succeeded';
        $this->tasks[$task] = ['task_id' => $task, 'task_type' => 'install', 'status' => $outcome === 'failed' ? 'COMPENSATED' : 'SUCCEEDED', 'company_id' => 5, 'license_id' => (int) $l->license_id, 'result' => ['outcome' => $outcome], 'children' => []];
        $this->insts[$iid] = ['installation_id' => $iid, 'company_id' => 5, 'license_id' => (int) $l->license_id, 'status' => $ok ? 'ACTIVE' : ($outcome === 'partial' ? 'PARTIAL' : 'ROLLED_BACK')];
        DB::table('mkt_order_lines')->where('id', $l->id)->update(['task_id' => $task] + ($ok ? ['status' => 'DELIVERED', 'installed_at' => now(), 'delivered_at' => now()] : ['status' => 'INSTALL_FAILED', 'failed_at' => Clock::ts()]));
        $ok && DB::table('lic_installations')->insert(['installation_id' => $iid, 'license_id' => $l->license_id, 'company_id' => 5, 'product_id' => $l->product_id, 'state' => 'ACTIVE', 'mode' => 'COPY', 'installed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $ok && FirstInstalls::record((int) $l->license_id, 'EVENT', $iid, $task);

        return $iid;
    }

    private function apply(string $no, string $kind)
    {
        return $this->postJson('/api/v1/market/after-sales', ['order_no' => $no, 'kind' => $kind, 'line_nos' => [1], 'reason' => 'x'], $this->gw(5));
    }

    private function verify(string $no)
    {
        $r = $this->refundRow($no);

        return $this->postJson('/api/v1/internal/market/refunds/verify', ['refund_key' => $r->refund_key, 'amount_cents' => (int) $r->amount_cents], ['X-Market-Internal-Token' => 'test-billing-callback-token']);
    }

    private function setSwitch(string $c, bool $on): void
    {
        DB::table('mkt_settings')->updateOrInsert(['key' => 'refund_switch.'.$c], ['value' => $on ? 'on' : 'off', 'updated_at' => now()]);
    }

    private function sweep(): void
    {
        $this->artisan('market:refund-prep')->assertExitCode(0);
    }

    // ---------- 开关 ----------
    public function test_defaults_and_unknown_values(): void
    {
        $want = ['install_failed' => true, 'unused' => false, 'bundle_partial' => false, 'managed_no_reason' => false, 'quality' => false, 'sub_cancel' => false, 'aftersale_timeout_agree' => false,
            'service_not_started' => true, 'service_terminate' => false, 'service_manday' => true, 'promo_late' => true, 'promo_reject' => true, 'compensation' => false];
        foreach ($want as $c => $on) {
            $this->assertSame($on, RefundSwitches::on($c), $c);
            DB::table('mkt_settings')->updateOrInsert(['key' => 'refund_switch.'.$c], ['value' => 'maybe', 'updated_at' => now()]);
            $this->assertSame($on, RefundSwitches::on($c), $c.' 认不出的值按默认');
        }
        $this->setSwitch('install_failed', false);
        $this->assertTrue(RefundSwitches::on('install_failed'), '锁定的关不掉');
        $this->expectException(\LogicException::class);
        RefundSwitches::assertKnown('');
    }

    /** 类型选错时，说的话要和这一项的实际情况对得上，不能把没装成的说成「已经安装成功过」 */
    public function test_closed_text_matches_real_state(): void
    {
        $msg = fn (string $no, string $kind) => (string) $this->apply($no, $kind)->assertStatus(403)->assertJsonPath('code', 'REFUND_CLOSED')->json('message');
        $no = $this->paid();
        foreach (['TO_INSTALL' => '还没安装的应用，付款 7 天内可以联系平台客服处理', 'INSTALLING' => '正在安装，等有了结果再申请', 'INSTALL_FAILED' => '安装没有成功的，请选「安装失败」申请退款'] as $st => $want) {
            DB::table('mkt_order_lines')->where('order_no', $no)->update(['status' => $st]);
            foreach (['QUALITY', 'MANAGED_NO_REASON'] as $kind) {
                $this->assertSame($want, $msg($no, $kind), $st.$kind);
            }
        }
        $this->make($no, 'succeeded');
        foreach (['UNUSED_REFUND', 'BUNDLE_PARTIAL', 'QUALITY', 'MANAGED_NO_REASON'] as $kind) {
            $this->assertStringContainsString('已经安装成功过', $msg($no, $kind), $kind);
        }
        $this->assertSame('按年付的应用暂不支持中途退款，请联系平台客服', $msg($no, 'SUB_CANCEL'));
        // 给客户看的话里不能有内部说法
        foreach (['app/Modules/AfterSale/Services/AfterSales.php', 'app/Modules/Trade/Services/Checkout.php'] as $f) {
            $this->assertDoesNotMatchRegularExpression("~^(?!\s*(?:\*|//|/\*)).*'[^'\n]*(?:副本模式|托管模式|（K\d)[^'\n]*'~mu", (string) file_get_contents(base_path($f)), $f);
        }
    }

    /** 本来就退不了的几种：各说各的原因，不能说成「装成功过」或「还没安装」 */
    #[\PHPUnit\Framework\Attributes\DataProvider('neverRefundable')]
    public function test_closed_text_for_lines_that_can_never_be_refunded(array $line, string $want): void
    {
        $no = $this->paid();
        DB::table('mkt_order_lines')->where('order_no', $no)->update($line);
        foreach (['UNUSED_REFUND', 'BUNDLE_PARTIAL', 'QUALITY', 'MANAGED_NO_REASON', 'SUB_CANCEL'] as $kind) {
            $this->assertSame($want, $this->apply($no, $kind)->assertStatus(403)->assertJsonPath('code', 'REFUND_CLOSED')->json('message'), $kind);
        }
    }

    public static function neverRefundable(): array
    {
        return [
            '服务' => [['fulfill_type' => 'SERVICE', 'status' => 'DELIVERED'], '服务的售后在「服务工单」里办理'],
            '已退款' => [['status' => 'REFUNDED', 'refunded_cents' => 8000], '已退款或已关闭，不能再申请退款'],
            '已关闭' => [['status' => 'CLOSED'], '已退款或已关闭，不能再申请退款'],
            '免费' => [['pay_cents' => 0, 'status' => 'DELIVERED'], '免费的、赠送的，不能退款'],
            '免费没装' => [['pay_cents' => 0, 'status' => 'TO_INSTALL'], '免费的、赠送的，不能退款'],
            '已拥有' => [['pay_cents' => 0, 'status' => 'OWNED'], '以前已经买过，这次没有收钱，不能退款'],
        ];
    }

    /** 几项混着选：先挑掉退不了的，剩下的按剩下的说；续费、官网素材说「已经开通」 */
    public function test_closed_text_for_mixed_lines(): void
    {
        $no = $this->paid();
        $l = (array) DB::table('mkt_order_lines')->where('order_no', $no)->first();
        unset($l['id']);
        $add = fn (int $n, array $x) => DB::table('mkt_order_lines')->insert(['line_no' => $n] + $x + ['license_id' => null, 'task_id' => null] + $l);
        $add(2, ['fulfill_type' => 'SERVICE', 'status' => 'DELIVERED']);
        $add(3, ['status' => 'REFUNDED', 'refunded_cents' => (int) $l['pay_cents']]);
        $add(4, ['fulfill_type' => 'ENTITLE', 'status' => 'ENTITLED']);
        $msg = fn (array $nos) => (string) $this->postJson('/api/v1/market/after-sales', ['order_no' => $no, 'kind' => 'QUALITY', 'line_nos' => $nos, 'reason' => 'x'], $this->gw(5))->assertStatus(403)->assertJsonPath('code', 'REFUND_CLOSED')->json('message');
        $this->assertSame('还没安装的应用，付款 7 天内可以联系平台客服处理', $msg([1, 2, 3]));
        $this->assertSame('服务的售后在「服务工单」里办理；已退款或已关闭，不能再申请退款', $msg([2, 3]));
        $this->assertSame('已经开通，按购买时的约定不支持退款。有问题请联系平台客服', $msg([4]));
    }

    /** 只换文字，不放宽：每种状态、每个关着的类型都照旧拒绝，错误码和去处不变，也没留下售后单（改前的程序跑这一条也要过） */
    public function test_closed_kinds_stay_refused_with_same_code_in_every_state(): void
    {
        $no = $this->paid();
        $row = (array) DB::table('mkt_order_lines')->where('order_no', $no)->first();
        $states = [['status' => 'TO_INSTALL'], ['status' => 'INSTALLING'], ['status' => 'INSTALL_FAILED'], ['status' => 'DELIVERED'], ['status' => 'REFUNDED'], ['status' => 'CLOSED'],
            ['status' => 'OWNED', 'pay_cents' => 0], ['status' => 'TO_INSTALL', 'pay_cents' => 0], ['status' => 'DELIVERED', 'fulfill_type' => 'SERVICE'], ['status' => 'ENTITLED', 'fulfill_type' => 'ENTITLE']];
        foreach ($states as $x) {
            DB::table('mkt_order_lines')->where('id', $row['id'])->update($x + ['pay_cents' => $row['pay_cents'], 'fulfill_type' => $row['fulfill_type']]);
            foreach (['UNUSED_REFUND' => ['unused', 'support'], 'BUNDLE_PARTIAL' => ['bundle_partial', 'support'], 'QUALITY' => ['quality', 'repair'], 'MANAGED_NO_REASON' => ['managed_no_reason', 'repair'], 'SUB_CANCEL' => ['sub_cancel', 'support']] as $kind => [$c, $next]) {
                $r = $this->apply($no, $kind);
                $this->assertSame([403, 'REFUND_CLOSED', $c, $next], [$r->status(), $r->json('code'), $r->json('data.category'), $r->json('data.next')], json_encode($x).$kind.$r->getContent());
            }
        }
        $this->assertSame(0, DB::table('mka_after_sales')->count());
        $this->assertSame(0, DB::table('mkt_refunds')->count());
    }

    public function test_closed_kinds_are_refused_by_server(): void
    {
        $no = $this->paid();
        $this->apply($no, 'UNUSED_REFUND')->assertStatus(403)->assertJsonPath('code', 'REFUND_CLOSED')->assertJsonPath('data.next', 'support');
        $this->apply($no, 'BUNDLE_PARTIAL')->assertStatus(403);
        $this->apply($no, 'SUB_CANCEL')->assertStatus(403);
        $this->make($no, 'succeeded');
        $this->apply($no, 'QUALITY')->assertStatus(403)->assertJsonPath('data.next', 'repair');
        $this->apply($no, 'MANAGED_NO_REASON')->assertStatus(403);
        $this->apply($no, 'INSTALL_FAILED')->assertStatus(409)->assertJsonPath('code', 'INSTALL_SUCCEEDED');
        $this->assertSame(0, DB::table('mka_after_sales')->count() + DB::table('mkt_refunds')->count());
        $this->assertSame('ACTIVE', $this->license($no));
    }

    public function test_open_switch_and_old_orders_still_work(): void
    {
        $this->setSwitch('unused', true);
        $no = $this->paid();
        $this->apply($no, 'UNUSED_REFUND')->assertOk();
        $this->setSwitch('unused', false); // 关掉以后，已经在办的照样走完
        $this->sweep();
        $this->verify($no)->assertOk()->assertJsonPath('data.phase', 'CLEAN');
        $this->billingCallback($this->billingRefundDecided($no))->assertOk();
        $this->assertSame('REFUNDED', $this->line($no)->status);
        $this->oldRules();
        $this->apply($this->paid(), 'UNUSED_REFUND')->assertOk();
    }

    public function test_switch_needs_two_people(): void
    {
        $post = fn (array $b, int $u = 900) => $this->postJson('/api/v1/market/admin/refund-switches', $b + ['reason' => '试一下'], $this->admin($u));
        $post(['category' => 'install_failed', 'on' => false])->assertStatus(422);
        $post(['category' => 'unused', 'on' => false])->assertStatus(422);
        $this->postJson('/api/v1/market/admin/refund-switches', ['category' => 'unused', 'on' => true, 'reason' => 'x'], $this->gw(5))->assertStatus(403);
        $id = $post(['category' => 'unused', 'on' => true])->assertOk()->json('data.review_id');
        $this->assertFalse(RefundSwitches::on('unused'));
        $ok = fn (int $id, int $u) => $this->postJson("/api/v1/market/admin/dual-reviews/$id/approve", [], $this->admin($u));
        $ok($id, 900)->assertStatus(409);
        SameStaff::useMap([900 => 7, 901 => 7]);
        $ok($id, 901)->assertStatus(409);
        $this->assertFalse(RefundSwitches::on('unused'));
        $ok($id, 902)->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        $this->assertTrue(RefundSwitches::on('unused'));
        // 发起以后被别人改过：不执行
        $id = $post(['category' => 'unused', 'on' => false])->assertOk()->json('data.review_id');
        $this->setSwitch('unused', false);
        $ok($id, 902)->assertStatus(409);
        $this->getJson('/api/v1/market/admin/refund-switches', $this->admin())->assertOk()->assertJsonCount(14, 'data.items');
        $this->getJson('/api/v1/market/admin/refund-switches', $this->gw(5))->assertStatus(403);
    }

    // ---------- 先卸载，再退钱 ----------
    public function test_install_failed_holds_cleans_then_refunds(): void
    {
        $no = $this->paid();
        $iid = $this->make($no, 'partial');
        $this->apply($no, 'INSTALL_FAILED')->assertOk()->assertJsonPath('data.status', 'REFUND_REVIEW');
        $r = $this->refundRow($no);
        $this->assertSame(['HELD', 'install_failed', 'SUSPENDED'], [$r->phase, $r->category, $this->license($no)]);
        $l = $this->line($no);
        $this->postJson('/api/v1/market/licenses/'.$l->license_id.'/install', ['target' => ['kind' => 'NEW_SYSTEM']], $this->gw(5))->assertStatus(409)->assertJsonPath('data.state', 'REFUNDING');
        $this->uninstall = 'run';
        $this->verify($no)->assertStatus(409)->assertJsonPath('code', 'REFUND_PREPARING');
        $this->sweep();
        $this->sweep();
        $this->assertSame(['refund-clean:'.$r->id.':'.$iid.':1'], $this->keys, '在跑的不重复发');
        $this->assertSame('CLEANING', $this->refundRow($no)->phase);
        $t = array_key_last($this->tasks);
        $this->tasks[$t]['status'] = 'SUCCEEDED';
        $this->insts[$iid]['status'] = 'UNINSTALLED';
        $this->sweep();
        $this->assertSame('CLEAN', $this->refundRow($no)->phase);
        $this->verify($no)->assertOk(); // 我们自己卸掉的，不当成「客户装好过又卸了」
        $cb = $this->billingRefundDecided($no);
        for ($i = 0; $i < 3; $i++) {
            $this->billingCallback($cb)->assertOk();
        }
        $this->assertSame([8000, 'REFUNDED', 'REFUNDED'], [(int) $this->line($no)->refunded_cents, $this->line($no)->status, $this->license($no)]);
        $this->assertSame(0, DB::table('mkt_outbox')->where('kind', 'INSTALLER_TASK')->where('payload', 'like', '%"uninstall"%')->count(), '卸干净了不再派卸载');
    }

    public function test_unreachable_installer_blocks_money_and_resumes(): void
    {
        $no = $this->paid();
        $this->make($no, 'partial');
        $this->apply($no, 'INSTALL_FAILED')->assertOk();
        $this->down = true;
        $this->sweep();
        $this->assertSame('CLEANING', $this->refundRow($no)->phase);
        $this->verify($no)->assertStatus(409);
        $this->down = false;
        $this->sweep();
        $this->sweep();
        $this->assertSame('CLEAN', $this->refundRow($no)->phase);
        $this->down = true; // 卸干净以后又查不到：批准时还要亲自再查一次，查不到就不放行
        $this->verify($no)->assertStatus(409);
    }

    /** 卸载发出去了、回话丢了：接着做时还用同一个编号，不会卸两次；也认得出是自己卸的 */
    public function test_lost_reply_resumes_with_the_same_task(): void
    {
        $no = $this->paid();
        $iid = $this->make($no, 'partial');
        $this->apply($no, 'INSTALL_FAILED')->assertOk();
        $this->uninstall = 'run';
        $this->loseReply = true;
        $this->sweep();
        $this->assertSame('CLEANING', $this->refundRow($no)->phase);
        $this->verify($no)->assertStatus(409);
        $this->loseReply = false;
        $this->sweep();
        $this->assertSame(['refund-clean:'.$this->refundRow($no)->id.':'.$iid.':1'], $this->keys);
        $this->tasks[array_key_last($this->tasks)]['status'] = 'SUCCEEDED';
        $this->insts[$iid]['status'] = 'UNINSTALLED';
        $this->sweep();
        $this->verify($no)->assertOk();
    }

    /** 别的进程正在核对时：就算上次记的是「干净」，也不放行，更不重复卸载 */
    public function test_busy_check_never_lets_money_out(): void
    {
        $no = $this->paid();
        $this->make($no, 'partial');
        $this->apply($no, 'INSTALL_FAILED')->assertOk();
        $id = (int) $this->refundRow($no)->id;
        $lock = \Illuminate\Support\Facades\Cache::lock('mkt:refund-prep:'.$id, 60);
        $this->assertTrue($lock->get());
        $this->sweep();
        $this->verify($no)->assertStatus(409)->assertJsonPath('code', 'REFUND_PREPARING');
        $this->assertSame([], $this->keys);
        $lock->release();
        $this->sweep();
        $this->sweep();
        $this->assertSame('CLEAN', $this->refundRow($no)->phase);
        $lock = \Illuminate\Support\Facades\Cache::lock('mkt:refund-prep:'.$id, 60);
        $lock->get();
        $this->verify($no)->assertStatus(409)->assertJsonPath('code', 'REFUND_PREPARING');
        $lock->release();
        $this->verify($no)->assertOk();
        $this->assertCount(1, $this->keys);
    }

    /** 挂在同一份授权上的别的行（以后按功能拆开卖）：退它不停用、不卸载、不挡整个应用 */
    public function test_refunding_one_part_leaves_the_app_alone(): void
    {
        $no = $this->paid();
        $this->make($no, 'succeeded');
        $l = (array) $this->line($no);
        $lid = (int) $l['license_id'];
        unset($l['id']);
        DB::table('mkt_order_lines')->insert(['line_no' => 2, 'fulfill_type' => 'FEATURE', 'license_id' => $lid, 'status' => 'DELIVERED'] + $l);
        $order = DB::table('mkt_orders')->where('order_no', $no)->first();
        $plan = [['line_no' => 2, 'amount_cents' => 8000, 'revoke' => true, 'uninstall' => true]];
        $this->assertFalse(app(RefundPrep::class)->needed($order, $plan));
        DB::table('mkt_refunds')->insert(['refund_key' => 'part:1', 'reason' => 'x', 'order_no' => $no, 'company_id' => 5, 'source' => 'SPECIAL', 'category' => 'special', 'lines' => json_encode($plan), 'amount_cents' => 8000, 'status' => 'SUBMITTED', 'phase' => 'HELD', 'prep' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertFalse(RefundPrep::holding([$lid]));
        app(\App\Modules\Trade\Services\Orders::class)->applyRefund($this->refundRow($no));
        $this->assertSame('ACTIVE', $this->license($no));
        $this->assertSame(['REFUNDED', 'DELIVERED'], [DB::table('mkt_order_lines')->where('order_no', $no)->where('line_no', 2)->value('status'), DB::table('mkt_order_lines')->where('order_no', $no)->where('line_no', 1)->value('status')]);
        $this->assertSame(0, DB::table('mkt_outbox')->where('kind', 'INSTALLER_TASK')->where('payload', 'like', '%"uninstall"%')->count());
        $this->assertNotNull(FirstInstalls::at($lid));
        $this->assertSame(1, (int) FirstInstalls::at($lid)->line_no);
    }

    /** 连点提交：同一行只会有一张退款单；别的企业的人提不了也看不到 */
    public function test_double_submit_and_other_company(): void
    {
        $no = $this->paid();
        $this->make($no, 'partial');
        $this->postJson('/api/v1/market/after-sales', ['order_no' => $no, 'kind' => 'INSTALL_FAILED', 'line_nos' => [1], 'reason' => 'x'], $this->gw(6))->assertStatus(404);
        $this->apply($no, 'INSTALL_FAILED')->assertOk();
        $this->apply($no, 'INSTALL_FAILED')->assertStatus(409);
        $this->assertSame(1, DB::table('mkt_refunds')->count());
        $id = (int) $this->refundRow($no)->id;
        $this->getJson("/api/v1/market/admin/refunds/$id/prep", $this->gw(5))->assertStatus(403);
        $this->getJson('/api/v1/market/admin/special-refunds', $this->gw(5))->assertStatus(403);
        $this->postJson('/api/v1/market/admin/special-refunds', [], $this->gw(5))->assertStatus(403);
    }

    public function test_failed_uninstall_retries_then_blocks_then_platform_retries(): void
    {
        $no = $this->paid();
        $this->make($no, 'partial');
        $this->uninstall = 'fail';
        $this->apply($no, 'INSTALL_FAILED')->assertOk();
        for ($i = 0; $i < 8; $i++) {
            $this->sweep();
        }
        $id = (int) $this->refundRow($no)->id;
        $this->assertCount(5, $this->keys);
        $this->assertSame('CLEAN_BLOCKED', $this->refundRow($no)->phase);
        $this->assertSame(1, DB::table('mkt_notifications')->where('event', 'market.refund.clean_blocked')->distinct()->count('ref'));
        $this->verify($no)->assertStatus(409)->assertJsonPath('code', 'REFUND_PREPARING');
        $this->uninstall = 'done';
        $this->postJson("/api/v1/market/admin/refunds/$id/clean-retry", [], $this->gw(5))->assertStatus(403);
        $this->postJson("/api/v1/market/admin/refunds/$id/clean-retry", [], $this->admin())->assertOk();
        $this->assertCount(6, $this->keys, '新的一次用新编号');
        $this->sweep();
        $this->getJson("/api/v1/market/admin/refunds/$id/prep", $this->admin())->assertOk()->assertJsonPath('data.phase', 'CLEAN');
    }

    public function test_residual_blocks_until_resolved(): void
    {
        $no = $this->paid();
        $iid = $this->make($no, 'failed');
        $this->residuals = [['id' => '1', 'installation_id' => $iid, 'company_id' => 5]];
        $this->apply($no, 'INSTALL_FAILED')->assertOk();
        $this->sweep();
        $this->assertSame('CLEAN_BLOCKED', $this->refundRow($no)->phase);
        $this->residuals = [['id' => '2', 'installation_id' => '999999', 'company_id' => 5]]; // 别的应用的残留不相干
        $this->sweep();
        $this->assertSame('CLEAN', $this->refundRow($no)->phase);
    }

    /** 系统里有客户数据，安装服务不删、只记残留；平台点了「忽略」，系统还能用，所以仍不能退 */
    public function test_dismissed_system_residual_still_blocks(): void
    {
        $no = $this->paid();
        $iid = $this->make($no, 'partial');
        $this->apply($no, 'INSTALL_FAILED')->assertOk();
        $this->residuals = [['id' => '1', 'installation_id' => $iid, 'company_id' => 5, 'label' => 'kit:app_created', 'message' => '新建的系统已有业务数据，未删除，请企业确认后手工处理', 'status' => 'DISMISSED']];
        $this->sweep();
        $this->sweep();
        $this->assertSame('CLEAN_BLOCKED', $this->refundRow($no)->phase);
        $this->verify($no)->assertStatus(409);
        $d = $this->getJson('/api/v1/market/admin/refunds/'.$this->refundRow($no)->id.'/prep', $this->admin())->assertOk()->json('data.stuck');
        $this->assertSame(['HAS_DATA', ['RETRY', 'REJECT', 'MONEY_ONLY']], [$d['code'], array_column($d['can'], 'do')]);
        $n = (string) DB::table('mkt_notifications')->where('event', 'market.refund.clean_blocked')->value('content');
        $this->assertStringContainsString('钱还没有退', $n);
        $this->assertStringContainsString('只退钱', $n);
        $this->residuals = [['id' => '1', 'installation_id' => $iid, 'company_id' => 5, 'label' => 'message:message_created', 'status' => 'DISMISSED']]; // 零碎的可以忽略
        $this->sweep();
        $this->assertSame('CLEAN', $this->refundRow($no)->phase);
        $this->assertSame([(int) $this->line($no)->license_id => 'CLEAN'], RefundPrep::phases(5));
        $inv = app(\App\Modules\CustomerStats\Services\MarketCustomerStats::class)->inventory(5);
        $this->assertSame('CLEAN', ((array) $inv['licenses'][0])['refund_phase']);
    }

    /** 系统没删掉有两种：里面有客户数据，或者删的时候出了错。出错的不能跟平台说成「有客户数据」 */
    public function test_failed_deletion_is_not_reported_as_customer_data(): void
    {
        $no = $this->paid();
        $iid = $this->make($no, 'partial');
        $this->apply($no, 'INSTALL_FAILED')->assertOk();
        $this->sweep(); // 第一轮只是发出卸载
        $x = ['id' => '1', 'installation_id' => $iid, 'company_id' => 5, 'label' => 'kit:column_created', 'message' => '请求头缺少用户 ID', 'status' => 'OPEN'];
        $stuck = function (array $rows) use ($no): array {
            $this->residuals = $rows;
            $this->sweep();
            $this->assertSame('CLEAN_BLOCKED', $this->refundRow($no)->phase);
            $this->verify($no)->assertStatus(409);

            return json_decode($this->refundRow($no)->prep, true);
        };
        $p = $stuck([$x]);
        $this->assertSame('NOT_REMOVED', $p['stuck']);
        $this->assertStringNotContainsString('数据', $p['blocked']);
        $this->assertStringContainsString('钱还没有退，也没有丢', $p['blocked']);
        $d = $this->getJson('/api/v1/market/admin/refunds/'.$this->refundRow($no)->id.'/prep', $this->admin())->assertOk()->json('data.stuck');
        $this->assertSame([null, 'RETRY', 'RESIDUALS', 'REJECT'], array_column($d['can'], 'do'));
        $this->assertSame('NOT_REMOVED', $stuck([['status' => 'DISMISSED'] + $x])['stuck'], '点了忽略也还是不能退');
        $this->assertSame('HAS_DATA', $stuck([['last_error' => 'kit:column_created：新建的栏目 #7 现在已有 3 条数据，未删除，请企业确认后手工处理'] + $x])['stuck'], '重试过的看最近一次的原因');
        $this->residuals = [];
        $this->sweep();
        $this->assertSame('CLEAN', $this->refundRow($no)->phase);
    }

    private function prepOf(string $no): array
    {
        return json_decode($this->refundRow($no)->prep, true);
    }

    /** 安装服务一看有客户数据（或数不清、没有超管）就没动手：不算失败次数，自己隔一阵再问，客户处理好了就接着走 */
    public function test_stopped_uninstall_waits_and_goes_on_by_itself(): void
    {
        foreach (['HAS_DATA' => '下一步等平台处理', 'HAS_BUILT' => '有您自己搭的内容，我们没有删。这笔退款先停在这里', 'NO_OPERATOR' => '设一位超级管理员', 'COUNT_FAILED' => '您现在不用做什么', 'STATUS_UNKNOWN' => '您现在不用做什么', 'REOPEN_FAILED' => '员工暂时打不开'] as $why => $say) {
            $this->keys = [];
            $no = $this->paid();
            $this->make($no, 'partial');
            [$this->uninstall, $this->stopWhy] = ['fail', $why];
            $this->apply($no, 'INSTALL_FAILED')->assertOk();
            $this->apply($no, 'INSTALL_FAILED'); // 同一单重复发起
            $this->assertSame(1, DB::table('mkt_refunds')->where('order_no', $no)->count(), '同一单不会有两笔退款');
            for ($i = 0; $i < 30; $i++) { // 半小时里每分钟一轮
                $this->sweep();
                $this->travel(1)->minutes();
            }
            $p = $this->prepOf($no);
            $this->assertSame(['CLEAN_BLOCKED', $why], [$this->refundRow($no)->phase, $p['stuck']]);
            $this->assertStringContainsString('一样东西都没删', $p['blocked']);
            $this->assertStringContainsString('钱还没有退，也没有丢', $p['blocked']);
            $this->assertLessThan(8, count($this->keys), '间隔越来越长，不是每分钟都发');
            $this->assertSame(count($this->keys), count(array_unique($this->keys)));
            $this->assertSame(1, $p['installs'][array_key_first($p['installs'])]['tries'], '不算失败次数');
            $this->verify($no)->assertStatus(409)->assertJsonPath('code', 'REFUND_PREPARING');
            $n = DB::table('mkt_notifications')->where('event', 'market.refund.waiting')->where('ref', 'like', 'refund-wait:'.$this->refundRow($no)->id.':%')->get();
            $this->assertCount(1, $n, '同一件事只跟客户说一次');
            $this->assertStringContainsString($say, $n[0]->content);
            $this->assertStringContainsString('钱还没有退，也没有丢', $n[0]->content);
            [$this->uninstall, $this->stopWhy] = ['done', null];
            $this->travel(61)->minutes();
            $this->sweep();
            $this->sweep();
            $this->assertSame('CLEAN', $this->refundRow($no)->phase, '客户处理好以后不用人点');
        }
    }

    /** 客户看不到「删除系统」按钮的时候，两边都不能叫人去删系统；按钮放出来，换回原来的说法 */
    public function test_kept_words_follow_the_delete_button(): void
    {
        foreach (['HAS_DATA', 'HAS_BUILT'] as $why) {
            foreach ([false, true] as $approved) {
                $w = RefundPrep::keptWords($why, $approved, false);
                $all = $w['customer'].implode('', array_column($w['can'], 'text'));
                foreach (['系统管理', '关闭', '删除'] as $no) {
                    $this->assertStringNotContainsString($no, $all);
                }
                $this->assertStringContainsString('钱还没有退，也没有丢。下一步等平台处理', $w['customer']);
                $this->assertStringNotContainsString('会退到', $w['customer'], '不让客户以为一定退');
                // 特批页只显示说明，没有按钮，还会去掉「驳回」「只退钱」两条：剩下的不能是空的，也不能提页面上没有的按钮
                $this->assertSame($approved ? [null, null, null] : ['RETRY', 'REJECT', 'MONEY_ONLY'], array_column($w['can'], 'do'));
                $this->assertSame($approved, ! str_contains($all, '点「驳回」'));
                $this->assertSame($approved, ! str_contains($all, '重新核对'));
                $this->assertStringNotContainsString('删掉', $w['customer'], '不催客户删数据');
            }
            $w = RefundPrep::keptWords($why, false, true);
            $this->assertStringContainsString('到系统管理里关闭并删除这个系统，删完会自动接着办', $w['customer']);
            $this->assertStringEndsWith('钱还没有退，也没有丢：应用卸载干净、平台批准以后，会退到企业余额。', $w['customer']);
            $this->assertSame([null, 'RETRY', 'MONEY_ONLY'], array_column($w['can'], 'do'));
            $this->assertSame([$w['can'][0]], RefundPrep::keptWords($why, true, true)['can'], '特批的驳回不了，不写后两条');
        }
        $this->assertNull(RefundPrep::keptWords('NOT_REMOVED', false));
        $this->assertFalse(RefundPrep::DELETE_SHOWN, '和电脑端 SHOW_SYSTEM_DELETE 一起改');
    }

    /** 平台特批「退钱并收回应用」卡在客户数据上：财务没有这笔，驳回不了，办法要写真能走的 */
    public function test_special_stopped_by_customer_data_says_what_really_works(): void
    {
        $no = $this->paid();
        $this->make($no, 'succeeded');
        $s = $this->special($no)->assertOk()->json('data');
        [$this->uninstall, $this->stopWhy] = ['fail', 'HAS_DATA'];
        $this->postJson("/api/v1/market/admin/dual-reviews/{$s['review_id']}/approve", [], $this->admin(902))->assertOk();
        $this->sweep();
        $this->assertSame(['CLEAN_BLOCKED', 'PENDING'], [$this->refundRow($no)->phase, $this->refundRow($no)->status]);
        $can = $this->getJson("/api/v1/market/admin/special-refunds/{$s['id']}", $this->admin())->assertOk()->json('data.refund.stuck.can');
        $this->assertSame([null, null, null], array_column($can, 'do'));
        $this->assertStringContainsString('现在驳回不了', $can[0]['text']);
        $this->postJson("/api/v1/market/admin/dual-reviews/{$s['review_id']}/reject", ['note' => '不退了'], $this->admin(901))->assertStatus(409);
        $this->special($no, ['mode' => 'MONEY_ONLY'])->assertStatus(422);
        $n = fn (string $e) => (string) DB::table('mkt_notifications')->where('event', $e)->value('content');
        $this->assertStringContainsString($can[1]['text'], $n('market.refund.clean_blocked'));
        $this->assertStringContainsString('下一步等平台处理', $n('market.refund.waiting'));
        [$this->uninstall, $this->stopWhy] = ['done', null];
        $this->travel(61)->minutes();
        for ($i = 0; $i < 3; $i++) { // 再发一次卸载 → 卸干净 → 送去退款
            $this->sweep();
        }
        $this->assertSame(['CLEAN', 'SUCCESS'], [$this->refundRow($no)->phase, $this->refundRow($no)->status], '客户删掉数据以后自己接着办完');
    }

    /** 修好以前就停住的单子：卸载早就「做完」了，只剩没带用户编号删不掉的栏目 */
    public function test_refund_stuck_before_the_fix_goes_on_by_itself(): void
    {
        $no = $this->paid();
        $iid = $this->make($no, 'partial');
        $this->apply($no, 'INSTALL_FAILED')->assertOk();
        $this->sweep();
        $this->insts[$iid]['status'] = 'UNINSTALLED';
        $this->residuals = [['id' => '11', 'installation_id' => $iid, 'company_id' => 5, 'label' => 'kit:column_created', 'message' => '请求头缺少用户 ID', 'status' => 'OPEN'],
            ['id' => '12', 'installation_id' => $iid, 'company_id' => 5, 'label' => 'kit:column_created', 'message' => '请求头缺少用户 ID', 'status' => 'DISMISSED'],
            ['id' => '99', 'installation_id' => '999999', 'company_id' => 5, 'label' => 'kit:column_created', 'message' => 'x', 'status' => 'OPEN']];
        DB::table('mkt_refunds')->where('order_no', $no)->update(['phase' => 'CLEAN_BLOCKED', 'prep' => json_encode(array_diff_key(['stuck' => 'HAS_DATA'] + $this->prepOf($no), ['again' => 1, 'since' => 1]))]);
        $this->retryWorks = true;
        $this->sweep();
        $this->assertSame(['CLEAN', ['11', '12']], [$this->refundRow($no)->phase, $this->retried], '别人的残留不碰');
        $this->assertSame([], array_intersect_key($this->prepOf($no), ['since' => 1, 'again' => 1]));
    }

    public function test_long_stuck_refund_reminds_platform_and_retries_have_an_end(): void
    {
        $no = $this->paid();
        $iid = $this->make($no, 'failed');
        $this->residuals = [['id' => '1', 'installation_id' => $iid, 'company_id' => 5, 'label' => 'kit:app_created', 'message' => '服务不可达', 'status' => 'OPEN']];
        $this->apply($no, 'INSTALL_FAILED')->assertOk();
        $this->sweep();
        $todo = fn () => DB::table('mkt_todos')->where('kind', 'market.refund.stuck')->pluck('status')->all();
        $told = fn () => DB::table('mkt_notifications')->where('event', 'market.refund.stuck')->distinct()->count('ref');
        $this->travel(23)->hours();
        $this->sweep();
        $this->assertSame([[], 0, 0], [$todo(), $told(), RefundPrep::stuckCount()]);
        $this->travel(2)->hours();
        $this->sweep();
        $this->sweep();
        $this->assertSame([['OPEN'], 1, 1], [$todo(), $told(), RefundPrep::stuckCount()], '一天只提醒一次');
        $this->getJson('/api/v1/market/admin/todo-summary', $this->admin())->assertOk()->assertJsonPath('data.refunds_stuck', 1);
        $this->travel(1)->days();
        $this->sweep();
        $this->assertSame([['OPEN'], 2], [$todo(), $told()]);
        $this->travel(6)->days();
        $n = count($this->retried);
        $this->sweep();
        $this->travel(2)->hours();
        $this->sweep();
        $this->assertCount($n, $this->retried, '七天以后不再自己试');
        $this->assertStringContainsString('已经停下，要人点「重新核对」', $this->prepOf($no)['blocked']);
        $this->retryWorks = true;
        $this->postJson('/api/v1/market/admin/refunds/'.$this->refundRow($no)->id.'/clean-retry', [], $this->admin())->assertOk();
        $this->assertSame(['CLEAN', ['DONE'], 0], [$this->refundRow($no)->phase, $todo(), RefundPrep::stuckCount()], '人点了马上再清，待办跟着关');
    }

    /** 卸载中途断了、填写权限没放回去的：马上进平台待办（不等一天，也不管退款还在不在），放好了自动关 */
    public function test_forms_left_closed_reach_the_platform_todo(): void
    {
        $this->residuals = [['id' => '31', 'installation_id' => '77', 'company_id' => 5, 'label' => 'publish_closed', 'message' => '2 张表单的填写权限还没有放回去', 'last_error' => '服务报错', 'status' => 'OPEN']];
        $this->sweep();
        $this->sweep();
        $todo = fn () => DB::table('mkt_todos')->where('kind', 'market.forms.closed')->pluck('status')->all();
        $this->assertSame([['OPEN'], 1, 1], [$todo(), DB::table('mkt_notifications')->where('event', 'market.forms.closed')->distinct()->count('ref'), RefundPrep::stuckCount()]);
        $this->getJson('/api/v1/market/admin/todo-summary', $this->admin())->assertOk()->assertJsonPath('data.refunds_stuck', 1);
        $this->residuals = [];
        $this->sweep();
        $this->assertSame([['DONE'], 0], [$todo(), RefundPrep::stuckCount()]);
    }

    /** 因为冻结少了人的：客户的超级管理员和平台各收一次，写清哪张表单、去哪加回来；名字只有客户那条有，平台的通知和待办只写几个人；厂商收不到；全冻结的进平台待办 */
    public function test_frozen_people_are_told_to_customer_and_platform_only(): void
    {
        $x = ['id' => '41', 'installation_id' => '77', 'company_id' => 5, 'label' => 'publish_closed', 'message' => '1 张表单放回去时去掉了被冻结的人', 'last_error' => null, 'status' => 'RESOLVED',
            'people' => [['form' => '安全管理 / 隐患登记', 'who' => ['赵六', '王五'], 'empty' => false]]];
        $y = ['id' => '42', 'status' => 'OPEN', 'message' => '1 张表单原来能填的人都被冻结了，要客户重新指定', 'people' => [['form' => '安全管理 / 整改', 'who' => ['孙七'], 'empty' => true]]] + $x;
        $this->residuals = [$x, $y];
        $this->sweep();
        $this->travel(11)->minutes();
        $this->sweep();
        $all = DB::table('mkt_notifications')->where(fn ($q) => $q->where('content', 'like', '%赵六%')->orWhere('content', 'like', '%孙七%'))->get();
        $mine = $all->where('company_id', 5)->sortByDesc(fn ($n) => str_contains($n->content, '赵六'))->values();
        $this->assertSame([2, ['SUPER_ADMIN']], [count($mine), $mine->pluck('role')->unique()->values()->all()], '每件事只说一次');
        foreach (['「安全管理 / 隐患登记」：赵六、王五', '解冻以后', '发布设置', '加回来'] as $s) {
            $this->assertStringContainsString($s, $mine[0]->content);
        }
        foreach (['「安全管理 / 整改」：孙七', '重新指定谁能填', '发布设置'] as $s) {
            $this->assertStringContainsString($s, $mine[1]->content);
        }
        $to = app(\App\Modules\License\Services\Installations::class)->platform()[0];
        $this->assertSame([], $all->where('company_id', '!=', 5)->values()->all(), '名字只到客户那里，平台、厂商都没有');
        $plat = DB::table('mkt_notifications')->where('company_id', $to['company_id'])->whereIn('event', ['market.forms.cut', 'market.forms.closed'])->pluck('content')->implode('|');
        $this->assertStringContainsString('企业 5：「安全管理 / 隐患登记」：2 人', $plat);
        $this->assertStringContainsString('「安全管理 / 整改」：1 人', $plat);
        foreach (['OPEN' => '孙七', 'RESOLVED' => '赵六'] as $st => $name) {
            $r = $this->getJson('/api/v1/market/admin/installer/residuals?label=publish_closed&status='.$st, $this->admin())->assertOk()->assertJsonCount(1, 'data.items');
            $c = json_encode($r->json(), JSON_UNESCAPED_UNICODE);
            $this->assertSame([false, false], [str_contains($c, 'people'), str_contains($c, $name)], '残留清单里不带人名');
        }
        $this->getJson('/api/v1/market/admin/installer/residuals', $this->gw(5))->assertStatus(403);
        $todo = DB::table('mkt_todos')->where('kind', 'market.forms.closed')->get();
        $this->assertSame([1, 'OPEN', 1], [count($todo), $todo[0]->status, RefundPrep::stuckCount()], '只有全冻结的要人跟');
        $this->assertStringContainsString('重新指定', $todo[0]->title);
        $this->assertStringContainsString('「安全管理 / 整改」：1 人', $todo[0]->title);
        $this->assertStringNotContainsString('孙七', $todo[0]->title);
        $this->residuals = [$x];
        $this->sweep();
        $this->assertSame('DONE', DB::table('mkt_todos')->where('kind', 'market.forms.closed')->value('status'));
        $this->residuals = [['id' => '43', 'people' => [['form' => '安全管理 / 点名', 'who' => array_map(fn ($i) => '员工'.$i, range(1, 40)), 'empty' => false]]] + $x];
        $this->sweep();
        $long = DB::table('mkt_notifications')->where('company_id', 5)->where('content', 'like', '%点名%')->value('content');
        $this->assertStringContainsString('员工30 等 40 人', $long);
        $this->assertLessThan(mb_strpos($long, '员工1'), mb_strpos($long, '加回来'), '怎么办写在名单前面，名单再长也看得到');
    }

    public function test_installed_between_check_and_cleanup_is_not_deleted_nor_refunded(): void
    {
        $no = $this->paid();
        $iid = $this->make($no, 'partial');
        $this->apply($no, 'INSTALL_FAILED')->assertOk();
        $this->insts[$iid]['status'] = 'ACTIVE';
        $this->sweep();
        $this->assertSame([], $this->keys, '装好的不能删');
        $this->assertSame('CLEAN_BLOCKED', $this->refundRow($no)->phase);
        $this->verify($no)->assertStatus(409)->assertJsonPath('code', 'INSTALL_SUCCEEDED');
        $this->assertNotNull(FirstInstalls::at((int) $this->line($no)->license_id));
    }

    public function test_rejected_refund_restores_license_and_can_reinstall(): void
    {
        $no = $this->paid();
        $this->make($no, 'partial');
        $a = $this->apply($no, 'INSTALL_FAILED')->assertOk()->json('data');
        $this->sweep();
        $this->billingCallback($this->billingRefundDecided($no, 'REFUND_REJECTED'))->assertOk();
        $this->assertSame(['RELEASED', 'ACTIVE'], [$this->refundRow($no)->phase, $this->license($no)]);
        $this->assertSame('REFUND_FAILED', DB::table('mka_after_sales')->where('id', $a['id'])->value('status'));
        $this->postJson("/api/v1/market/after-sales/{$a['id']}/cancel", [], $this->gw(6))->assertStatus(404);
        $this->postJson("/api/v1/market/after-sales/{$a['id']}/cancel", [], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'CLOSED');
        $this->assertFalse((bool) $this->line($no)->aftersale_open);
        $this->assertNull($this->line($no)->task_id, '没装完的已经清掉，要重新装');
        $this->assertFalse(RefundPrep::holding([(int) $this->line($no)->license_id]));
    }

    public function test_release_leaves_license_changed_by_others(): void
    {
        $no = $this->paid();
        $this->make($no, 'failed');
        $this->apply($no, 'INSTALL_FAILED')->assertOk();
        DB::table('lic_licenses')->where('id', $this->line($no)->license_id)->update(['state' => 'REVOKED', 'cas' => DB::raw('cas + 1')]);
        $this->billingCallback($this->billingRefundDecided($no, 'REFUND_REJECTED'))->assertOk();
        $this->assertSame('REVOKED', $this->license($no));
    }

    public function test_license_reactivated_during_refund_blocks_money(): void
    {
        $no = $this->paid();
        $this->make($no, 'failed');
        $this->apply($no, 'INSTALL_FAILED')->assertOk();
        $this->sweep();
        $this->assertSame('CLEAN', $this->refundRow($no)->phase);
        DB::table('lic_licenses')->where('id', $this->line($no)->license_id)->update(['state' => 'ACTIVE', 'cas' => DB::raw('cas + 1')]);
        $this->verify($no)->assertStatus(409)->assertJsonPath('code', 'REFUND_PREPARING');
    }

    /** 改规则以前建的退款单：没有停用、没有卸载，批准时现场补 */
    public function test_old_refund_row_is_prepared_at_approval(): void
    {
        $no = $this->paid();
        $this->make($no, 'succeeded');
        DB::table('mkt_refunds')->insert(['refund_key' => 'as:OLD', 'order_no' => $no, 'company_id' => 5, 'source' => 'COMPENSATION', 'lines' => json_encode([['line_no' => 1, 'amount_cents' => 8000, 'revoke' => true, 'uninstall' => true]]),
            'amount_cents' => 8000, 'reason' => 'x', 'responsible' => 'PARTNER', 'status' => 'SUBMITTED', 'operator_id' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->verify($no)->assertStatus(409)->assertJsonPath('code', 'REFUND_PREPARING');
        $this->assertSame('SUSPENDED', $this->license($no));
        $this->verify($no)->assertOk();
    }

    /** 装成功过的旧类型：先只停用，财务点了批准才删客户的东西 */
    public function test_installed_app_is_only_removed_after_finance_approves(): void
    {
        $this->setSwitch('quality', true);
        $this->setSwitch('aftersale_timeout_agree', true);
        $no = $this->paid();
        $this->make($no, 'succeeded');
        $a = $this->apply($no, 'QUALITY')->assertOk()->json('data');
        DB::table('mka_after_sales')->where('id', $a['id'])->update(['partner_deadline_at' => '2020-01-01 00:00:00']);
        app(\App\Modules\AfterSale\Services\AfterSales::class)->sweep();
        $this->assertSame('REFUND_REVIEW', DB::table('mka_after_sales')->where('id', $a['id'])->value('status'));
        $this->sweep();
        $this->assertSame([[], 'HELD'], [$this->keys, $this->refundRow($no)->phase]);
        $this->verify($no)->assertStatus(409);
        $this->assertCount(1, $this->keys);
        $this->verify($no)->assertOk();
    }

    public function test_timeout_goes_to_platform_when_auto_agree_is_off(): void
    {
        $this->setSwitch('quality', true);
        $no = $this->paid();
        $this->make($no, 'succeeded');
        $a = $this->apply($no, 'QUALITY')->assertOk()->json('data');
        DB::table('mka_after_sales')->where('id', $a['id'])->update(['partner_deadline_at' => '2020-01-01 00:00:00']);
        app(\App\Modules\AfterSale\Services\AfterSales::class)->sweep();
        $this->assertSame('PLATFORM_ARBITRATION', DB::table('mka_after_sales')->where('id', $a['id'])->value('status'));
        $this->assertNull($this->refundRow($no));
    }

    // ---------- 首次安装成功 ----------
    /** 装成功 → 删系统 → 同一份授权重装失败：本地别的痕迹都没有，也不能退 */
    public function test_first_install_survives_uninstall_and_failed_reinstall(): void
    {
        $no = $this->paid();
        $l = $this->line($no);
        FirstInstalls::record((int) $l->license_id, 'EVENT', '71', 'T1', '2026-12-01 00:00:00');
        FirstInstalls::record((int) $l->license_id, 'PROOF', '72', 'T2');
        $f = FirstInstalls::at((int) $l->license_id);
        $this->assertSame(['71', '2026-12-01 00:00:00', $no], [$f->installation_id, $f->installed_at, $f->order_no]);
        $this->make($no, 'failed');
        $this->apply($no, 'INSTALL_FAILED')->assertStatus(409)->assertJsonPath('code', 'INSTALL_SUCCEEDED');
        $this->assertNull($this->refundRow($no));
    }

    // ---------- 特批 ----------
    private function special(string $no, array $b = [], int $u = 900)
    {
        return $this->postJson('/api/v1/market/admin/special-refunds', $b + ['order_no' => $no, 'lines' => [['line_no' => 1, 'amount_cents' => 8000]], 'mode' => 'REVOKE', 'reason_code' => 'UNFIXABLE',
            'reason' => '修不好', 'evidence_note' => '报修单 AS1、AS2', 'responsible' => 'PLATFORM'], $this->admin($u));
    }

    public function test_special_refund_two_people_cleans_then_pays_once(): void
    {
        $no = $this->paid();
        $this->make($no, 'succeeded');
        $this->special($no, ['evidence_note' => ''])->assertStatus(422);
        $this->special($no, ['reason_code' => 'OTHER', 'reason' => '太短'])->assertStatus(422);
        $this->special($no, ['lines' => [['line_no' => 1, 'amount_cents' => 8001]]])->assertStatus(422);
        $this->postJson('/api/v1/market/admin/special-refunds', ['order_no' => $no], $this->gw(5))->assertStatus(403);
        $s = $this->special($no)->assertOk()->json('data');
        $this->special($no)->assertStatus(409);
        $this->assertSame(1, DB::table('mka_special_refunds')->count());
        $ok = fn (int $u) => $this->postJson("/api/v1/market/admin/dual-reviews/{$s['review_id']}/approve", [], $this->admin($u));
        $ok(900)->assertStatus(409);
        SameStaff::useMap([900 => 7, 901 => 7]);
        $ok(901)->assertStatus(409);
        $this->assertSame('ACTIVE', $this->license($no), '没批之前不动客户');
        $this->uninstall = 'run';
        $ok(902)->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        $this->assertSame(['PENDING', 'CLEANING', 'SUSPENDED'], [$this->refundRow($no)->status, $this->refundRow($no)->phase, $this->license($no)]);
        Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), '/refunds'));
        $this->tasks[array_key_last($this->tasks)]['status'] = 'SUCCEEDED';
        $this->insts = array_map(fn ($i) => ['status' => 'UNINSTALLED'] + $i, $this->insts);
        $this->sweep();
        $this->sweep();
        $r = $this->refundRow($no);
        $this->assertSame(['SUCCESS', 'CLEAN', 'PLATFORM', 'special'], [$r->status, $r->phase, $r->responsible, $r->category]);
        $this->assertCount(1, $this->billingRefunds['BO'.substr($no, 2)]);
        $this->assertSame(8000, (int) $this->line($no)->refunded_cents);
        $this->getJson("/api/v1/market/admin/special-refunds/{$s['id']}", $this->admin())->assertOk()->assertJsonPath('data.status', 'DONE')->assertJsonPath('data.approved_by', 902);
        $this->getJson('/api/v1/market/admin/special-refunds/summary?month='.Clock::now()->format('Y-m'), $this->admin())->assertOk()->assertJsonPath('data.amount_cents', 8000);
    }

    public function test_special_money_only_keeps_the_app(): void
    {
        $no = $this->paid();
        $this->make($no, 'succeeded');
        $s = $this->special($no, ['mode' => 'MONEY_ONLY', 'reason_code' => 'DUPLICATE_CHARGE', 'lines' => [['line_no' => 1, 'amount_cents' => 3000]]])->assertOk()->json('data');
        $this->postJson("/api/v1/market/admin/dual-reviews/{$s['review_id']}/approve", [], $this->admin(901))->assertOk();
        $this->assertSame(['SUCCESS', null], [$this->refundRow($no)->status, $this->refundRow($no)->phase]);
        $this->assertSame([3000, 'ACTIVE', []], [(int) $this->line($no)->refunded_cents, $this->license($no), $this->keys]);
    }

    /** 特批「退钱并收回应用」批过了，卸载结果是 $uninstall。返回 [订单, 特批单] */
    private function approvedSpecial(string $uninstall, ?string $why = null, array $b = []): array
    {
        $no = $this->paid();
        $this->make($no, 'succeeded');
        $s = $this->special($no, $b)->assertOk()->json('data');
        [$this->uninstall, $this->stopWhy, $this->keys] = [$uninstall, $why, []];
        $this->postJson("/api/v1/market/admin/dual-reviews/{$s['review_id']}/approve", [], $this->admin(902))->assertOk();
        $this->sweep();

        return [$no, $s];
    }

    private function withdraw(array $s, int $u = 902, string $why = '客户不肯删数据，改成只退钱')
    {
        return $this->postJson("/api/v1/market/admin/special-refunds/{$s['id']}/withdraw", ['reason' => $why], $this->admin($u));
    }

    private function noMoney(): void
    {
        Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), '/refunds') && ! str_contains($r->url(), 'installer.test'));
    }

    /** 卡在客户数据上：一个人就能撤，授权恢复、额度放回、之后不再卸载；改走「只退钱」照旧两个人批 */
    public function test_withdraw_special_restores_app_and_money_only_can_follow(): void
    {
        foreach (['HAS_DATA', 'HAS_BUILT', 'NO_OPERATOR', 'COUNT_FAILED', 'STATUS_UNKNOWN'] as $code) {
            [$no, $s] = $this->approvedSpecial('fail', $code);
            $this->assertSame(['CLEAN_BLOCKED', 'SUSPENDED'], [$this->refundRow($no)->phase, $this->license($no)]);
            $this->getJson("/api/v1/market/admin/special-refunds/{$s['id']}", $this->admin())->assertOk()->assertJsonPath('data.can_withdraw', true);
            $this->special($no, ['mode' => 'MONEY_ONLY'])->assertStatus(422);
            $keys = $this->keys;
            $this->withdraw($s)->assertOk()->assertJsonPath('data.status', 'WITHDRAWN')->assertJsonPath('data.withdrawn_by', 902)->assertJsonPath('data.app_usable', true);
            $r = $this->refundRow($no);
            $this->assertSame(['REJECTED', 'RELEASED', null, 'ACTIVE', []], [$r->status, $r->phase, $r->sent_at, $this->license($no), $this->prepOf($no)['cleaned']]);
            $this->assertFalse(RefundPrep::holding([(int) $this->line($no)->license_id]), '又能安装、升级了');
            $this->uninstall = 'done';
            for ($i = 0; $i < 3; $i++) {
                $this->travel(61)->minutes();
                $this->sweep();
            }
            $this->assertSame([$keys, 'ACTIVE'], [$this->keys, $this->license($no)], '撤销以后不再卸载');
            $this->noMoney();
            $this->withdraw($s)->assertStatus(409);
            $this->getJson("/api/v1/market/admin/special-refunds/{$s['id']}", $this->admin())->assertOk()->assertJsonPath('data.can_withdraw', false)->assertJsonPath('data.withdraw_reason', '客户不肯删数据，改成只退钱');
            // 自己撤的不用告诉自己，告诉另一位；客户告诉一次，不写撤销原因
            $n = DB::table('mkt_notifications')->where('event', 'market.special_refund.withdrawn')->where('ref', 'srw:'.$s['id'])->get();
            $this->assertSame([900], $n->pluck('user_id')->map(fn ($x) => (int) $x)->all());
            $c = DB::table('mkt_notifications')->where('event', 'market.refund.withdrawn')->where('ref', 'srw:'.$s['id'])->get();
            $this->assertCount(1, $c);
            $this->assertSame(5, (int) $c[0]->company_id);
            $this->assertStringContainsString('钱没有退。应用已经恢复，可以照常用', $c[0]->content);
            $this->assertStringNotContainsString('客户不肯', $c[0]->content);
            $a = DB::table('mkt_audit_logs')->where('action', 'special_refund.withdraw')->where('target_id', (string) $s['id'])->first();
            $this->assertSame([902, '客户不肯删数据，改成只退钱'], [(int) $a->actor_user_id, $a->reason]);
        }
        $m = $this->special($no, ['mode' => 'MONEY_ONLY'])->assertOk()->json('data');
        $this->postJson("/api/v1/market/admin/dual-reviews/{$m['review_id']}/approve", [], $this->admin(900))->assertStatus(409);
        $this->postJson("/api/v1/market/admin/dual-reviews/{$m['review_id']}/approve", [], $this->admin(901))->assertOk();
        $this->assertSame(['SUCCESS', 'ACTIVE', 8000], [$this->refundRow($no)->status, $this->license($no), (int) $this->line($no)->refunded_cents]);
        $this->withdraw($m)->assertStatus(409);
    }

    public function test_withdraw_by_a_third_person_tells_both_and_needs_a_reason(): void
    {
        [$no, $s] = $this->approvedSpecial('fail', 'HAS_DATA');
        $this->postJson("/api/v1/market/admin/special-refunds/{$s['id']}/withdraw", [], $this->admin(901))->assertStatus(422);
        $this->withdraw($s, 901, ' ')->assertStatus(422);
        $this->postJson("/api/v1/market/admin/special-refunds/{$s['id']}/withdraw", ['reason' => '不退了'], $this->gw(5))->assertStatus(403);
        $this->assertSame('SUSPENDED', $this->license($no));
        $this->withdraw($s, 901)->assertOk();
        $this->assertEqualsCanonicalizing([900, 902], DB::table('mkt_notifications')->where('event', 'market.special_refund.withdrawn')->pluck('user_id')->map(fn ($x) => (int) $x)->all());
        $this->withdraw(['id' => 999999])->assertStatus(404);
    }

    /** 卸掉过东西的、正在卸的、说不清的、填写权限没放回去的：都不撤，说清楚卸到哪了，什么都不变 */
    public function test_withdraw_stops_when_something_may_be_removed(): void
    {
        foreach ([['run', null, '正在卸载'], ['fail', null, '可能已经卸掉一部分'], ['fail', 'REOPEN_FAILED', '填写权限还没放回去'], ['lose', null, '还不知道结果']] as [$how, $code, $say]) {
            $this->residuals = [];
            $this->loseReply = $how === 'lose';
            [$no, $s] = $this->approvedSpecial($how === 'lose' ? 'run' : $how, $code);
            $iid = array_key_first($this->prepOf($no)['installs']);
            if ($how === 'lose') {
                $this->tasks = array_filter($this->tasks, fn ($t) => $t['task_type'] !== 'uninstall'); // 根本没收到
            }
            $code === 'REOPEN_FAILED' && $this->residuals = [['id' => '5', 'installation_id' => (string) $iid, 'company_id' => 5, 'label' => 'publish_closed', 'status' => 'HOLD']];
            $was = (array) $this->refundRow($no);
            $x = $this->withdraw($s)->assertStatus(409)->assertJsonPath('code', 'REFUND_REMOVED');
            $this->assertStringContainsString($say, $x->json('message'));
            $this->assertStringContainsString('没有撤销', $x->json('message'));
            $this->assertSame($was, (array) $this->refundRow($no));
            $this->assertSame(['SUSPENDED', 'PAYING'], [$this->license($no), DB::table('mka_special_refunds')->where('id', $s['id'])->value('status')]);
            $this->loseReply = false;
        }
        // 卸到一半：两份安装，一份已经卸掉，一份有客户数据
        $this->residuals = [];
        $no = $this->paid();
        $iid = $this->make($no, 'succeeded');
        $this->insts[$iid.'9'] = ['installation_id' => $iid.'9'] + $this->insts[$iid];
        $s = $this->special($no)->assertOk()->json('data');
        [$this->uninstall, $this->stopWhy] = ['done', null];
        $this->postJson("/api/v1/market/admin/dual-reviews/{$s['review_id']}/approve", [], $this->admin(902))->assertOk();
        [$this->uninstall, $this->stopWhy] = ['fail', 'HAS_DATA'];
        $this->sweep();
        $this->sweep();
        $this->assertSame('CLEAN_BLOCKED', $this->refundRow($no)->phase);
        $m = $this->withdraw($s)->assertStatus(409)->json('message');
        $this->assertStringContainsString('安装 '.$iid.'：已经卸掉了', $m);
        $this->assertStringNotContainsString('安装 '.$iid.'9', $m);
        $this->noMoney();
        // 问不到安装服务：不撤
        [$no, $s] = $this->approvedSpecial('fail', 'HAS_DATA');
        $this->down = true;
        $this->assertGreaterThanOrEqual(500, $this->withdraw($s)->status());
        $this->assertSame(['SUSPENDED', 'PENDING'], [$this->license($no), $this->refundRow($no)->status]);
    }

    /** 清掉过残留的不能撤；填写权限自己放回去不算 */
    public function test_withdraw_stops_after_leftovers_were_cleared(): void
    {
        foreach ([['message:message_created', 409], ['publish_closed', 200]] as [$label, $want]) {
            $no = $this->paid();
            $iid = $this->make($no, 'failed');
            $this->residuals = [['id' => '31', 'installation_id' => $iid, 'company_id' => 5, 'label' => $label, 'status' => 'OPEN'],
                ['id' => '32', 'installation_id' => $iid, 'company_id' => 5, 'label' => 'kit:app_created', 'message' => '系统已有业务数据，未删除', 'status' => 'OPEN']];
            $s = $this->special($no)->assertOk()->json('data');
            $this->postJson("/api/v1/market/admin/dual-reviews/{$s['review_id']}/approve", [], $this->admin(902))->assertOk();
            array_shift($this->residuals);
            $this->travel(61)->minutes();
            $this->sweep();
            $this->assertSame('CLEAN_BLOCKED', $this->refundRow($no)->phase);
            $x = $this->withdraw($s)->assertStatus($want);
            $want === 409 && $this->assertStringContainsString('已经清掉过一部分', $x->json('message'));
        }
    }

    /** 撤销和送去退钱只有一个能成 */
    public function test_withdraw_and_sending_money_exclude_each_other(): void
    {
        $no = $this->paid();
        $this->make($no, 'succeeded');
        $s = $this->special($no)->assertOk()->json('data');
        $this->withdraw($s)->assertStatus(409)->assertJsonPath('message', '这张特批还没有批准，在「待我处理」里点「驳回」就行');
        // 已经送出、结果没回来：不能撤
        [$this->uninstall, $this->stopWhy] = ['fail', 'HAS_DATA'];
        $this->postJson("/api/v1/market/admin/dual-reviews/{$s['review_id']}/approve", [], $this->admin(902))->assertOk();
        $id = (int) $this->refundRow($no)->id;
        $this->assertTrue(app(RefundPrep::class)->claimSend($id));
        $this->withdraw($s)->assertStatus(409)->assertJsonPath('message', '已经送去退款了，不能撤销。一直没退成的，请到财务的退款列表处理');
        $this->assertSame('SUSPENDED', $this->license($no));
        DB::table('mkt_refunds')->where('id', $id)->update(['sent_at' => null]);
        // 有人正在推进这一笔：不等，请他过会儿再来
        $lock = Cache::lock('mkt:refund-prep:'.$id, 60);
        $this->assertTrue($lock->get());
        $this->withdraw($s)->assertStatus(409);
        $lock->release();
        // 定时任务早一步读到了这笔单，撤销之后才去送：送不出去
        $stale = $this->refundRow($no);
        $this->withdraw($s)->assertOk();
        $this->assertFalse(app(RefundPrep::class)->claimSend($id));
        app(\App\Modules\Trade\Services\Orders::class)->submitRefund($stale);
        $this->noMoney();
        $this->assertSame('ACTIVE', $this->license($no));
        // 客户自己申请的走财务驳回，不走这里
        $a = $this->paid();
        $this->make($a, 'partial');
        $this->apply($a, 'INSTALL_FAILED')->assertOk();
        $this->expectException(\App\Support\MarketException::class);
        app(RefundPrep::class)->withdraw((int) $this->refundRow($a)->id, fn () => $this->fail('不该走到'));
    }

    /** 卸载命令发出去之前那一刻被撤销了：不发 */
    public function test_uninstall_is_not_sent_after_withdrawal(): void
    {
        [$no] = $this->approvedSpecial('fail', 'HAS_DATA');
        $keys = $this->keys;
        $this->travel(61)->minutes();
        $this->onAsk = function () use ($no) {
            $this->onAsk = null;
            DB::table('mkt_refunds')->where('order_no', $no)->update(['status' => 'REJECTED', 'phase' => 'RELEASED']);
        };
        $this->sweep();
        $this->assertNull($this->onAsk, '真走到了');
        $this->assertSame([$keys, 'REJECTED', 'RELEASED'], [$this->keys, $this->refundRow($no)->status, $this->refundRow($no)->phase]);
    }

    /** 加列以前就批过的：可能已经送出去的一律当作送过 */
    public function test_withdraw_migration_marks_old_rows_that_may_have_been_sent(): void
    {
        [$no] = $this->approvedSpecial('fail', 'HAS_DATA');
        $m = require base_path('database/migrations/2026_12_25_600001_add_refund_withdraw.php');
        $m->up();
        $this->assertNull($this->refundRow($no)->sent_at, '卡在卸载、没送过的还能撤');
        foreach ([['phase' => 'CLEAN'], ['phase' => null], ['phase' => 'CLEAN_BLOCKED', 'error' => 'UPSTREAM_UNAVAILABLE: x']] as $x) {
            DB::table('mkt_refunds')->where('order_no', $no)->update($x + ['error' => null, 'sent_at' => null]);
            $m->up();
            $this->assertNotNull($this->refundRow($no)->sent_at);
        }
    }

    public function test_special_rejected_is_closed_and_can_be_raised_again(): void
    {
        $no = $this->paid();
        $s = $this->special($no, ['reason_code' => 'NOT_DELIVERED'])->assertOk()->json('data');
        $this->postJson("/api/v1/market/admin/dual-reviews/{$s['review_id']}/reject", ['note' => '不行'], $this->admin(901))->assertOk();
        $this->assertSame('REJECTED', DB::table('mka_special_refunds')->value('status'));
        $this->assertNull($this->refundRow($no));
        $this->special($no, ['reason_code' => 'NOT_DELIVERED'])->assertOk();
    }

    public function test_special_failure_restores_license(): void
    {
        $no = $this->paid();
        $s = $this->special($no, ['reason_code' => 'NOT_DELIVERED'])->assertOk()->json('data');
        $this->billingRefuses = true;
        $this->postJson("/api/v1/market/admin/dual-reviews/{$s['review_id']}/approve", [], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'FAILED');
        $this->assertSame(['FAILED', 'RELEASED', 'ACTIVE', 'FAILED'], [$this->refundRow($no)->status, $this->refundRow($no)->phase, $this->license($no), DB::table('mka_special_refunds')->value('status')]);
        $this->assertSame(0, (int) $this->line($no)->refunded_cents);
    }

    /** 卸载是后来才完成的，那时 billing 拒绝：特批单也要收尾，不能一直停在「退款中」 */
    public function test_special_refused_after_cleanup_is_closed_too(): void
    {
        $no = $this->paid();
        $this->make($no, 'succeeded');
        $s = $this->special($no)->assertOk()->json('data');
        $this->uninstall = 'run';
        $this->postJson("/api/v1/market/admin/dual-reviews/{$s['review_id']}/approve", [], $this->admin(901))->assertOk();
        $this->tasks[array_key_last($this->tasks)]['status'] = 'SUCCEEDED';
        $this->insts = array_map(fn ($i) => ['status' => 'UNINSTALLED'] + $i, $this->insts);
        $this->billingRefuses = true;
        $this->sweep();
        $this->sweep();
        $this->assertSame(['FAILED', 'ACTIVE'], [DB::table('mka_special_refunds')->value('status'), $this->license($no)]);
    }

    // ---------- 报修 ----------
    public function test_repair_never_refunds(): void
    {
        $no = $this->paid();
        $this->make($no, 'succeeded');
        $a = $this->apply($no, 'REPAIR')->assertOk()->assertJsonPath('data.request_cents', 0)->json('data');
        $this->apply($no, 'REPAIR')->assertStatus(409);
        $this->assertFalse((bool) $this->line($no)->aftersale_open);
        $act = fn (string $x, array $b = []) => $this->postJson("/api/v1/market/admin/after-sales/{$a['id']}/$x", $b, $this->admin());
        $act('agree')->assertStatus(422);
        DB::table('mka_after_sales')->where('id', $a['id'])->update(['partner_deadline_at' => '2020-01-01 00:00:00']);
        app(\App\Modules\AfterSale\Services\AfterSales::class)->sweep();
        $this->assertSame('PARTNER_HANDLING', DB::table('mka_after_sales')->where('id', $a['id'])->value('status'));
        $this->assertGreaterThan(Clock::ts(), DB::table('mka_after_sales')->where('id', $a['id'])->value('partner_deadline_at'));
        $act('repair', ['note' => '修'])->assertOk()->assertJsonPath('data.status', 'REPAIRING');
        $this->postJson("/api/v1/market/after-sales/{$a['id']}/confirm-fixed", [], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'CLOSED');
        $this->assertNull($this->refundRow($no));
    }

    public function test_open_repair_does_not_block_install_failed_refund(): void
    {
        $no = $this->paid();
        $this->make($no, 'failed');
        $rep = $this->apply($no, 'REPAIR')->assertOk()->json('data');
        $this->apply($no, 'INSTALL_FAILED')->assertOk();
        $this->postJson("/api/v1/market/after-sales/{$rep['id']}/cancel", [], $this->gw(5))->assertOk();
        $this->assertTrue((bool) $this->line($no)->aftersale_open, '关掉报修不能把退款的占用也放开');
    }

    // ---------- 付款同意 ----------
    public function test_consent_is_stored_from_server_text(): void
    {
        $terms = $this->getJson('/api/v1/market/refund-terms', $this->gw(5))->assertOk()->assertJsonPath('data.required', false)->json('data');
        $go = function (?array $t) {
            [, $sid] = $this->makeProduct([], ['list_price_cents' => 8000]);
            $q = $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sid]]], $this->gw(5))->assertOk()->json('data');

            return $this->postJson('/api/v1/market/orders', ['submit_token' => $q['submit_token']] + ($t !== null ? ['refund_terms' => $t] : []), $this->gw(5));
        };
        $no = $go(['agreed' => true, 'version' => $terms['version'], 'text' => '伪造的'])->assertOk()->json('data.order_no');
        $c = DB::table('mkt_order_consents')->where('order_no', $no)->first();
        $this->assertSame([$terms['text'], hash('sha256', $terms['text']), 10], [$c->terms_text, $c->terms_sha256, (int) $c->user_id]);
        $go(['agreed' => true, 'version' => '旧的'])->assertStatus(409)->assertJsonPath('code', 'REFUND_TERMS_CHANGED');
        $go(null)->assertOk(); // 旧页面不传：没打开强制之前不影响付款
        DB::table('mkt_settings')->insert(['key' => 'refund_terms.required', 'value' => 'on', 'updated_at' => now()]);
        $go(null)->assertStatus(422)->assertJsonPath('code', 'REFUND_TERMS_REQUIRED');
        $go(['agreed' => false, 'version' => $terms['version']])->assertStatus(422);
        $this->assertSame(1, DB::table('mkt_order_consents')->count());
    }

    public function test_policy_tells_the_truth(): void
    {
        $no = $this->paid();
        $get = fn (string $no, int $c = 5, string $role = 'super_admin') => $this->getJson("/api/v1/market/orders/$no/refund-policy", $this->gw($c, 10, $role));
        $get($no, 6)->assertStatus(404);
        $get($no, 5, 'member')->assertStatus(403);
        $get($no)->assertOk()->assertJsonPath('data.lines.0.can_refund', false)->assertJsonPath('data.lines.0.code', 'NOT_INSTALLED');
        $this->make($no, 'failed');
        $get($no)->assertJsonPath('data.lines.0.kind', 'INSTALL_FAILED')->assertJsonPath('data.lines.0.refundable_cents', 8000);
        $this->apply($no, 'INSTALL_FAILED')->assertOk();
        $get($no)->assertJsonPath('data.lines.0.code', 'REFUNDING');
        $no = $this->paid();
        $this->make($no, 'succeeded');
        $get($no)->assertJsonPath('data.lines.0.code', 'INSTALLED')->assertJsonPath('data.lines.0.can_repair', true);
    }

    // ---------- 付了钱没装成过，商品装不了了 ----------
    private function gone(int $pid, bool $gone = true): void
    {
        DB::table('mkt_products')->where('id', $pid)->update(['deleted_at' => $gone ? Clock::ts() : null, 'status' => 'OFF_SHELF']);
    }

    private function policy(string $no, int $line = 1): array
    {
        return app(\App\Modules\Refund\Services\RefundPolicy::class)->forOrder(DB::table('mkt_orders')->where('order_no', $no)->first())['lines'][$line - 1];
    }

    public function test_deleted_before_install_is_refundable_even_after_seven_days(): void
    {
        $no = $this->paid();
        $pid = (int) $this->line($no)->product_id;
        $this->assertSame('NOT_INSTALLED', $this->policy($no)['code']);
        $this->apply($no, 'UNAVAILABLE')->assertStatus(409)->assertJsonPath('code', 'INSTALL_AVAILABLE');
        DB::table('mkt_orders')->where('order_no', $no)->update(['paid_at' => Clock::ts(Clock::now()->subDays(40))]);
        $this->gone($pid);
        $p = $this->policy($no);
        $this->assertSame([true, 'UNAVAILABLE', 8000], [$p['can_refund'], $p['kind'], $p['refundable_cents']]);
        $this->assertStringContainsString('可以申请全额退款', $p['text']);
        $m = $this->postJson('/api/v1/market/licenses/'.$this->line($no)->license_id.'/install', ['target' => ['kind' => 'NEW_SYSTEM']], $this->gw(5))->assertStatus(409)->json('message');
        $this->assertStringContainsString('在订单里申请全额退款', $m);
        $this->apply($no, 'UNAVAILABLE')->assertOk()->assertJsonPath('data.status', 'REFUND_REVIEW')->assertJsonPath('data.responsible', 'NONE');
        $r = $this->refundRow($no);
        $this->assertSame(['unavailable', 'SUSPENDED', null], [$r->category, $this->license($no), $r->approver_id]);
        $this->sweep();
        $this->verify($no)->assertOk()->assertJsonPath('data.checked', true);
        $this->billingCallback($this->billingRefundDecided($no))->assertOk();
        $this->assertSame(['REFUNDED', 8000], [$this->line($no)->status, (int) $this->line($no)->refunded_cents]);
        $this->assertSame([], $this->keys);
    }

    /** 装不了也要先看有没有装成功过；本地没记到、安装服务有记录的也算；查不到就不受理 */
    public function test_unavailable_still_checks_real_installs(): void
    {
        $done = $this->paid();
        $this->make($done, 'succeeded');
        $this->gone((int) $this->line($done)->product_id);
        $this->apply($done, 'UNAVAILABLE')->assertStatus(409)->assertJsonPath('code', 'INSTALL_SUCCEEDED');
        $this->assertSame('INSTALLED', $this->policy($done)['code']);

        $no = $this->paid();
        $this->gone((int) $this->line($no)->product_id);
        $this->down = true;
        $this->apply($no, 'UNAVAILABLE')->assertStatus(409)->assertJsonPath('code', 'INSTALL_UNVERIFIED');
        $this->down = false;
        $lid = (int) $this->line($no)->license_id;
        $this->tasks['801'] = ['task_id' => '801', 'task_type' => 'install', 'status' => 'RUNNING', 'company_id' => 5, 'license_id' => $lid, 'result' => [], 'children' => []];
        $this->apply($no, 'UNAVAILABLE')->assertStatus(409)->assertJsonPath('code', 'AFTERSALE_NOT_ALLOWED');
        $this->tasks['801'] = ['status' => 'SUCCEEDED', 'result' => ['outcome' => 'succeeded']] + $this->tasks['801'];
        $this->apply($no, 'UNAVAILABLE')->assertStatus(409)->assertJsonPath('code', 'INSTALL_SUCCEEDED');
        $this->assertSame(0, DB::table('mkt_refunds')->count());
        $this->assertSame(0, (int) $this->line($no)->aftersale_open);
    }

    public function test_recalled_or_stopped_counts_only_without_a_replacement(): void
    {
        $no = $this->paid();
        $l = $this->line($no);
        DB::table('mkt_product_versions')->where('id', $l->version_id)->update(['review_status' => 'YANKED']);
        $new = DB::table('mkt_product_versions')->insertGetId(['product_id' => $l->product_id, 'version' => '1.0.1', 'package_sha256' => str_repeat('b', 64), 'review_status' => 'RELEASED', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('mkt_products')->where('id', $l->product_id)->update(['current_version_id' => $new]);
        $this->apply($no, 'UNAVAILABLE')->assertStatus(409)->assertJsonPath('code', 'INSTALL_AVAILABLE');
        DB::table('mkt_products')->where('id', $l->product_id)->update(['current_version_id' => null]);
        $this->assertStringContainsString('召回', $this->policy($no)['text']);
        $this->apply($no, 'UNAVAILABLE')->assertOk();

        $no = $this->paid();
        $hold = DB::table('mkt_product_holds')->insertGetId(['product_id' => $this->line($no)->product_id, 'kind' => 'EMERGENCY', 'status' => 'ACTIVE', 'open_key' => 1, 'install_stop' => false, 'reason' => 'x', 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('NOT_INSTALLED', $this->policy($no)['code'], '只停售、没停止安装');
        DB::table('mkt_product_holds')->where('id', $hold)->update(['install_stop' => true]);
        $this->assertSame('UNAVAILABLE', $this->policy($no)['code']);
    }

    private function notes(string ...$no): array
    {
        return $this->postJson('/api/v1/market/admin/refunds/notes', ['refund_keys' => array_map(fn ($n) => $this->refundRow($n)->refund_key, $no)], $this->gw(1, 900, 'super_admin', true))->assertOk()->json('data.items');
    }

    /** 申请以后商品又能装了：照退，审批页写明 */
    public function test_restored_after_applying_is_still_refunded(): void
    {
        $no = $this->paid();
        $pid = (int) $this->line($no)->product_id;
        $this->gone($pid);
        $this->apply($no, 'UNAVAILABLE')->assertOk();
        $this->sweep();
        $this->assertSame([], $this->notes($no));
        $this->gone($pid, false);
        $n = $this->notes($no);
        $this->assertCount(1, $n);
        $this->assertStringContainsString('商品已恢复可装', $n[0]['restored']['text']);
        $this->assertStringContainsString('可以批准退款；也可以先联系客户', $n[0]['restored']['text']);
        $this->verify($no)->assertOk()->assertJsonPath('data.phase', 'CLEAN');
        $this->billingCallback($this->billingRefundDecided($no))->assertOk();
        $this->assertSame(['REFUNDED', 8000], [$this->line($no)->status, (int) $this->line($no)->refunded_cents]);
        $this->assertSame([], $this->notes($no));
        $this->postJson('/api/v1/market/admin/refunds/notes', ['refund_keys' => ['x']], $this->gw(5))->assertStatus(403);
    }

    /** 申请以后自己装成功了：批准和打款前都拦 */
    public function test_restored_and_installed_is_not_refunded(): void
    {
        foreach (['task', 'instance'] as $seen) {
            $no = $this->paid();
            $l = $this->line($no);
            $this->gone((int) $l->product_id);
            $this->apply($no, 'UNAVAILABLE')->assertOk();
            $this->sweep();
            $this->gone((int) $l->product_id, false);
            $this->verify($no)->assertOk(); // 批准那一刻还没装
            if ($seen === 'task') {
                $this->tasks['7001'] = ['task_id' => '7001', 'task_type' => 'install', 'status' => 'SUCCEEDED', 'company_id' => 5, 'license_id' => (int) $l->license_id, 'result' => ['outcome' => 'succeeded'], 'children' => []];
            } else {
                $this->insts['7002'] = ['installation_id' => '7002', 'company_id' => 5, 'license_id' => (int) $l->license_id, 'status' => 'ACTIVE'];
            }
            $this->verify($no)->assertStatus(409)->assertJsonPath('code', 'INSTALL_SUCCEEDED');
            $this->assertSame([], $this->keys);
            $this->assertSame(0, (int) $this->line($no)->refunded_cents);
        }
    }

    /** 客户改主意要安装：财务驳回，授权恢复，售后单自动关；没恢复的驳回后单子留着，恢复以后不能再按这个理由重提 */
    public function test_restored_then_rejected_goes_back_to_install(): void
    {
        $no = $this->paid();
        $pid = (int) $this->line($no)->product_id;
        $this->gone($pid);
        $this->apply($no, 'UNAVAILABLE')->assertOk();
        $this->gone($pid, false);
        $this->billingCallback($this->billingRefundDecided($no, 'REFUND_REJECTED'))->assertOk();
        $this->assertSame(['ACTIVE', 'TO_INSTALL', 0, 0], [$this->license($no), $this->line($no)->status, (int) $this->line($no)->refunded_cents, (int) $this->line($no)->aftersale_open]);
        $this->assertSame('CLOSED', DB::table('mka_after_sales')->where('order_no', $no)->value('status'));
        $this->apply($no, 'UNAVAILABLE')->assertStatus(409)->assertJsonPath('code', 'INSTALL_AVAILABLE');

        $no = $this->paid();
        $pid = (int) $this->line($no)->product_id;
        $this->gone($pid);
        $this->apply($no, 'UNAVAILABLE')->assertOk();
        $this->billingCallback($this->billingRefundDecided($no, 'REFUND_REJECTED'))->assertOk();
        $a = DB::table('mka_after_sales')->where('order_no', $no)->first();
        $this->assertSame('REFUND_FAILED', $a->status);
        $this->gone($pid, false);
        $this->postJson("/api/v1/market/admin/after-sales/{$a->id}/retry", [], $this->gw(1, 900, 'super_admin', true))->assertStatus(409)->assertJsonPath('code', 'INSTALL_AVAILABLE');
    }

    /** 只是没提交成功（计费当时拒了）：商品恢复以后重试，还算原来那次申请 */
    public function test_unsent_application_survives_restore(): void
    {
        $no = $this->paid();
        $pid = (int) $this->line($no)->product_id;
        $this->gone($pid);
        $this->billingRefuses = true;
        $this->apply($no, 'UNAVAILABLE');
        $a = DB::table('mka_after_sales')->where('order_no', $no)->first();
        $this->assertSame('REFUND_FAILED', $a->status);
        $this->billingRefuses = false;
        $this->gone($pid, false);
        $this->postJson("/api/v1/market/admin/after-sales/{$a->id}/retry", [], $this->gw(1, 900, 'super_admin', true))->assertOk()->assertJsonPath('data.status', 'REFUND_REVIEW');
        $this->sweep();
        $this->verify($no)->assertOk();
    }

    private function oldNotice(string $no, array $x = []): void
    {
        $l = $this->line($no);
        DB::table('mkt_notifications')->insert($x + ['event' => 'market.install.unavailable', 'channel' => 'inbox', 'company_id' => 5, 'user_id' => 10, 'title' => 't', 'content' => '原因：x。您已付款、还没有安装，现在装不了了。请联系平台客服处理，订单号 '.$no.'。',
            'ref' => 'stranded:'.$l->id, 'status' => 'SENT', 'next_at' => Clock::ts(), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_notice_is_sent_once_only_to_those_who_still_need_it(): void
    {
        $svc = app(\App\Modules\Refund\Services\RefundNotice::class);
        $mk = function (array $x = [], bool $gone = true): string {
            $no = $this->paid();
            $this->oldNotice($no, $x);
            $gone && $this->gone((int) $this->line($no)->product_id);

            return $no;
        };
        $want = $mk();
        $mk([], false);                                              // 又能装了
        $mk(['content' => '请打开订单，点「申请售后」申请退款。']); // 当时就写了能申请
        $mk(['status' => 'FAILED']);                                 // 没送到
        $mk(['company_id' => 6]);                                    // 对不上
        $this->make($mk(), 'succeeded');                             // 装成功了
        $this->apply($mk(), 'UNAVAILABLE')->assertOk();              // 正在退
        $this->apply($paidBack = $mk(), 'UNAVAILABLE')->assertOk();
        $this->sweep();
        $this->billingCallback($this->billingRefundDecided($paidBack))->assertOk(); // 退完了
        $done = $mk();                                               // 本地没记到，安装服务说装成功过
        $this->tasks['7003'] = ['task_id' => '7003', 'task_type' => 'install', 'status' => 'SUCCEEDED', 'company_id' => 5, 'license_id' => (int) $this->line($done)->license_id, 'result' => ['outcome' => 'succeeded'], 'children' => []];

        $p = $svc->plan();
        $this->assertSame([$want], array_column($p['send'], 'order_no'));
        $this->assertEquals(['商品又能装了' => 1, '旧通知没有送到' => 1, '对不上订单' => 1, '已装成功' => 2, '正在退款' => 1, '已退款' => 1], $p['skipped']);
        $sent = fn () => DB::table('mkt_notifications')->where('event', 'market.refund.self_service');
        $this->artisan('market:refund-notice')->assertSuccessful();
        $this->artisan('market:refund-notice', ['--send' => true])->assertFailed();
        $this->artisan('market:refund-notice', ['--send' => true, '--expect' => '2'])->assertFailed();
        $this->assertSame(0, $sent()->count());
        $this->artisan('market:refund-notice', ['--send' => true, '--expect' => '1'])->assertSuccessful();
        $m = $sent()->get();
        $this->assertSame([1, 5, 10], [$m->count(), (int) $m[0]->company_id, (int) $m[0]->user_id]);
        $this->assertStringContainsString($want, $m[0]->content);
        $sent()->update(['created_at' => now()->subDays(3)]);
        $this->artisan('market:refund-notice', ['--send' => true, '--expect' => '0'])->assertSuccessful();
        $this->assertSame(1, $sent()->count());
    }

    /** 查不到安装记录的先不发；规则没准备好一条都不发 */
    public function test_notice_waits_when_unsure(): void
    {
        $svc = app(\App\Modules\Refund\Services\RefundNotice::class);
        $no = $this->paid();
        $this->oldNotice($no);
        $this->gone((int) $this->line($no)->product_id);
        $this->down = true;
        $this->assertSame(['查不到安装记录' => 1], $svc->plan()['skipped']);
        $this->down = false;
        $this->assertCount(1, $svc->plan()['send']);
        \Illuminate\Support\Facades\Schema::drop('lic_first_installs');
        $this->artisan('market:refund-notice', ['--send' => true, '--expect' => '1'])->assertFailed();
        $this->assertSame(0, DB::table('mkt_notifications')->where('event', 'market.refund.self_service')->count());
    }

    public function test_notice_hook_waits_for_the_tables(): void
    {
        $this->assertTrue(\App\Modules\License\Services\InstallProof::refundsBlocked());
        \Illuminate\Support\Facades\Schema::drop('lic_first_installs');
        $this->assertFalse(\App\Modules\License\Services\InstallProof::refundsBlocked());
    }

    /** 后端先上、页面没跟上：旧页面能点的每一种退款被拒时，都要有中文说明和下一步（页面对不认识的错误码原样显示后端的话） */
    public function test_old_page_gets_readable_refusals(): void
    {
        $fresh = $this->paid();
        $done = $this->paid();
        $this->make($done, 'succeeded');
        foreach ([$fresh, $done] as $no) {
            foreach (['UNUSED_REFUND', 'INSTALL_FAILED', 'QUALITY', 'MANAGED_NO_REASON', 'BUNDLE_PARTIAL', 'SUB_CANCEL'] as $kind) {
                foreach ([['line_nos' => [1], 'whole_order' => false], ['line_nos' => [1], 'whole_order' => true]] as $x) {
                    $r = $this->postJson('/api/v1/market/after-sales', $x + ['order_no' => $no, 'kind' => $kind, 'reason' => '旧页面提交', 'evidence' => []], $this->gw(5));
                    $this->assertContains($r->status(), [403, 409], $kind);
                    $m = (string) $r->json('message');
                    $this->assertMatchesRegularExpression('/^[^A-Za-z]{10,}$/u', $m, $kind.'：不能有英文代码');
                    $this->assertMatchesRegularExpression('/联系平台客服|报修|不能按安装失败退款/u', $m, $kind.'：要说清下一步或原因');
                    // 这几个码页面会用自己的话盖掉后端的说明，不能用
                    $this->assertNotContains($r->json('code'), ['FEATURE_DISABLED', 'FINANCE_FORBIDDEN', 'PLATFORM_ONLY', 'VALIDATION_FAILED', 'APP_LICENSE_SUSPENDED']);
                }
            }
        }
        $this->assertSame(0, DB::table('mkt_refunds')->count() + DB::table('mka_after_sales')->count());
        // 旧页面付款时不带「同意规则」，照样能提交
        $this->assertNotSame('', $this->paid());
    }

    /** 旧页面没有这个类型：选「安装失败」「未安装退款」也按它受理；还能装的不换 */
    public function test_old_page_kinds_are_switched(): void
    {
        foreach (['INSTALL_FAILED', 'UNUSED_REFUND'] as $kind) {
            $no = $this->paid();
            $this->apply($no, $kind)->assertStatus($kind === 'INSTALL_FAILED' ? 409 : 403);
            $this->gone((int) $this->line($no)->product_id);
            $this->apply($no, $kind)->assertOk()->assertJsonPath('data.kind_code', 'UNAVAILABLE')->assertJsonPath('data.kind_name', '商品装不了')->assertJsonPath('data.kind', 'INSTALL_FAILED');
        }
    }

    /** 组合：删的是普通项，只退那一项；删的是核心项，没装的都能退 */
    public function test_bundle_core_and_other_items(): void
    {
        foreach ([false, true] as $core) {
            $kids = [$this->makeProduct([], ['list_price_cents' => 30000]), $this->makeProduct([], ['list_price_cents' => 20000])];
            [$bid, $bsku] = $this->makeProduct(['product_type' => 'BUNDLE', 'bundle_kind' => 'SAME_OWNER'], ['list_price_cents' => 40000], false);
            foreach ($kids as $i => [$p, $sk]) {
                DB::table('mkt_bundle_items')->insert(['bundle_product_id' => $bid, 'child_product_id' => $p, 'child_sku_id' => $sk, 'sort' => $i, 'created_at' => now(), 'updated_at' => now()]);
            }
            $no = $this->buy(5, [['sku_id' => $bsku]]);
            $this->billingPaid($no);
            $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'ref_id' => $no, 'status' => 'PAID'])->assertOk();
            DB::table('mkt_order_lines')->where('order_no', $no)->update(['is_core' => false]);
            DB::table('mkt_order_lines')->where('order_no', $no)->where('product_id', $kids[0][0])->update(['is_core' => $core]);
            $n = fn (int $i) => (int) DB::table('mkt_order_lines')->where('order_no', $no)->where('product_id', $kids[$i][0])->value('line_no');
            $this->gone($kids[0][0]);
            $send = fn (array $nos) => $this->postJson('/api/v1/market/after-sales', ['order_no' => $no, 'kind' => 'UNAVAILABLE', 'line_nos' => $nos, 'reason' => 'x'], $this->gw(5));
            if ($core) {
                $send([$n(0), $n(1)])->assertOk()->assertJsonPath('data.request_cents', 40000);
            } else {
                $d = $send([$n(0), $n(1)])->assertStatus(409)->assertJsonPath('code', 'INSTALL_AVAILABLE')->json('data');
                $this->assertSame([$n(0)], $d['eligible_lines']);
                $send([$n(0)])->assertOk()->assertJsonPath('data.request_cents', 24000);
            }
        }
    }

    /** 建表建到一半断掉，重跑要把漏的索引补上，尤其是防重复的唯一索引；已有的数据和生效时间不变 */
    public function test_migration_rerun_adds_missing_indexes(): void
    {
        $no = $this->paid();
        $this->make($no, 'succeeded');
        $before = [DB::table('lic_first_installs')->count(), DB::table('mkt_settings')->where('key', 'refund_rules.effective_at')->value('value')];
        $this->assertSame(1, $before[0]);
        $want = ['lic_first_installs' => ['license_id' => true, 'order_no' => false], 'mkt_refunds' => ['phase' => false], 'mka_special_refunds' => ['special_no' => true, 'status' => false], 'mkt_order_consents' => ['order_no' => true]];
        foreach ($want as $table => $cols) {
            foreach ($cols as $c => $u) {
                $this->assertTrue(Schema::hasIndex($table, [$c], $u ? 'unique' : null), "$table.$c");
                Schema::table($table, fn ($t) => $u ? $t->dropUnique([$c]) : $t->dropIndex([$c]));
                $this->assertFalse(Schema::hasIndex($table, [$c]));
            }
        }
        $m = require database_path('migrations/2026_12_24_600001_create_refund_rules_tables.php');
        $m->up();
        $m->up();
        foreach ($want as $table => $cols) {
            foreach ($cols as $c => $u) {
                $this->assertTrue(Schema::hasIndex($table, [$c], $u ? 'unique' : null), "$table.$c");
            }
        }
        $this->assertSame($before, [DB::table('lic_first_installs')->count(), DB::table('mkt_settings')->where('key', 'refund_rules.effective_at')->value('value')]);
    }

    /** 组合只退一部分有自己的开关：只开「没安装」不能借它绕过去，直接调接口也拦；两个都开能退；整套退不受影响 */
    public function test_open_unused_switch_does_not_open_bundle_partial(): void
    {
        $this->setSwitch('unused', true);
        $kids = [$this->makeProduct([], ['list_price_cents' => 30000]), $this->makeProduct([], ['list_price_cents' => 20000])];
        [$bid, $bsku] = $this->makeProduct(['product_type' => 'BUNDLE', 'bundle_kind' => 'SAME_OWNER'], ['list_price_cents' => 40000], false);
        foreach ($kids as $i => [$p, $sk]) {
            DB::table('mkt_bundle_items')->insert(['bundle_product_id' => $bid, 'child_product_id' => $p, 'child_sku_id' => $sk, 'sort' => $i, 'created_at' => now(), 'updated_at' => now()]);
        }
        $buy = function (int $co) use ($bsku): array { // 每次换一家企业：只退一件后还留着另一件，再买会按已拥有抵扣
            $no = $this->buy($co, [['sku_id' => $bsku]]);
            $this->billingPaid($no);
            $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'ref_id' => $no, 'status' => 'PAID'])->assertOk();

            return [$no, DB::table('mkt_order_lines')->where('order_no', $no)->where('pay_cents', '>', 0)->orderBy('line_no')->pluck('line_no')->map(fn ($x) => (int) $x)->all()];
        };
        $send = fn (string $no, string $kind, array $nos) => $this->postJson('/api/v1/market/after-sales', ['order_no' => $no, 'kind' => $kind, 'line_nos' => $nos, 'reason' => 'x'], $this->gw((int) DB::table('mkt_orders')->where('order_no', $no)->value('company_id')));
        [$no, $nos] = $buy(5);
        $this->assertCount(2, $nos);
        foreach (['UNUSED_REFUND', 'BUNDLE_PARTIAL'] as $kind) {
            foreach ($nos as $one) {
                $send($no, $kind, [$one])->assertStatus(403)->assertJsonPath('code', 'REFUND_CLOSED')->assertJsonPath('data.category', 'bundle_partial');
            }
        }
        $this->assertSame(0, DB::table('mka_after_sales')->count() + DB::table('mkt_refunds')->count());
        $this->assertSame(['UNUSED_REFUND'], $this->policy($no, $nos[0])['kinds']);
        $send($no, 'UNUSED_REFUND', $nos)->assertOk()->assertJsonPath('data.request_cents', 40000); // 整套退
        $this->setSwitch('bundle_partial', true);
        foreach (['UNUSED_REFUND', 'BUNDLE_PARTIAL'] as $i => $kind) {
            [$no, $nos] = $buy(6 + $i);
            $this->assertSame(['UNUSED_REFUND', 'BUNDLE_PARTIAL'], $this->policy($no, $nos[0])['kinds']);
            $send($no, $kind, [$nos[1]])->assertOk()->assertJsonPath('data.request_cents', 10000); // 40000 - 留下那件的单价 30000
        }
        [$no, $nos] = $buy(8);
        $this->setSwitch('unused', false);
        $this->assertSame(['BUNDLE_PARTIAL'], $this->policy($no, $nos[0])['kinds']);
        $send($no, 'UNUSED_REFUND', $nos)->assertStatus(403)->assertJsonPath('data.category', 'unused');
    }

    /** 页面按 kinds 给选项：新订单、规则生效前的旧订单、免费订单各能选哪几种 */
    public function test_policy_lists_every_kind_that_is_open(): void
    {
        $managed = fn (string $no) => DB::table('lic_licenses')->where('id', $this->line($no)->license_id)->update(['mode' => 'MANAGED']);
        $kinds = fn (string $no) => $this->policy($no)['kinds'];
        $fresh = $this->paid();
        $failed = $this->paid();
        $this->make($failed, 'failed');
        $done = $this->paid();
        $this->make($done, 'succeeded');
        $manage = $this->paid();
        $this->make($manage, 'succeeded');
        $managed($manage);
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 0]);
        $free = $this->buy(5, [['sku_id' => $sid]]);
        $this->assertNotNull($this->line($free));
        // 新订单：只有没装成功的能退
        $this->assertSame([[], ['INSTALL_FAILED'], [], []], array_map($kinds, [$fresh, $failed, $done, $manage]));
        $this->setSwitch('quality', true);
        $this->assertSame([[], ['QUALITY']], array_map($kinds, [$fresh, $done]));
        $this->setSwitch('quality', false);
        // 旧订单：原来能退的都还在
        $this->oldRules();
        $this->assertSame([['UNUSED_REFUND'], ['INSTALL_FAILED'], ['QUALITY'], ['QUALITY', 'MANAGED_NO_REASON']], array_map($kinds, [$fresh, $failed, $done, $manage]));
        $lic = DB::table('mkt_order_lines')->where('order_no', $done);
        $lic->update(['period_months' => 12]);
        $this->assertSame(['QUALITY', 'SUB_CANCEL'], $kinds($done));
        // 免费订单：新旧都没有能退的
        $this->assertSame([], $kinds($free));
        $this->assertFalse($this->policy($free)['can_refund']);
        DB::table('mkt_settings')->where('key', 'refund_rules.effective_at')->delete();
        $this->assertSame([], $kinds($free));
    }

    /** 旧页面只认 kind：三端的列表、详情都不能出现它不认识的代码，记录里也不写英文代码 */
    public function test_old_pages_never_see_a_code_they_do_not_know(): void
    {
        $old = ['UNUSED_REFUND', 'BUNDLE_PARTIAL', 'MANAGED_NO_REASON', 'QUALITY', 'SUB_CANCEL', 'INSTALL_FAILED'];
        $no = $this->paid();
        $this->gone((int) $this->line($no)->product_id);
        $a = $this->apply($no, 'UNAVAILABLE')->assertOk()->json('data');
        $no = $this->paid();
        $this->make($no, 'succeeded');
        $b = $this->apply($no, 'REPAIR')->assertOk()->json('data');
        foreach ([$a['id'] => ['INSTALL_FAILED', 'UNAVAILABLE', '商品装不了'], $b['id'] => ['QUALITY', 'REPAIR', '报修']] as $id => [$kind, $code, $name]) {
            foreach (["/api/v1/market/after-sales/$id", "/api/v1/market/admin/after-sales/$id"] as $url) {
                $d = $this->getJson($url, str_contains($url, 'admin') ? $this->admin() : $this->gw(5))->assertOk()->json('data');
                $this->assertSame([$kind, $code, $name], [$d['kind'], $d['kind_code'], $d['kind_name']], $url);
                foreach ($d['logs'] as $l) {
                    $this->assertDoesNotMatchRegularExpression('/[A-Z_]{4,}/', (string) $l['note']);
                }
            }
        }
        foreach ($this->getJson('/api/v1/market/after-sales', $this->gw(5))->assertOk()->json('data.items') as $x) {
            $this->assertContains($x['kind'], $old);
        }
        $this->assertSame('REPAIR', DB::table('mka_after_sales')->where('id', $b['id'])->value('kind'), '库里存的还是真正的类型');
    }
}
