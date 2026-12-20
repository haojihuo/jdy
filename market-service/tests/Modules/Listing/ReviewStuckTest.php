<?php

namespace Tests\Modules\Listing;

use App\Modules\Listing\Services\ReviewPipeline;
use Database\Seeders\PricingSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 人审通过后版本停在「已审核」不发布的几种时序（product/fix-handoff/FL-审核后未发布.md）：
 * 结果比建任务的应答先到、建任务应答超时、事件没落库却答了收到、处理中途进程被杀、事件一直没来。
 * 事件一律走真实入口 /internal/market/installer-events（uid 会加 inst: 前缀）。
 */
final class ReviewStuckTest extends TestCase
{
    use MbFakes;

    /** 先于 MbFakes 的假服务：返回 null 就交给它 */
    private ?\Closure $hook = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PricingSeeder::class);
        Http::fake(fn (Request $r) => $this->hook ? ($this->hook)($r) : null);
        $this->fakeUpstreams();
        $this->partner(301, 31);
    }

    /** 走到待人审，返回 [商品, 版本, 审核单, 未签名 sha] */
    private function manual(): array
    {
        $pid = $this->draftProduct(301);
        [$vid, $sha] = $this->buildPackage(301, $pid);
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/submit', [], $this->gw(301))->assertOk();
        $this->deliver('verify.done', $this->lastTask('package_verify')['task_id'], ['passed' => true]);
        $this->deliver('smoke.done', $this->lastTask('smoke_install')['task_id'], ['passed' => true]);
        $rid = (int) DB::table('mkl_reviews')->where('product_id', $pid)->value('id');
        $this->assertSame('MANUAL', $this->review($rid)->status);

        return [$pid, $vid, $rid, $sha];
    }

    private function body(string $kind, string $task, array $data): array
    {
        return ['event_uid' => 'ins:'.$task.':'.$kind, 'type' => $kind, 'task_id' => $task, 'company_id' => 0, 'data' => $data];
    }

    private function deliver(string $kind, string $task, array $data): void
    {
        $this->postJson('/api/v1/internal/market/installer-events', $this->body($kind, $task, $data), $this->internal('installer'))->assertOk();
    }

    private function signed(string $sha): array
    {
        return ['unsigned_sha256' => $sha, 'package_sha256' => hash('sha256', 'signed:'.$sha), 'key_id' => 'k1', 'content_hash' => 'ch-1'];
    }

    private function isCreate(Request $r, string $type): bool
    {
        return $r->method() === 'POST' && str_ends_with($r->url(), '/tasks') && ($r['task_type'] ?? '') === $type;
    }

    private function review(int $id): object
    {
        return DB::table('mkl_reviews')->where('id', $id)->first();
    }

    private function version(int $id): object
    {
        return DB::table('mkt_product_versions')->where('id', $id)->first();
    }

    private function approve(int $rid): void
    {
        $this->postJson('/api/v1/market/admin/reviews/'.$rid.'/approve', [], $this->admin())->assertOk();
    }

    private function sweepLater(): void
    {
        $this->travel(6)->minutes();
        $this->artisan('market:listing-sweep')->assertExitCode(0);
    }

    private function assertReleased(int $pid, int $vid, int $rid, string $sha): void
    {
        $v = $this->version($vid);
        $this->assertSame('RELEASED', $v->review_status);
        $this->assertSame(hash('sha256', 'signed:'.$sha), $v->package_sha256);
        $this->assertSame('RELEASED', $this->review($rid)->status);
        $this->assertNull($this->review($rid)->open_key);
        $this->assertSame('APPROVED', DB::table('mkt_products')->where('id', $pid)->value('status'));
        $this->assertSame(1, DB::table('mkl_review_logs')->where('review_id', $rid)->where('event', 'released')->count());
    }

    /** 签名很快：installer 的结果在「建任务」的应答之前就到了 */
    public function test_sign_result_arriving_before_create_response_still_releases(): void
    {
        [$pid, $vid, $rid, $sha] = $this->manual();
        $this->hook = function (Request $r) use ($sha) {
            if (! $this->isCreate($r, 'package_sign')) {
                return null;
            }
            $this->deliver('sign.done', '9001', $this->signed($sha));

            return Http::response(['code' => 'OK', 'data' => ['task_id' => '9001', 'status' => 'PENDING', 'replayed' => false]], 201);
        };
        $this->approve($rid);
        $this->assertReleased($pid, $vid, $rid, $sha);
    }

    /** 机审结果先到也不能丢 */
    public function test_verify_result_arriving_before_create_response_moves_on(): void
    {
        $pid = $this->draftProduct(301);
        $this->buildPackage(301, $pid);
        $this->hook = function (Request $r) {
            if (! $this->isCreate($r, 'package_verify')) {
                return null;
            }
            $this->deliver('verify.done', '9002', ['passed' => true]);

            return Http::response(['code' => 'OK', 'data' => ['task_id' => '9002', 'status' => 'PENDING']], 201);
        };
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/submit', [], $this->gw(301))->assertOk();
        $this->assertSame('SMOKE_INSTALL', DB::table('mkl_reviews')->where('product_id', $pid)->value('stage'));
    }

    /** 建任务应答超时，其实 installer 已建成并签完：自动用同一个幂等键重发，接上结果发布 */
    public function test_create_timeout_is_resent_and_releases(): void
    {
        [$pid, $vid, $rid, $sha] = $this->manual();
        [$down, $keys] = [true, []];
        $this->hook = function (Request $r) use (&$down, &$keys) {
            if (! $this->isCreate($r, 'package_sign')) {
                return null;
            }
            $keys[] = $r['idempotency_key'];
            if ($down) {
                throw new ConnectionException('timeout');
            }

            return Http::response(['code' => 'OK', 'data' => ['task_id' => '9003', 'status' => 'SUCCEEDED', 'replayed' => true]]);
        };
        $this->approve($rid);
        $this->assertSame('SIGN_FAILED', $this->review($rid)->status);
        $this->deliver('sign.done', '9003', $this->signed($sha)); // 审核单上没有任务号，认不出来
        $this->assertSame('APPROVED', $this->version($vid)->review_status);
        $this->sweepLater(); // 还连不上：继续等下一轮
        $this->assertSame('SIGN_FAILED', $this->review($rid)->status);
        $down = false;
        $this->sweepLater();
        $this->assertReleased($pid, $vid, $rid, $sha);
        $this->assertCount(1, array_unique($keys), '没拿到答复时必须用同一个幂等键重发');
    }

    /** 平台手动「重试签名」接到的是已经签完的旧任务：以前会永远停在签名中，且没有按钮可点 */
    public function test_manual_retry_onto_finished_task_releases(): void
    {
        [$pid, $vid, $rid, $sha] = $this->manual();
        $down = true;
        $this->hook = function (Request $r) use (&$down) {
            if (! $this->isCreate($r, 'package_sign')) {
                return null;
            }
            if ($down) {
                throw new ConnectionException('timeout');
            }

            return Http::response(['code' => 'OK', 'data' => ['task_id' => '9004', 'status' => 'SUCCEEDED', 'replayed' => true]]);
        };
        $this->approve($rid);
        $this->deliver('sign.done', '9004', $this->signed($sha));
        $down = false;
        $this->postJson('/api/v1/market/admin/reviews/'.$rid.'/retry-sign', [], $this->admin())->assertOk();
        $this->assertReleased($pid, $vid, $rid, $sha);
    }

    /** 真的签名失败（不是没连上）不自动重发，留给平台 */
    public function test_real_sign_failure_is_not_resent(): void
    {
        [, $vid, $rid] = $this->manual();
        $this->approve($rid);
        $this->deliver('sign.done', $this->lastTask('package_sign')['task_id'], ['passed' => false, 'status' => 'FAILED', 'error' => 'key missing']);
        $n = count($this->tasks);
        $this->sweepLater();
        $this->assertCount($n, $this->tasks);
        $this->assertSame('SIGN_FAILED', $this->review($rid)->status);
        $this->assertSame('APPROVED', $this->version($vid)->review_status);
    }

    /** 事件写库失败时不能答「收到」，否则 installer 不再重投 */
    public function test_event_not_stored_is_not_acknowledged(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('用 sqlite 触发器模拟写库失败');
        }
        [$pid, $vid, $rid, $sha] = $this->manual();
        $this->approve($rid);
        $body = $this->body('sign.done', $this->lastTask('package_sign')['task_id'], $this->signed($sha));
        DB::statement("CREATE TRIGGER fl_fail BEFORE INSERT ON mkt_events BEGIN SELECT RAISE(ABORT, 'deadlock'); END");
        $this->postJson('/api/v1/internal/market/installer-events', $body, $this->internal('installer'))->assertStatus(503);
        DB::statement('DROP TRIGGER fl_fail');
        $this->postJson('/api/v1/internal/market/installer-events', $body, $this->internal('installer'))->assertOk()->assertJsonPath('data.items.0.accepted', true);
        $this->assertReleased($pid, $vid, $rid, $sha);
        // 真的重复投递照旧：答收到，不重复处理
        $this->postJson('/api/v1/internal/market/installer-events', $body, $this->internal('installer'))->assertOk()->assertJsonPath('data.items.0.accepted', false);
        $this->assertReleased($pid, $vid, $rid, $sha);
    }

    /** 事件已落库，处理前进程被杀 */
    public function test_stored_but_unprocessed_event_is_replayed(): void
    {
        [$pid, $vid, $rid, $sha] = $this->manual();
        $this->approve($rid);
        $b = $this->body('sign.done', $this->lastTask('package_sign')['task_id'], $this->signed($sha));
        DB::table('mkt_events')->insert(['event_uid' => 'inst:'.$b['event_uid'], 'type' => 'installer.sign.done', 'source' => 'installer-service', 'payload' => json_encode($b),
            'status' => 'DONE', 'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->sweepLater();
        $this->assertReleased($pid, $vid, $rid, $sha);
        $this->sweepLater();
        $this->assertReleased($pid, $vid, $rid, $sha);
    }

    /** 事件一直没来：直接问 installer。没签完继续等；包对不上不发布；签完了发布 */
    public function test_missing_event_is_polled_and_mismatched_package_never_released(): void
    {
        [$pid, $vid, $rid, $sha] = $this->manual();
        $this->approve($rid);
        $task = ['status' => 'RUNNING', 'result' => []];
        $this->hook = function (Request $r) use (&$task) {
            return $r->method() === 'GET' && str_contains($r->url(), '/tasks/') ? Http::response(['code' => 'OK', 'data' => $task]) : null;
        };
        $this->sweepLater();
        $this->assertSame('SIGNING', $this->review($rid)->status);

        $task = ['status' => 'SUCCEEDED', 'result' => $this->signed(str_repeat('e', 64))];
        $this->sweepLater();
        $this->assertSame('SIGN_FAILED', $this->review($rid)->status);
        $this->assertSame('APPROVED', $this->version($vid)->review_status);

        $this->postJson('/api/v1/market/admin/reviews/'.$rid.'/retry-sign', [], $this->admin())->assertOk();
        $task = ['status' => 'SUCCEEDED', 'result' => ['outcome' => 'succeeded'] + $this->signed($sha)];
        app(ReviewPipeline::class)->reconcile(); // 刚动过的单子不碰
        $this->assertSame('SIGNING', $this->review($rid)->status);
        $this->sweepLater();
        $this->assertReleased($pid, $vid, $rid, $sha);
    }

    /** 还没人审通过的单子，补做不会放行 */
    public function test_reconcile_never_skips_manual_review(): void
    {
        [, $vid, $rid] = $this->manual();
        $this->sweepLater();
        $this->assertSame('MANUAL', $this->review($rid)->status);
        $this->assertSame('MANUAL_REVIEW', $this->version($vid)->review_status);
    }
}
