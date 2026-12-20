<?php

namespace Tests\Feature;

use Tests\Feature\SiteAiKit\SiteAiTesting;
use Tests\TestCase;

/** FD8 E09 P2-1：起稿中刷新 / 离开后，能取回本企业最近一次起稿（已扣点的方案不丢） */
class SiteFd8AiDraftResumeTest extends TestCase
{
    use SiteAiTesting;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siteAiSetUp();
    }

    public function test_latest_draft_is_resumable_and_company_scoped(): void
    {
        $this->fakeAi([$this->validModelOutput()]);
        $this->getJson('/api/v1/website/ai/drafts/latest', $this->aiHeaders(101))->assertStatus(404)->assertJsonPath('code', 'SITE_AI_DRAFT_NOT_FOUND');
        $id = $this->postJson('/api/v1/website/ai/drafts', $this->wizardInput(), $this->aiHeaders(101))->assertOk()->json('data.id');
        $r = $this->getJson('/api/v1/website/ai/drafts/latest', $this->aiHeaders(101))->assertOk();
        $this->assertSame($id, $r->json('data.id'));
        $this->assertSame('done', $r->json('data.status'));
        $this->assertCount(3, $r->json('data.plans'));
        $this->assertNull($r->json('data.company_id'));
        $this->getJson('/api/v1/website/ai/drafts/latest', $this->aiHeaders(202))->assertStatus(404);
    }
}
