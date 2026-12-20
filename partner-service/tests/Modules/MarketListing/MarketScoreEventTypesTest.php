<?php

namespace Tests\Modules\MarketListing;

use Illuminate\Support\Facades\DB;
use Tests\Modules\Score\ScoreTestCase;

/**
 * MKI：partner:market-score-event-types —— 给「老」评分模型补 MARKET_* 事件类型；幂等、不改已有行、不碰归档模型、dry-run 不写库。
 */
class MarketScoreEventTypesTest extends ScoreTestCase
{
    public function test_backfills_market_types_idempotently(): void
    {
        $mid = (int) DB::table('ps_models')->where('status', 'ACTIVE')->value('id');
        $this->assertGreaterThan(0, $mid);
        // 模拟 MB 之前部署的模型：没有 MARKET_ 新类型（保留 MARKET_LISTED 并改过分值，验证不覆盖）
        $drop = array_values(array_filter(DB::table('ps_event_types')->where('model_id', $mid)->pluck('code')->all(), fn ($c) => str_starts_with($c, 'MARKET_') && $c !== 'MARKET_LISTED'));
        $this->assertNotSame([], $drop);
        DB::table('ps_event_types')->where('model_id', $mid)->whereIn('code', $drop)->delete();
        DB::table('ps_event_types')->where('model_id', $mid)->where('code', 'MARKET_LISTED')->update(['points' => 7]);
        $archived = DB::table('ps_models')->insertGetId(['role_type_code' => 'ZZ', 'version' => 9, 'status' => 'ARCHIVED', 'config' => '{}', 'effective_at' => now(),
            'immediate' => true, 'created_at' => now(), 'updated_at' => now()]);
        $before = DB::table('ps_event_types')->where('model_id', $mid)->count();

        $this->artisan('partner:market-score-event-types', ['--dry-run' => true])->assertExitCode(0);
        $this->assertSame($before, DB::table('ps_event_types')->where('model_id', $mid)->count(), 'dry-run 不写库');

        $this->artisan('partner:market-score-event-types')->assertExitCode(0);
        $codes = DB::table('ps_event_types')->where('model_id', $mid)->pluck('code')->all();
        foreach (['MARKET_FORCE_DELISTED', 'MARKET_PLAGIARISM', 'MARKET_QA_TIMEOUT', 'MARKET_PRICE_VIOLATION', 'MARKET_FEATURED'] as $c) {
            $this->assertContains($c, $codes);
        }
        $this->assertSame(7.0, (float) DB::table('ps_event_types')->where('model_id', $mid)->where('code', 'MARKET_LISTED')->value('points'), '已有行不覆盖');
        $this->assertSame(0, DB::table('ps_event_types')->where('model_id', $archived)->count(), '归档模型不动');

        $after = DB::table('ps_event_types')->where('model_id', $mid)->count();
        $this->artisan('partner:market-score-event-types')->assertExitCode(0);
        $this->assertSame($after, DB::table('ps_event_types')->where('model_id', $mid)->count(), '重跑不重复插');
        $this->assertSame(count(array_unique($codes)), count($codes));
    }
}
