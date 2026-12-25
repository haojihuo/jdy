<?php

namespace Tests\Modules\AfterSale;

use App\Support\Clock;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 按「安装失败」退款时，逐个商品核对 installer 的真实记录（product/69 第 1 步）。
 * 装成功过的、正在装的、没装过的、查不到或查询失败的，一律不受理；提交、批准、打款前各查一次。
 */
class InstallFailedProofTest extends TestCase
{
    use \Tests\Modules\Trade\BillingFake;

    /** @var array<int, array> 任务号 => installer 任务详情 */
    private array $tasks = [];

    /** @var array<int, list<array>> 授权号 => installer 实例 */
    private array $insts = [];

    /** null = 正常；down = 连不上；500；html = 返回的不是约定格式；empty = 没有 items */
    private ?string $broken = null;

    private int $asked = 0;

    private ?\Closure $onAsk = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(function (Request $r) {
            $url = $r->url();
            if (! str_contains($url, 'installer.test')) {
                return null;
            }
            if ($r->method() === 'POST' && str_ends_with($url, '/tasks') && $r['task_type'] === 'uninstall') { // 卸载马上完成
                foreach ($this->insts as $lid => $list) {
                    foreach ($list as $i => $x) {
                        $x['installation_id'] === $r['payload']['installation_id'] && $this->insts[$lid][$i]['status'] = 'UNINSTALLED';
                    }
                }

                return Http::response(['code' => 'OK', 'data' => ['task_id' => 'U1', 'status' => 'PENDING']]);
            }
            if ($r->method() !== 'GET') {
                return null;
            }
            $this->asked++;
            if ($this->onAsk !== null) {
                ($this->onAsk)($url);
            }
            if ($this->broken === 'down') {
                throw new ConnectionException('installer down');
            }
            if ($this->broken === '500') {
                return Http::response('oops', 500);
            }
            if ($this->broken === 'html') {
                return Http::response('<html>ok</html>', 200);
            }
            if ($this->broken === 'empty') {
                return Http::response(['code' => 'OK', 'data' => []]);
            }
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            if (preg_match('#/tasks/(\w+)\?#', $url, $m)) {
                return isset($this->tasks[$m[1]]) ? Http::response(['code' => 'OK', 'data' => $this->tasks[$m[1]]]) : Http::response(['code' => 'NOT_FOUND', 'message' => '没有'], 404);
            }
            if (str_contains($url, '/market/tasks')) {
                $all = array_values(array_filter($this->tasks, fn ($t) => (int) $t['license_id'] === (int) ($q['license_id'] ?? 0)));

                return Http::response(['code' => 'OK', 'data' => ['items' => $all, 'total' => count($all)]]);
            }
            if (str_contains($url, '/market/residuals')) {
                return Http::response(['code' => 'OK', 'data' => ['items' => [], 'total' => 0]]);
            }
            if (str_contains($url, '/market/installations')) {
                return Http::response(['code' => 'OK', 'data' => ['items' => $this->insts[(int) ($q['license_id'] ?? 0)] ?? []]]);
            }

            return null;
        });
        $this->fakeServices();
        $this->refundMode = 'PENDING';
    }

    private function paid(array $items, int $company = 5): string
    {
        $no = $this->buy($company, $items);
        $this->billingPaid($no);
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'ref_id' => $no, 'status' => 'PAID'])->assertOk();

        return $no;
    }

    private function line(string $no, int $n = 1): object
    {
        return DB::table('mkt_order_lines')->where('order_no', $no)->where('line_no', $n)->first();
    }

    /** 把一行摆成装过一次的样子；$outcome：succeeded / partial / failed / running */
    private function installed(object $l, string $outcome, ?string $instStatus = null): string
    {
        $task = (string) (9000 + (int) $l->id);
        $status = ['succeeded' => 'SUCCEEDED', 'partial' => 'SUCCEEDED', 'failed' => 'COMPENSATED', 'running' => 'RUNNING'][$outcome];
        $this->tasks[$task] = ['task_id' => $task, 'task_type' => 'install', 'status' => $status, 'company_id' => (int) $l->company_id, 'license_id' => (int) $l->license_id,
            'result' => ['outcome' => $outcome], 'children' => []];
        $inst = $instStatus ?? ['succeeded' => 'ACTIVE', 'partial' => 'PARTIAL', 'failed' => 'ROLLED_BACK', 'running' => 'INSTALLING'][$outcome];
        $this->insts[(int) $l->license_id] = [['installation_id' => '7'.$l->id, 'company_id' => (int) $l->company_id, 'license_id' => (int) $l->license_id, 'status' => $inst]];
        $line = ['task_id' => $task, 'updated_at' => now()];
        $line += $outcome === 'succeeded' ? ['status' => 'DELIVERED', 'installed_at' => now(), 'delivered_at' => now()]
            : ['status' => $outcome === 'running' ? 'INSTALLING' : 'INSTALL_FAILED', 'failed_at' => Clock::ts()];
        DB::table('mkt_order_lines')->where('id', $l->id)->update($line);

        return $task;
    }

    private function apply(string $no, array $extra)
    {
        return $this->postJson('/api/v1/market/after-sales', $extra + ['order_no' => $no, 'kind' => 'INSTALL_FAILED', 'reason' => '装不上'], $this->gw(5));
    }

    private function nothingRefunded(string $no): void
    {
        $this->assertSame(0, DB::table('mka_after_sales')->where('order_no', $no)->count(), '不应该建售后单');
        $this->assertSame(0, DB::table('mkt_refunds')->where('order_no', $no)->count(), '不应该有退款');
        $this->assertFalse(DB::table('mkt_order_lines')->where('order_no', $no)->where('aftersale_open', true)->exists());
        Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), '/refunds'));
    }

    // ---------- 复现漏洞 ----------
    public function test_whole_order_cannot_refund_an_installed_app(): void
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 8000]);
        $no = $this->paid([['sku_id' => $sid]]);
        $this->installed($this->line($no), 'succeeded');
        $this->apply($no, ['whole_order' => true])->assertStatus(409);
        $this->nothingRefunded($no);
    }

    public function test_never_tried_line_is_not_a_failure(): void
    {
        [, $sid] = $this->makeProduct();
        $no = $this->paid([['sku_id' => $sid]]);
        $this->assertSame('TO_INSTALL', $this->line($no)->status);
        $this->apply($no, ['line_nos' => [1]])->assertStatus(409);
        $this->apply($no, ['whole_order' => true])->assertStatus(409);
        $this->nothingRefunded($no);
    }

    public function test_mixed_order_names_the_installed_line_and_failed_line_alone_is_ok(): void
    {
        [, $a] = $this->makeProduct([], ['list_price_cents' => 3000]);
        [, $b] = $this->makeProduct([], ['list_price_cents' => 5000]);
        $no = $this->paid([['sku_id' => $a], ['sku_id' => $b]]);
        $this->installed($this->line($no, 1), 'succeeded');
        $this->installed($this->line($no, 2), 'failed');
        $this->apply($no, ['whole_order' => true])->assertStatus(409)->assertJsonPath('data.eligible_lines', [2]);
        $this->nothingRefunded($no);
        $this->apply($no, ['line_nos' => [2]])->assertOk()->assertJsonPath('data.status', 'REFUND_REVIEW')->assertJsonPath('data.request_cents', 5000);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), '/refunds') && $r['lines'] === [['line_no' => 2, 'amount_cents' => 5000]]);
    }

    /** 本地状态说失败，installer 说装好了（事件丢了）：以 installer 为准 */
    public function test_installer_record_wins_over_local_status(): void
    {
        [, $sid] = $this->makeProduct();
        $no = $this->paid([['sku_id' => $sid]]);
        $task = $this->installed($this->line($no), 'failed');
        $this->tasks[$task]['status'] = 'SUCCEEDED';
        $this->tasks[$task]['result'] = ['outcome' => 'succeeded'];
        $this->apply($no, ['line_nos' => [1]])->assertStatus(409);
        $this->nothingRefunded($no);
        // 任务说失败，但同一授权有一个在用的实例
        $this->tasks[$task]['status'] = 'FAILED';
        $this->insts[(int) $this->line($no)->license_id][0]['status'] = 'ACTIVE';
        $this->apply($no, ['line_nos' => [1]])->assertStatus(409);
        $this->nothingRefunded($no);
        // 更早有一个装成功的任务，后来卸了重装失败
        $this->insts[(int) $this->line($no)->license_id][0]['status'] = 'ROLLED_BACK';
        $this->tasks['8001'] = ['task_id' => '8001', 'task_type' => 'install', 'status' => 'SUCCEEDED', 'company_id' => 5, 'license_id' => (int) $this->line($no)->license_id, 'result' => ['outcome' => 'succeeded'], 'children' => []];
        $this->apply($no, ['line_nos' => [1]])->assertStatus(409);
        $this->nothingRefunded($no);
    }

    /** 装成功过，之后卸载重装失败：订单日志里有「已交付」，不能退 */
    public function test_success_before_uninstall_still_counts(): void
    {
        [, $sid] = $this->makeProduct();
        $no = $this->paid([['sku_id' => $sid]]);
        $l = $this->line($no);
        $this->installed($l, 'failed');
        DB::table('mkt_order_logs')->insert(['order_no' => $no, 'line_no' => 1, 'from' => 'INSTALLING', 'to' => 'DELIVERED', 'reason' => '安装成功', 'created_at' => now()]);
        $this->apply($no, ['line_nos' => [1]])->assertStatus(409);
        $this->nothingRefunded($no);
    }

    /** @return array<string, array{string}> */
    public static function brokenModes(): array
    {
        return ['连不上' => ['down'], '报错' => ['500'], '格式不对' => ['html'], '空结果' => ['empty']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('brokenModes')]
    public function test_unverifiable_is_refused_and_points_to_support(string $mode): void
    {
        [, $sid] = $this->makeProduct();
        $no = $this->paid([['sku_id' => $sid]]);
        $this->installed($this->line($no), 'failed');
        $this->broken = $mode;
        $m = $this->apply($no, ['line_nos' => [1]])->assertStatus(409)->assertJsonPath('code', 'INSTALL_UNVERIFIED')->json('message');
        $this->assertStringContainsString('联系平台客服', $m);
        $this->assertStringContainsString('过几分钟再试', $m);
        $this->nothingRefunded($no);
        $this->broken = null; // 恢复后马上就能再申请，没有等待时间
        $this->apply($no, ['line_nos' => [1]])->assertOk()->assertJsonPath('data.status', 'REFUND_REVIEW');
    }

    /** 一直查不清的：平台两个人走「先行赔付」能退，不被核对挡住 */
    public function test_platform_compensation_works_when_unverifiable(): void
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 6000]);
        $no = $this->paid([['sku_id' => $sid]]);
        $this->installed($this->line($no), 'failed');
        $this->broken = 'down';
        $this->apply($no, ['line_nos' => [1]])->assertStatus(409)->assertJsonPath('code', 'INSTALL_UNVERIFIED');
        $id = DB::table('mka_compensations')->insertGetId(['comp_no' => 'MCTEST1', 'order_no' => $no, 'company_id' => 5, 'owner_partner_id' => (int) $this->line($no)->owner_partner_id, 'amount_cents' => 6000,
            'reason' => '安装失败，记录查不到', 'status' => 'PENDING_REVIEW', 'recovery' => json_encode(['lines' => [['line_no' => 1, 'amount_cents' => 6000]]]), 'created_by' => 900, 'created_at' => now(), 'updated_at' => now()]);
        app(\App\Modules\AfterSale\Services\Compensations::class)->execute($id, 901);
        $r = DB::table('mkt_refunds')->where('order_no', $no)->first();
        $this->assertSame(['COMPENSATION', 6000, 'PENDING', 'CLEANING'], [$r->source, (int) $r->amount_cents, $r->status, $r->phase], '安装服务不通：先记着，不退钱');
        $this->broken = null;
        $this->artisan('market:refund-prep')->assertExitCode(0);
        $this->artisan('market:refund-prep')->assertExitCode(0);
        $this->assertSame(['SUCCESS', 'CLEAN'], array_values((array) DB::table('mkt_refunds')->where('order_no', $no)->first(['status', 'phase'])));
    }

    public function test_missing_task_unknown_status_and_foreign_record_are_refused(): void
    {
        [, $sid] = $this->makeProduct();
        $no = $this->paid([['sku_id' => $sid]]);
        $l = $this->line($no);
        $task = $this->installed($l, 'failed');
        $good = $this->tasks[$task];
        unset($this->tasks[$task]);
        $this->apply($no, ['line_nos' => [1]])->assertStatus(409)->assertJsonPath('code', 'INSTALL_UNVERIFIED');
        foreach ([['status' => 'SOMETHING_NEW'], ['company_id' => 6], ['license_id' => 99999], ['status' => 'SUCCEEDED', 'result' => []]] as $bad) {
            $this->tasks[$task] = $bad + $good;
            $this->apply($no, ['line_nos' => [1]])->assertStatus(409)->assertJsonPath('code', 'INSTALL_UNVERIFIED');
        }
        $this->tasks[$task] = $good;
        $lid = (int) $this->line($no)->license_id;
        foreach ([['status' => 'WHAT'], ['company_id' => 6], ['license_id' => 1234567]] as $bad) {
            $ok = $this->insts[$lid];
            $this->insts[$lid] = [$bad + $ok[0]];
            $this->apply($no, ['line_nos' => [1]])->assertStatus(409)->assertJsonPath('code', 'INSTALL_UNVERIFIED');
            $this->insts[$lid] = $ok;
        }
        $this->nothingRefunded($no);
    }

    public function test_running_install_is_refused(): void
    {
        [, $sid] = $this->makeProduct();
        $no = $this->paid([['sku_id' => $sid]]);
        $this->installed($this->line($no), 'running');
        $this->apply($no, ['line_nos' => [1]])->assertStatus(409);
        $this->apply($no, ['whole_order' => true])->assertStatus(409);
        $this->nothingRefunded($no);
    }

    /** 只装上一部分 = 没装成功，可以退 */
    public function test_partial_install_counts_as_failed(): void
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 8000]);
        $no = $this->paid([['sku_id' => $sid]]);
        $this->installed($this->line($no), 'partial');
        $this->apply($no, ['line_nos' => [1]])->assertOk()->assertJsonPath('data.status', 'REFUND_REVIEW');
    }

    /** 付款后没开通成功（没有安装任务）：平台责任，可以退 */
    public function test_open_failure_is_accepted(): void
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 8000]);
        $no = $this->paid([['sku_id' => $sid]]);
        DB::table('mkt_order_lines')->where('order_no', $no)->update(['status' => 'INSTALL_FAILED', 'license_id' => null, 'task_id' => null, 'failed_at' => Clock::ts()]);
        $this->apply($no, ['line_nos' => [1]])->assertStatus(409)->assertJsonPath('code', 'INSTALL_UNVERIFIED'); // 没有开通失败的日志：不能只看状态
        DB::table('mkt_order_logs')->insert(['order_no' => $no, 'line_no' => 1, 'from' => 'PENDING', 'to' => 'INSTALL_FAILED', 'reason' => '开通失败：x', 'created_at' => now()]);
        $this->apply($no, ['line_nos' => [1]])->assertOk();
    }

    /** 组合：一次任务装几个，按每个子项自己的结果判断；依赖失败项、自己没装过的一起退 */
    public function test_bundle_children_are_checked_one_by_one(): void
    {
        [$a, $sa] = $this->makeProduct([], ['list_price_cents' => 30000]);
        [$b, $sb] = $this->makeProduct([], ['list_price_cents' => 20000]);
        [$bid, $bsku] = $this->makeProduct(['product_type' => 'BUNDLE', 'bundle_kind' => 'SAME_OWNER'], ['list_price_cents' => 48000], false);
        foreach ([[$a, $sa], [$b, $sb]] as $i => [$p, $s]) {
            DB::table('mkt_bundle_items')->insert(['bundle_product_id' => $bid, 'child_product_id' => $p, 'child_sku_id' => $s, 'sort' => $i, 'created_at' => now(), 'updated_at' => now()]);
        }
        $no = $this->paid([['sku_id' => $bsku]]);
        $la = DB::table('mkt_order_lines')->where('order_no', $no)->where('product_id', $a)->first();
        $lb = DB::table('mkt_order_lines')->where('order_no', $no)->where('product_id', $b)->first();
        $parent = (int) DB::table('lic_licenses')->where('id', $la->license_id)->value('parent_license_id');
        $this->assertGreaterThan(0, $parent);
        $this->tasks['7001'] = ['task_id' => '7001', 'task_type' => 'bundle_install', 'status' => 'SUCCEEDED', 'company_id' => 5, 'license_id' => $parent, 'result' => ['outcome' => 'partial'],
            'children' => [['license_id' => (int) $la->license_id, 'status' => 'succeeded', 'installation_id' => '71'], ['license_id' => (int) $lb->license_id, 'status' => 'failed']]];
        DB::table('mkt_order_lines')->whereIn('id', [$la->id, $lb->id])->update(['task_id' => '7001', 'status' => 'INSTALL_FAILED', 'failed_at' => Clock::ts()]); // 事件丢了：两行都停在失败
        $this->apply($no, ['whole_order' => true])->assertStatus(409)->assertJsonPath('data.eligible_lines', [(int) $lb->line_no]);
        $this->nothingRefunded($no);
        $this->apply($no, ['line_nos' => [(int) $lb->line_no]])->assertOk();
    }

    public function test_dependent_line_goes_with_its_failed_dependency_only(): void
    {
        [, $a] = $this->makeProduct([], ['list_price_cents' => 3000]);
        [, $b] = $this->makeProduct([], ['list_price_cents' => 5000]);
        $no = $this->paid([['sku_id' => $a], ['sku_id' => $b]]);
        DB::table('mkt_order_lines')->where('order_no', $no)->where('line_no', 2)->update(['depends_on_line_no' => 1, 'status' => 'BLOCKED']);
        $this->apply($no, ['line_nos' => [2]])->assertStatus(409); // 前一项还没失败
        $this->installed($this->line($no, 1), 'failed');
        $this->apply($no, ['whole_order' => true])->assertOk()->assertJsonPath('data.request_cents', 8000);
    }

    /** 核对和落库之间行变了（又开始装了）：不受理 */
    public function test_line_changed_during_check_is_refused(): void
    {
        [, $sid] = $this->makeProduct();
        $no = $this->paid([['sku_id' => $sid]]);
        $this->installed($this->line($no), 'failed');
        $this->onAsk = fn () => DB::table('mkt_order_lines')->where('order_no', $no)->where('status', 'INSTALL_FAILED')->update(['status' => 'INSTALLING', 'cas' => DB::raw('cas + 1')]);
        $this->apply($no, ['line_nos' => [1]])->assertStatus(409);
        $this->nothingRefunded($no);
    }

    // ---------- 自动退款 ----------
    public function test_auto_refund_verifies_first(): void
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 6000]);
        $no = $this->paid([['sku_id' => $sid]]);
        $task = $this->installed($this->line($no), 'failed');
        $old = Clock::now()->subHours(49)->format('Y-m-d H:i:s');
        DB::table('mkt_order_lines')->where('order_no', $no)->update(['failed_at' => $old, 'updated_at' => $old, 'next_retry_at' => null]);
        $this->broken = 'down';
        $this->artisan('market:trade-sweep')->assertExitCode(0);
        $this->assertSame(0, DB::table('mkt_refunds')->where('order_no', $no)->count(), '查不到就不自动退');
        $this->assertTrue(DB::table('mkt_notifications')->where('event', 'market.refund.auto_unverified')->exists());
        $n = $this->asked;
        $this->artisan('market:trade-sweep')->assertExitCode(0);
        $this->assertSame($n, $this->asked, '10 分钟内不重复问');
        $this->broken = null;
        $this->travelTo(Clock::now()->addMinutes(11));
        $this->artisan('market:trade-sweep')->assertExitCode(0);
        $this->travelBack();
        $this->assertSame('SUBMITTED', DB::table('mkt_refunds')->where('order_no', $no)->value('status'));
        $this->assertSame('INSTALL_FAILED', $this->line($no)->status, '平台没批之前不动');
    }

    public function test_auto_refund_skips_when_really_installed(): void
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 6000]);
        $no = $this->paid([['sku_id' => $sid]]);
        $task = $this->installed($this->line($no), 'failed');
        $this->tasks[$task]['status'] = 'SUCCEEDED';
        $this->tasks[$task]['result'] = ['outcome' => 'succeeded'];
        $old = Clock::now()->subHours(49)->format('Y-m-d H:i:s');
        DB::table('mkt_order_lines')->where('order_no', $no)->update(['failed_at' => $old, 'updated_at' => $old, 'next_retry_at' => null]);
        $this->artisan('market:trade-sweep')->assertExitCode(0);
        $this->assertSame(0, DB::table('mkt_refunds')->where('order_no', $no)->count());
    }

    // ---------- billing 批准时、打款前来问 ----------
    private function verify(string $key, int $amount, string $token = 'test-billing-callback-token')
    {
        return $this->postJson('/api/v1/internal/market/refunds/verify', ['refund_key' => $key, 'amount_cents' => $amount], ['X-Market-Internal-Token' => $token]);
    }

    public function test_verify_endpoint_rechecks_at_approval(): void
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 8000]);
        $no = $this->paid([['sku_id' => $sid]]);
        $task = $this->installed($this->line($no), 'failed');
        $this->apply($no, ['line_nos' => [1]])->assertOk();
        $key = (string) DB::table('mkt_refunds')->where('order_no', $no)->value('refund_key');
        $this->verify($key, 8000)->assertOk()->assertJsonPath('data.ok', true)->assertJsonPath('data.refund_key', $key)->assertJsonPath('data.amount_cents', 8000);
        $this->verify($key, 7999)->assertStatus(409);
        $this->verify('nope', 8000)->assertStatus(404);
        $this->verify($key, 8000, 'test-internal-token')->assertStatus(403);
        $this->verify($key, 8000, '')->assertStatus(403);
        // 提交之后装好了
        $this->tasks[$task]['status'] = 'SUCCEEDED';
        $this->tasks[$task]['result'] = ['outcome' => 'succeeded'];
        $this->tasks[$task]['status'] = 'RUNNING';
        $this->verify($key, 8000)->assertStatus(409);
        $this->broken = 'down';
        $this->verify($key, 8000)->assertStatus(409)->assertJsonPath('code', 'INSTALL_UNVERIFIED');
        $this->broken = null;
        $this->tasks[$task]['status'] = 'SUCCEEDED';
        $this->verify($key, 8000)->assertStatus(409)->assertJsonPath('code', 'INSTALL_SUCCEEDED');
        $this->broken = 'down'; // 查到过一次成功就记住了，之后查不到也不能退
        $this->verify($key, 8000)->assertStatus(409)->assertJsonPath('code', 'INSTALL_SUCCEEDED');
    }

    public function test_verify_endpoint_passes_other_kinds_of_refund(): void
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 8000]);
        $no = $this->paid([['sku_id' => $sid]]);
        $this->installed($this->line($no), 'succeeded');
        DB::table('mkt_refunds')->insert(['refund_key' => 'svc:1:x', 'order_no' => $no, 'company_id' => 5, 'source' => 'SERVICE', 'lines' => json_encode([['line_no' => 1, 'amount_cents' => 100, 'uninstall' => false]]),
            'amount_cents' => 100, 'reason' => 'x', 'responsible' => 'PARTNER', 'status' => 'SUBMITTED', 'operator_id' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->broken = 'down'; // 和安装无关的退款不受 installer 影响
        $this->verify('svc:1:x', 100)->assertOk()->assertJsonPath('data.checked', false);
    }
}
