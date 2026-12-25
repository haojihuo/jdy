<?php

namespace Tests\Feature;

use App\Scoring\Rescorer;
use App\Scoring\RuleRepository;
use App\Snapshot\Collector;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeSources;
use Tests\TestCase;

/** 沙箱不进平台统计：在用的不参与分位，已拆的不再采集、不再记每日统计；旧行不删；真客户一分不差。 */
class SandboxStatsTest extends TestCase
{
    private function sources(bool $sandbox, string $status = 'active', bool $flag = true): FakeSources
    {
        $f = FakeSources::standard();
        if ($sandbox) {
            $this->addSandbox($f, $status, $flag);
        }

        return $f->install();
    }

    /** 假数据源只能装一次，后加的企业直接加在同一份上 */
    private function addSandbox(FakeSources $f, string $status = 'active', bool $flag = true): void
    {
        $f->companies[21] = ['id' => 21, 'name' => '沙箱', 'status' => $status, 'is_sandbox' => $flag] + $f->companies[12];
        $f->stats['billing'][21] = ['edition_code' => 'SANDBOX', 'is_sandbox' => true] + $f->stats['billing'][12];
        $f->stats['forms'][21] = ['records_30d' => 99999] + $f->stats['forms'][12];
    }

    /** @return array<int, array<string, mixed>> */
    private function real(): array
    {
        return DB::table('cs_customer_snapshot')->whereIn('company_id', [1, 12, 13, 14])->orderBy('company_id')
            ->get(['company_id', 'health_score', 'health_color', 'activity_score', 'risk', 'potential', 'score_parts'])->map(fn ($r) => (array) $r)->all();
    }

    public function test_active_sandbox_does_not_move_real_scores(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(3));
        $f = $this->sources(false);
        $this->artisan('custops:snapshot')->assertSuccessful();
        $base = $this->real();
        $this->addSandbox($f);
        $this->artisan('custops:snapshot')->assertSuccessful();
        $this->assertSame('sandbox', DB::table('cs_customer_snapshot')->where('company_id', 21)->value('hidden_kind'), '在用的沙箱照旧采集');
        $this->assertSame($base, $this->real());
    }

    public function test_destroyed_sandbox_stops_growing_and_keeps_old_rows(): void
    {
        $f = $this->sources(true);
        $this->artisan('custops:snapshot')->assertSuccessful();
        $daily = DB::table('cs_metric_daily')->where('company_id', 21)->count();
        $health = DB::table('cs_health_daily')->where('company_id', 21)->count();
        $this->assertGreaterThan(0, $daily);

        $f->companies[21]['status'] = 'cancelled';
        $this->travel(1)->days();
        $this->artisan('custops:snapshot')->assertSuccessful();
        $this->assertSame('cancelled', DB::table('cs_customer_snapshot')->where('company_id', 21)->value('company_status'));

        $f->down['company'] = 'refused';   // 名单取不到，按旧快照走也不能带上它
        $this->travel(1)->days();
        $this->artisan('custops:snapshot')->assertSuccessful();
        unset($f->down['company']);

        $row = app(Collector::class)->refreshOne(21);   // 详情页「刷新」
        $this->assertSame('cancelled', $row['company_status'] ?? null);

        $active = app(RuleRepository::class)->active();
        app(Rescorer::class)->apply($active['config'], (int) $active['version']);   // 改规则后重算

        $this->assertSame($daily, DB::table('cs_metric_daily')->where('company_id', 21)->count());
        $this->assertSame($health, DB::table('cs_health_daily')->where('company_id', 21)->count());
        $this->assertSame(1, DB::table('cs_customer_snapshot')->where('company_id', 21)->count(), '旧行不删');
        $this->assertSame(21, DB::table('cs_metric_daily')->where('company_id', 12)->count(), '真客户三天照记');
    }

    public function test_cancelled_real_company_is_still_collected(): void
    {
        $f = $this->sources(false);
        $f->companies[13]['status'] = 'cancelled';
        $f->companies[13]['is_sandbox'] = false;
        $this->artisan('custops:snapshot')->assertSuccessful();
        $this->assertSame(7, DB::table('cs_metric_daily')->where('company_id', 13)->count());
        $this->assertNull(DB::table('cs_customer_snapshot')->where('company_id', 13)->value('hidden_kind'));
    }

    public function test_rescore_ignores_sandbox_in_population(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(3));
        $f = $this->sources(false);
        $this->artisan('custops:snapshot')->assertSuccessful();
        $base = $this->real();
        $this->addSandbox($f);
        $this->artisan('custops:snapshot')->assertSuccessful();
        $active = app(RuleRepository::class)->active();
        app(Rescorer::class)->apply($active['config'], (int) $active['version']);
        $this->assertSame('sandbox', DB::table('cs_customer_snapshot')->where('company_id', 21)->value('hidden_kind'));
        $this->assertSame($base, $this->real());
    }

    public function test_sandbox_never_registered_in_billing_is_recognised(): void
    {
        $f = $this->sources(true);
        $f->stats['billing'][21] = $f->stats['billing'][13];   // 计费里是自动开的免费版
        $this->artisan('custops:snapshot')->assertSuccessful();
        $this->assertSame('sandbox', DB::table('cs_customer_snapshot')->where('company_id', 21)->value('hidden_kind'));

        // 以前被当成真客户存下的旧行，拆掉以后改回沙箱，不再出现在客户列表里
        DB::table('cs_customer_snapshot')->where('company_id', 21)->update(['hidden_kind' => null]);
        $f->companies[21]['status'] = 'cancelled';
        $n = DB::table('cs_metric_daily')->where('company_id', 21)->count();
        $this->travel(1)->days();
        $this->artisan('custops:snapshot')->assertSuccessful();
        $r = DB::table('cs_customer_snapshot')->where('company_id', 21)->first();
        $this->assertSame(['sandbox', 'cancelled'], [$r->hidden_kind, $r->company_status]);
        $this->assertSame($n, DB::table('cs_metric_daily')->where('company_id', 21)->count());
        $this->assertNull(DB::table('cs_customer_snapshot')->where('company_id', 12)->value('hidden_kind'));
    }
}
