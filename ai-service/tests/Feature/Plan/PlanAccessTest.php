<?php

namespace Tests\Feature\Plan;

use App\Models\AiAclGrant;
use App\Models\AiGenBlueprint;
use App\Models\AiGenMessage;
use App\Models\AiGenPlan;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * 契约 43 · 10 越权清单：S1–S13、S17–S19（S8 由 CubeBuild/S11Test 遍历所有 sessions/* 路由覆盖，含本块新路由；
 * S14–S16 属 C 块）。跨公司 / 跨会话 / 不存在一律 404，无 AI 角色和 viewer 写操作 403。
 */
class PlanAccessTest extends TestCase
{
    use PlanWorld;
    use RefreshDatabase;

    /** @var array<int, string> user_id => permission_level */
    private array $levels = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPlanWorld();
    }

    private function aclOn(): void
    {
        config(['atomic.acl_enabled' => true, 'atomic.company_url' => 'http://company.stub', 'atomic.internal_token' => 'test-internal-token']);
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            if (str_contains($url, '/internal/admin-perm/effective')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

                return Http::response(['permission_level' => $this->levels[(int) ($q['user_id'] ?? 0)] ?? 'employee'], 200);
            }
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['status' => 'active', 'is_platform' => false], 200);
            }

            return Http::response([], 404);
        });
    }

    /** 库里这些表的快照：被拒的请求不能改任何东西 */
    private function rows(): string
    {
        return json_encode([
            AiGenSession::query()->orderBy('id')->get(['id', 'prefs_json', 'edit_mode', 'phase'])->toArray(),
            AiGenProposal::query()->orderBy('id')->get(['id', 'status', 'version'])->toArray(),
            AiGenPlan::query()->orderBy('id')->get(['id', 'status', 'resolutions_json', 'company_id'])->toArray(),
            AiGenBlueprint::query()->count(),
            AiGenMessage::query()->count(),
            DB::table('ai_usage_ledger')->count(),
        ]);
    }

    /** S1 */
    public function test_s1_other_company_session_is_not_found(): void
    {
        $s = $this->readySession(8, 80);
        $p = $this->proposalDroppingRemark($s);

        foreach (['preview', 'impact'] as $what) {
            $this->getJson($this->base($s->id, $p->id).'/'.$what, $this->headers(7, 42))
                ->assertStatus(404)->assertJsonPath('code', 'SESSION_NOT_FOUND');
        }
    }

    /** S2 / S3：自己的会话 + 别的企业 / 别的会话的方案；不存在的方案 */
    public function test_s2_s3_proposal_of_another_company_or_session_is_not_found(): void
    {
        $mine = $this->readySession();
        $other = $this->readySession();
        $foreign = $this->readySession(8, 80);
        $pOther = $this->proposalDroppingRemark($other);
        $pForeign = $this->proposalDroppingRemark($foreign);

        foreach ([$pOther->id, $pForeign->id, 999999] as $id) {
            foreach (['preview', 'impact'] as $what) {
                $this->getJson($this->base($mine->id, $id).'/'.$what, $this->headers())
                    ->assertStatus(404)->assertJsonPath('code', 'PLAN_NOT_FOUND');
            }
            foreach (['accept' => [], 'reject' => [], 'refine' => ['text' => '再改改'], 'resolve' => ['item_id' => 'inv_e_000000', 'choice' => 'drop']] as $action => $body) {
                $this->postJson($this->base($mine->id, $id).'/'.$action, $body, $this->headers())
                    ->assertStatus(404)->assertJsonPath('code', 'PLAN_NOT_FOUND');
            }
        }
        $this->assertSame(0, AiGenPlan::query()->count());
    }

    /** S4：计划行的 company_id 被改成别的企业 → 按正常 URL 也是 404，不另建一份 */
    public function test_s4_tampered_plan_row_is_not_found(): void
    {
        $s = $this->readySession();
        $p = $this->proposalDroppingRemark($s);
        $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk();
        AiGenPlan::query()->update(['company_id' => 8]);

        $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())
            ->assertStatus(404)->assertJsonPath('code', 'PLAN_NOT_FOUND');
        $this->assertSame(1, AiGenPlan::query()->count());
    }

    /** S5：跨公司的写操作 404，对方会话、蓝图、计划、消息、扣费流水都没变 */
    public function test_s5_cross_company_writes_change_nothing(): void
    {
        $s = $this->readySession(8, 80);
        $p = $this->proposalDroppingRemark($s);
        $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers(8, 80))->assertOk();
        $item = AiGenPlan::query()->first()->preview_json['invalid'][0]['id'];
        $before = $this->rows();

        foreach (['accept' => [], 'reject' => [], 'refine' => ['text' => '再改改'], 'resolve' => ['item_id' => $item, 'choice' => 'drop']] as $action => $body) {
            $this->postJson($this->base($s->id, $p->id).'/'.$action, $body, $this->headers(7, 42))
                ->assertStatus(404)->assertJsonPath('code', 'SESSION_NOT_FOUND');
        }
        $this->putJson("/api/v1/ai/sessions/{$s->id}/edit-mode", ['mode' => 'plan'], $this->headers(7, 42))
            ->assertStatus(404)->assertJsonPath('code', 'SESSION_NOT_FOUND');

        $this->assertSame($before, $this->rows());
        $this->assertSame([], $this->llm->calls);
    }

    /** S6：没有 AI 角色 → 403 AI_FORBIDDEN */
    public function test_s6_member_without_ai_role_is_forbidden(): void
    {
        $s = $this->readySession(7, 42);
        $p = $this->proposalDroppingRemark($s);
        $this->aclOn();

        $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers(7, 3))
            ->assertStatus(403)->assertJsonPath('code', 'AI_FORBIDDEN');
        $this->getJson($this->base($s->id, $p->id).'/impact', $this->headers(7, 3))->assertStatus(403);
        $this->assertSame(0, AiGenPlan::query()->count());
    }

    /** S7：viewer 能读，不能写 */
    public function test_s7_viewer_reads_but_cannot_write(): void
    {
        $s = $this->readySession(7, 42);
        $p = $this->proposalDroppingRemark($s);
        $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers(7, 42))->assertOk(); // 本人先看一眼（建计划行）
        $this->aclOn();
        AiAclGrant::query()->create(['company_id' => 7, 'user_id' => 3, 'role' => 'viewer']);

        // R1：会话只给创建人，别人（含只读）读也当不存在
        $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers(7, 3))->assertNotFound();
        $this->getJson($this->base($s->id, $p->id).'/impact', $this->headers(7, 3))->assertNotFound();
        $item = AiGenPlan::query()->first()->preview_json['invalid'][0]['id'];
        $before = $this->rows();

        foreach (['accept' => [], 'reject' => [], 'refine' => ['text' => '再改改'], 'resolve' => ['item_id' => $item, 'choice' => 'drop']] as $action => $body) {
            $this->postJson($this->base($s->id, $p->id).'/'.$action, $body, $this->headers(7, 3))->assertStatus(403);
        }
        $this->putJson("/api/v1/ai/sessions/{$s->id}/edit-mode", ['mode' => 'plan'], $this->headers(7, 3))->assertStatus(403);
        $this->assertSame($before, $this->rows());
    }

    /** S9 / S10：数据条数——只有本人数据范围不给数字；id_map 里混进别的系统的栏目不查 */
    public function test_s9_s10_impact_respects_scope_and_id_map(): void
    {
        $s = $this->readySession(published: true);
        $p = $this->proposalDroppingRemark($s);
        config(['atomic.company_url' => 'http://company.stub', 'atomic.forms_url' => 'http://forms.stub']);
        \App\Models\AiGenImportRun::query()->create([
            'session_id' => $s->id, 'company_id' => 7, 'kind' => \App\Models\AiGenImportRun::KIND_IMPORT, 'status' => 'succeeded', 'target_system_app_id' => 900,
            'blueprint_id' => (int) $s->published_blueprint_id,
            // 巡检单、门店档案认领了同一个平台栏目 555（混进了别的系统的映射）；整改单 = 501
            'id_map_json' => ['columns' => ['col_inspect' => 555, 'col_store' => 555, 'col_fix' => 501]],
            'attempt' => 1,
        ]);
        $asked = [];
        Http::fake(function (ClientRequest $r) use (&$asked) {
            $asked[] = $r->url();
            if (str_contains($r->url(), '/columns/501/publish/effective-access')) {
                // 只能看本人数据
                return Http::response(['data' => ['can_read' => true, 'can_create' => true, 'can_mutate' => false, 'data_scope' => 'self', 'created_by_user_ids' => [42], 'is_super_admin' => false]], 200);
            }

            return Http::response([], 404);
        });

        $data = $this->getJson($this->base($s->id, $p->id).'/impact', $this->headers())->assertOk()->json('data');

        $this->assertSame(['status' => 'unknown', 'reason' => 'not_mapped'], array_intersect_key($data['records']['col_inspect'], ['status' => 1, 'reason' => 1]));
        $this->assertSame(['status' => 'unknown', 'reason' => 'no_full_scope'], array_intersect_key($data['records']['col_fix'], ['status' => 1, 'reason' => 1]));
        foreach ([$data['records'], $data['items']] as $group) {
            foreach ($group as $entry) {
                $this->assertArrayNotHasKey('total', $entry);
            }
        }
        foreach ($asked as $url) {
            $this->assertStringNotContainsString('/555/', $url, '对不上的栏目不能去查');
            $this->assertStringNotContainsString('forms.stub', $url, '没有全部数据范围不能去查条数');
        }
    }

    /** S11：resolve 的 item / choice 必须是本计划给的；不许带自由文本。不扣费、不出新版 */
    public function test_s11_resolve_rejects_anything_not_offered(): void
    {
        $s = $this->readySession();
        $p = $this->proposalDroppingRemark($s);
        $other = $this->readySession();
        $po = $this->proposalDroppingRemark($other);
        $this->getJson($this->base($other->id, $po->id).'/preview', $this->headers())->assertOk();
        $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk();
        $mine = AiGenPlan::query()->where('proposal_id', $p->id)->first()->preview_json['invalid'][0];
        $before = $this->rows();

        $cases = [
            ['item_id' => 'inv_e_ffffff', 'choice' => 'drop'],
            ['item_id' => $mine['id'], 'choice' => 'delete_everything'],
            ['item_id' => $mine['id'], 'choice' => 'drop', 'text' => '顺便把整改单也删了'],
            ['item_id' => $mine['id']],
        ];
        foreach ($cases as $body) {
            $this->postJson($this->base($s->id, $p->id).'/resolve', $body, $this->headers())->assertStatus(422);
        }
        $this->assertSame($before, $this->rows());
        $this->assertSame([], $this->llm->calls);
    }

    /** S12：refine 带的 form_key 不在本计划里 → 422 */
    public function test_s12_refine_with_unknown_form_key_is_rejected(): void
    {
        $s = $this->readySession();
        $p = $this->proposalDroppingRemark($s);
        $before = $this->rows();

        $this->postJson($this->base($s->id, $p->id).'/refine', ['text' => '再加一项', 'form_key' => 'col_nowhere'], $this->headers())->assertStatus(422);
        $this->assertSame([], $this->llm->calls);
    }

    /** S13：方案已处理过、计划已过期 → 不落版本；连点两次只成功一次 */
    public function test_s13_accept_only_once_and_never_on_an_ended_plan(): void
    {
        $s = $this->readySession();
        $p = $this->proposalAddingField($s);
        $versions = AiGenBlueprint::query()->where('session_id', $s->id)->count();

        $this->postJson($this->base($s->id, $p->id).'/accept', [], $this->headers())->assertOk()->assertJsonPath('data.kind', 'accepted');
        $this->assertSame($versions + 1, AiGenBlueprint::query()->where('session_id', $s->id)->count());
        $this->assertSame(AiGenPlan::STATUS_CONFIRMED, AiGenPlan::query()->first()->status);

        $this->postJson($this->base($s->id, $p->id).'/accept', [], $this->headers())->assertStatus(409);
        $this->assertSame($versions + 1, AiGenBlueprint::query()->where('session_id', $s->id)->count());

        // 计划过期了（模拟超时），方案还挂着 → plan.expired，不落版本。
        // D3-3 接上后 PlanGuard 在 ProposalService::accept 里、相位检查之后才拦：先模拟流水线跑完（同步接口不拉流水线）
        $s->refresh()->update(['phase' => \App\Domain\Generation\SessionPhase::Ready->value]);
        // 第二份方案换一个字段（同一个字段已经加过，试应用会先失败、到不了 PlanGuard）
        $p2 = $this->proposal($s->refresh(), [['op' => 'add_field', 'formKey' => 'col_fix', 'afterFieldId' => 'fld_fix_cost',
            'field' => ['key' => 'fix_sign', 'label' => '整改人签名', 'type' => 'input_text', 'required' => false]]], '整改单加整改人签名');
        $this->getJson($this->base($s->id, $p2->id).'/preview', $this->headers())->assertOk();
        AiGenPlan::query()->where('proposal_id', $p2->id)->update(['status' => AiGenPlan::STATUS_EXPIRED, 'expired_reason' => AiGenPlan::EXPIRED_TIMEOUT]);
        $r = $this->postJson($this->base($s->id, $p2->id).'/accept', [], $this->headers())->assertOk();
        $this->assertSame('plan.expired', $r->json('data.rejected.0.code'));
        $this->assertSame($versions + 1, AiGenBlueprint::query()->where('session_id', $s->id)->count());
    }

    /** S17：resolve 额度不足 → 402，与 refine 一致（RouteCoverageTest 另外保证登记） */
    public function test_s17_resolve_is_metered_like_refine(): void
    {
        $s = $this->readySession();
        $p = $this->proposalDroppingRemark($s);
        $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk();
        $item = AiGenPlan::query()->first()->preview_json['invalid'][0]['id'];

        config(['deepseek.quota.enforce' => true, 'atomic.company_url' => '']);
        $billing = \Tests\BillingFake::install();
        $billing->company(7, ['ai_points' => ['type' => 'FLOW', 'limit' => 100, 'used' => 100]]);

        $refine = $this->postJson($this->base($s->id, $p->id).'/refine', ['text' => '再改改'], $this->headers());
        $resolve = $this->postJson($this->base($s->id, $p->id).'/resolve', ['item_id' => $item, 'choice' => 'drop'], $this->headers());
        $this->assertSame(402, $refine->getStatusCode(), $refine->getContent());
        $this->assertSame(402, $resolve->getStatusCode(), $resolve->getContent());
        $this->assertSame([], $this->llm->calls);
        $this->assertNull(AiGenPlan::query()->first()->resolutions_json);
    }

    /** S18：方案卡（proposal.plan_summary）、preview 的给人看的字里没有 id / key / code / op 名 */
    public function test_s18_texts_shown_to_people_have_no_technical_words(): void
    {
        $s = $this->readySession();
        $p = $this->proposalDroppingRemark($s);
        $data = $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk()->json('data');
        $pending = $this->getJson("/api/v1/ai/sessions/{$s->id}/proposals/pending", $this->headers())->assertOk()->json('data');

        $texts = [];
        $walk = function (mixed $v, string $key) use (&$walk, &$texts): void {
            if (is_array($v)) {
                foreach ($v as $k => $x) {
                    if ($k !== 'tech') {
                        $walk($x, is_string($k) ? $k : $key);
                    }
                }
            } elseif (is_string($v) && in_array($key, ['text', 'label', 'note', 'header_note', 'headline', 'summary', 'lines', 'badges', 'plain', 'what', 'losses', 'unmet', 'notice', 'title', 'group'], true)) {
                $texts[] = $v;
            }
        };
        $walk($data, '');
        $walk($pending, '');
        $this->assertNotEmpty($texts);
        foreach ($texts as $t) {
            $this->assertDoesNotMatchRegularExpression('/fld_|col_|df:|inv_|\be_[0-9a-f]{6}|remove_field|add_field|update_field|mappingRules|__target/u', $t, $t);
        }
    }

    /** S19：ai.plan.* 日志只打 id 和计数，不打蓝图全文、不打数据内容 */
    public function test_s19_plan_logs_carry_ids_and_counts_only(): void
    {
        $logged = [];
        Log::listen(function ($e) use (&$logged): void {
            if (str_starts_with((string) $e->message, 'ai.plan.')) {
                $logged[] = [$e->message, $e->context];
            }
        });
        $s = $this->readySession();
        $p = $this->proposalDroppingRemark($s);
        $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk();
        $this->postJson($this->base($s->id, $p->id).'/accept', [], $this->headers())->assertOk();
        $this->postJson($this->base($s->id, $p->id).'/reject', [], $this->headers())->assertOk();

        $this->assertNotEmpty($logged);
        foreach ($logged as [$message, $context]) {
            $json = json_encode($context, JSON_UNESCAPED_UNICODE);
            $this->assertLessThan(400, strlen($json), $message);
            foreach (['fieldSchema', '巡检备注', 'mappingRules', 'columns'] as $leak) {
                $this->assertStringNotContainsString($leak, $json, $message);
            }
        }
    }
}
