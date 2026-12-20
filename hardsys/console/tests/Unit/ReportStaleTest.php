<?php

namespace Tests\Unit;

use App\Models\HsPmSession;
use App\Models\HsResearchCard;
use App\Models\HsResearchReport;
use App\Pm\Research\ReportWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportStaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_is_stale_when_done_cards_not_covered(): void
    {
        $w = app(ReportWriter::class);
        $s = HsPmSession::query()->create(['system_id' => 1, 'company_id' => 1, 'status' => 'idle', 'phase' => 'requirements', 'brief' => 'x', 'stats' => [], 'budget' => [], 'started_at' => now()]);
        $this->assertTrue($w->isStale($s), '没有报告 → 过期');

        $c1 = HsResearchCard::query()->create(['session_id' => $s->id, 'term' => 'GB/T 33000', 'kind' => 'standard', 'status' => 'done', 'findings' => [['claim' => 'a']]]);
        HsResearchReport::query()->create(['session_id' => $s->id, 'version' => 1, 'markdown' => 'x', 'data' => ['card_ids' => [$c1->id]]]);
        $this->assertFalse($w->isStale($s), '报告覆盖了全部已完成卡 → 不过期');

        HsResearchCard::query()->create(['session_id' => $s->id, 'term' => '简道云', 'kind' => 'competitor', 'status' => 'pending']);
        $this->assertFalse($w->isStale($s), 'pending 卡不算');

        $c3 = HsResearchCard::query()->create(['session_id' => $s->id, 'term' => '赛为安全', 'kind' => 'competitor', 'status' => 'unverified', 'findings' => [['claim' => 'b']]]);
        $this->assertTrue($w->isStale($s), '补研出新结论 → 过期');

        HsResearchReport::query()->create(['session_id' => $s->id, 'version' => 2, 'markdown' => 'y', 'data' => ['card_ids' => [$c1->id, $c3->id]]]);
        $this->assertFalse($w->isStale($s));
    }

    public function test_legacy_report_without_card_ids_is_stale(): void
    {
        $w = app(ReportWriter::class);
        $s = HsPmSession::query()->create(['system_id' => 1, 'company_id' => 1, 'status' => 'idle', 'phase' => 'requirements', 'brief' => 'x', 'stats' => [], 'budget' => [], 'started_at' => now()]);
        HsResearchCard::query()->create(['session_id' => $s->id, 'term' => 'GB/T 33000', 'kind' => 'standard', 'status' => 'done', 'findings' => [['claim' => 'a']]]);
        HsResearchReport::query()->create(['session_id' => $s->id, 'version' => 1, 'markdown' => 'x', 'data' => ['standards' => []]]);
        $this->assertTrue($w->isStale($s));
    }
}
