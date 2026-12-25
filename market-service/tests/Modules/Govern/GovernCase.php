<?php

namespace Tests\Modules\Govern;

use App\Modules\Core\Services\PlatformStaff;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Jdy2\OpsClient\SameStaff;
use Tests\Modules\Listing\MbFakes;
use Tests\TestCase;

/** 平台员工 900（发起）、901（批准）、902（第三人）；伙伴企业 70 = 主体 7，企业 80 = 主体 8 */
abstract class GovernCase extends TestCase
{
    use MbFakes;

    protected const A = '/api/v1/market/admin/';

    protected const P = '/api/v1/market/partner/';

    protected FakeStaff $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PlatformStaff::class, $this->staff = new FakeStaff);
        $this->fakeUpstreams();
        $this->partner(70, 7);
        $this->partner(80, 8);
        SameStaff::useMap([]);
    }

    protected function tearDown(): void
    {
        SameStaff::useMap(null);
        Carbon::setTestNow();
        \Carbon\CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** 伙伴 7 的在售商品 */
    protected function goods(array $p = [], array $sku = []): int
    {
        return $this->makeProduct($p + ['owner_partner_id' => 7, 'owner_company_id' => 70, 'title' => 'MKTMGR-商品', 'first_listed_at' => now()], $sku)[0];
    }

    protected function ask(int $pid, string $action, array $x = [], int $uid = 900): TestResponse
    {
        return $this->postJson(self::A.'product-requests', $x + ['product_id' => $pid, 'action' => $action, 'reason_code' => 'INFRINGE', 'reason' => '抄袭了别人的产品', 'level' => 'GENERAL'], $this->admin($uid));
    }

    protected function open(int $pid, string $action, array $x = []): int
    {
        return (int) $this->ask($pid, $action, $x)->assertOk()->json('data.review_id');
    }

    protected function ok(int $rid, int $uid = 901, array $x = []): TestResponse
    {
        return $this->postJson(self::A."product-requests/{$rid}/approve", $x, $this->admin($uid));
    }

    /** 发起 + 批准，要求执行成功 */
    protected function done(int $pid, string $action, array $x = []): int
    {
        $rid = $this->open($pid, $action, $x);
        $this->ok($rid)->assertOk()->assertJsonPath('data.status', 'EXECUTED');

        return $rid;
    }

    protected function st(int $pid): string
    {
        return (string) DB::table('mkt_products')->where('id', $pid)->value('status');
    }

    protected function row(string $table, int $id): object
    {
        return DB::table($table)->where('id', $id)->first();
    }

    protected function hold(int $pid, string $kind): ?object
    {
        return DB::table('mkt_product_holds')->where('product_id', $pid)->where('kind', $kind)->orderByDesc('id')->first();
    }

    protected function at(string $offset): void
    {
        $t = \Carbon\CarbonImmutable::now()->modify($offset);
        Carbon::setTestNow($t);
        \Carbon\CarbonImmutable::setTestNow($t);
    }

    protected function sweep(bool $delete = false): array
    {
        return app(\App\Modules\Govern\Services\GovernSweep::class)->run($delete);
    }

    protected function notes(string $event, ?int $company = null): int
    {
        return DB::table('mkt_notifications')->where('event', $event)->when($company !== null, fn ($q) => $q->where('company_id', $company))->count();
    }
}
