<?php

namespace Tests\Feature;

use App\Site\Models\Site;
use App\Site\Publish\GuardResult;
use App\Site\Support\SiteActor;
use App\SiteDelegate\DelegatePublishGuard;
use App\SiteDelegate\Models\DelegateGrant;
use App\SiteDelegate\Services\DelegateSignature;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Q3 代建站与授权（契约 product/29 J5 / J7）：授权生命周期、代建身份识别与收窄、越权（表单 / 数据 / 其他企业 / 过期 / 撤销）、
 * 确认发布、服务商端、网关解析口。
 *
 * 角色：客户企业 101（超管 user 11；S1 的假 company-service：user ≥ 200 = employee），客户企业 102；
 *       服务商 7（企业 70，正常）、服务商 8（企业 80，正常）、服务商 9（企业 90，拉黑）；服务商员工 user 300（管理员）、301（普通员工）。
 *       市场：101 买了服务商 7 的官网建设 WO101A、服务商 8 的 WO101B、服务商 9 的 WO101C；102 买了服务商 7 的 WO102A。
 */
class SiteDelegateTest extends TestCase
{
    use SiteCoreSupport;

    /** @var array<int, string> 企业 → 伙伴主体状态 */
    private array $partnerStatus = [70 => 'NORMAL', 80 => 'NORMAL', 90 => 'BLACKLISTED'];

    private bool $partnerDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'site_delegate.enabled' => true,
            'site_delegate.partner_url' => 'http://partner.test',
            'site_delegate.partner_internal_token' => 'tok-partner',
            'site_delegate.market_url' => 'http://market.test',
            'site_delegate.market_internal_token' => 'tok-market',
            'site_delegate.partner_cache_seconds' => 0,
            'site_delegate.require_partner_check' => true,
        ]);
        Cache::flush();
        // 先挂本包的假 partner / market（fakePlatform 最后有 '*' 兜底，后注册的排在后面）
        Http::fake(function (HttpRequest $r) {
            if (str_starts_with($r->url(), 'http://partner.test/api/v1/internal/partner/entitlements/')) {
                if ($this->partnerDown) {
                    return Http::response('down', 502);
                }
                if ($r->header('X-Partner-Internal-Token') !== ['tok-partner']) {
                    return Http::response(['code' => 'FORBIDDEN'], 403);
                }
                $cid = (int) basename(parse_url($r->url(), PHP_URL_PATH));
                $sid = intdiv($cid, 10);
                if (! isset($this->partnerStatus[$cid])) {
                    return Http::response(['code' => 'OK', 'data' => ['subject' => null, 'memberships' => []]]);
                }

                return Http::response(['code' => 'OK', 'data' => [
                    'subject' => ['id' => $sid, 'company_id' => $cid, 'name' => '服务商'.$sid, 'status' => $this->partnerStatus[$cid]],
                    'memberships' => [['id' => $sid * 10, 'live' => true]],
                ]]);
            }
            if (str_starts_with($r->url(), 'http://market.test/api/v1/internal/market/site-build/work-orders')) {
                if ($r->header('X-Market-Internal-Token') !== ['tok-market']) {
                    return Http::response(['code' => 'MARKET_FORBIDDEN'], 403);
                }
                parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
                $items = match ((int) ($q['company_id'] ?? 0)) {
                    101 => [
                        ['wo_no' => 'WO101A', 'title' => '官网代建 · 标准版', 'status' => 'IN_SERVICE', 'owner_partner_id' => 7, 'owner_company_id' => 70],
                        ['wo_no' => 'WO101B', 'title' => '官网代运维', 'status' => 'PENDING_ACCEPT', 'owner_partner_id' => 8, 'owner_company_id' => 80],
                        ['wo_no' => 'WO101C', 'title' => '官网代建', 'status' => 'IN_SERVICE', 'owner_partner_id' => 9, 'owner_company_id' => 90],
                        ['wo_no' => 'WO101D', 'title' => '已退款', 'status' => 'CLOSED_REFUNDED', 'owner_partner_id' => 8, 'owner_company_id' => 80],
                    ],
                    102 => [['wo_no' => 'WO102A', 'title' => '官网代建', 'status' => 'IN_SERVICE', 'owner_partner_id' => 7, 'owner_company_id' => 70]],
                    default => [],
                };

                return Http::response(['code' => 'OK', 'data' => ['items' => $items]]);
            }

            return null;
        });
        $this->fakePlatform($this->rows(2));
    }

    // ───────────────────────── 小工具 ─────────────────────────

    /** 客户（企业超管）开站并存一份带数据来源（5:8）与留言表单（5:7）的配置 */
    private function customerSite(int $company = 101): array
    {
        [, $config] = $this->openSite($company, 11);
        $this->saveConfig($this->richConfig($config), $company, 11)->assertOk();

        return $this->getJson('/api/v1/website/site', $this->gatewayHeaders($company, 11))->assertOk()->json('data.config');
    }

    private function grant(string $wo = 'WO101A', array $extra = [], int $company = 101): string
    {
        return $this->postJson('/api/v1/website/delegate/grants', ['work_order_no' => $wo, 'days' => 7] + $extra, $this->gatewayHeaders($company, 11))
            ->assertStatus(201)->json('data.grant.grant_no');
    }

    /** 网关为代建请求拼的头（与网关 Jdy2SiteDelegateController 同一算法） */
    private function dh(string $grantNo, string $method, string $path, int $company = 101, int $user = 300, int $partnerCompany = 70, string $role = 'admin', ?int $ts = null, array $over = []): array
    {
        $ts ??= time();
        $token = (string) config('site.gateway_token');
        $path = ltrim($path, '/');

        return $over + [
            'X-Site-Gateway-Token' => $token,
            'X-Company-Id' => (string) $company,
            'X-User-Id' => (string) $user,
            'X-Company-Role' => DelegateSignature::ROLE_MARKER,
            'X-Request-Id' => 'req-q3',
            'X-Site-Delegate-Grant' => $grantNo,
            'X-Site-Delegate-Partner-Company' => (string) $partnerCompany,
            'X-Site-Delegate-Role' => $role,
            'X-Site-Delegate-Ts' => (string) $ts,
            'X-Site-Delegate-Sig' => DelegateSignature::sign($token, $grantNo, $company, $user, $partnerCompany, $role, $ts, $method, explode('?', $path, 2)[0]),
            'Accept' => 'application/json',
        ];
    }

    private function d(string $method, string $grantNo, string $path, array $body = [], array $dhArgs = [])
    {
        $h = $this->dh($grantNo, $method, $path, ...$dhArgs);

        return $this->json($method, '/'.ltrim($path, '/'), $body, $h);
    }

    /** 服务商端（伙伴中心）请求头：服务商自己的企业身份 */
    private function ph(int $partnerCompany = 70, int $user = 300, string $role = 'admin'): array
    {
        return [
            'X-Site-Gateway-Token' => (string) config('site.gateway_token'),
            'X-Company-Id' => (string) $partnerCompany, 'X-User-Id' => (string) $user, 'X-Company-Role' => $role, 'Accept' => 'application/json',
        ];
    }

    // ───────────────────────── 签名口径（网关测试锁同一组向量） ─────────────────────────

    public function test_signature_vector_matches_gateway(): void
    {
        $this->assertSame('b150fe3b23accff90a08d1a20ea3344b22ae665429b37bbd8f3922e288d847e8',
            DelegateSignature::sign('tok', 'SD261209ABCDEFGHIJ', 101, 300, 70, 'admin', 1700000000, 'get', '/api/v1/website/site?x=1'));
    }

    // ───────────────────────── 授权生命周期 ─────────────────────────

    public function test_grant_lifecycle_for_customer(): void
    {
        $h = $this->gatewayHeaders(101, 11);
        $c = $this->getJson('/api/v1/website/delegate/candidates', $h)->assertOk()->json('data.items');
        $this->assertSame(['WO101A', 'WO101B', 'WO101C'], array_column($c, 'wo_no'), '退款关闭的服务单不能授权');

        // 只能授给自己企业买过的服务单；天数 1–30；拉黑的服务商不行
        $this->postJson('/api/v1/website/delegate/grants', ['work_order_no' => 'WO102A'], $h)->assertStatus(422)->assertJsonPath('code', 'SITE_DELEGATE_NO_ORDER');
        $this->postJson('/api/v1/website/delegate/grants', ['work_order_no' => 'WO101A', 'days' => 31], $h)->assertStatus(422);
        $this->postJson('/api/v1/website/delegate/grants', ['work_order_no' => 'WO101A', 'days' => 0], $h)->assertStatus(422);
        $this->postJson('/api/v1/website/delegate/grants', ['work_order_no' => 'WO101C'], $h)->assertStatus(422)->assertJsonPath('code', 'SITE_DELEGATE_PARTNER_INVALID');
        // 普通员工（S1 site.admin 直接挡）
        $this->postJson('/api/v1/website/delegate/grants', ['work_order_no' => 'WO101A'], $this->gatewayHeaders(101, 250))->assertStatus(403);

        $no = $this->grant('WO101A', ['allow_direct_publish' => false, 'note' => "首页改版\x07"]);
        $g = DelegateGrant::query()->where('grant_no', $no)->first();
        $this->assertSame(7, $g->partner_subject_id);
        $this->assertSame(70, $g->partner_company_id);
        $this->assertSame('首页改版', $g->note);
        $this->assertEqualsWithDelta(7 * 86400, $g->expires_at->getTimestamp() - time(), 5);
        $this->postJson('/api/v1/website/delegate/grants', ['work_order_no' => 'WO101A'], $h)->assertStatus(409)->assertJsonPath('code', 'SITE_DELEGATE_EXISTS');

        $list = $this->getJson('/api/v1/website/delegate/grants', $h)->assertOk()->json('data');
        $this->assertTrue($list['can_grant']);
        $this->assertSame($no, $list['items'][0]['grant_no']);
        $this->assertSame('active', $list['items'][0]['effective_status']);

        // 续期：从现在起 ≤ 30 天（不叠加）
        $this->postJson("/api/v1/website/delegate/grants/{$no}/renew", ['days' => 30], $h)->assertOk()->assertJsonPath('data.grant.renew_count', 1);
        $this->assertEqualsWithDelta(30 * 86400, $g->refresh()->expires_at->getTimestamp() - time(), 5);
        $this->postJson("/api/v1/website/delegate/grants/{$no}/renew", ['days' => 45], $h)->assertStatus(422);
        $this->patchJson("/api/v1/website/delegate/grants/{$no}", ['allow_direct_publish' => true], $h)->assertOk()->assertJsonPath('data.grant.allow_direct_publish', true);

        // 别的企业动不了这张授权
        $h2 = $this->gatewayHeaders(102, 11);
        $this->postJson("/api/v1/website/delegate/grants/{$no}/revoke", [], $h2)->assertStatus(404);
        $this->getJson("/api/v1/website/delegate/grants/{$no}/logs", $h2)->assertStatus(404);
        $this->assertSame([], $this->getJson('/api/v1/website/delegate/grants', $h2)->assertOk()->json('data.items'));

        $this->postJson("/api/v1/website/delegate/grants/{$no}/revoke", ['reason' => '换服务商'], $h)->assertOk()->assertJsonPath('data.grant.effective_status', 'revoked');
        $this->postJson("/api/v1/website/delegate/grants/{$no}/renew", ['days' => 3], $h)->assertStatus(409);
        // 撤销后可以重新授权
        $this->grant('WO101A');
        // 上限（默认 3 张）
        $this->grant('WO101B');
        config(['site_delegate.max_active_per_company' => 2]);
        $this->partnerStatus[90] = 'NORMAL';
        $this->postJson('/api/v1/website/delegate/grants', ['work_order_no' => 'WO101C'], $h)->assertStatus(409)->assertJsonPath('code', 'SITE_DELEGATE_TOO_MANY');
    }

    public function test_market_or_partner_unavailable_fails_closed(): void
    {
        $h = $this->gatewayHeaders(101, 11);
        config(['site_delegate.market_internal_token' => '']);
        $this->getJson('/api/v1/website/delegate/candidates', $h)->assertStatus(503)->assertJsonPath('code', 'SITE_DELEGATE_MARKET_UNAVAILABLE');
        config(['site_delegate.market_internal_token' => 'tok-market']);
        $this->partnerDown = true;
        $this->postJson('/api/v1/website/delegate/grants', ['work_order_no' => 'WO101A'], $h)->assertStatus(503)->assertJsonPath('code', 'SITE_DELEGATE_PARTNER_UNAVAILABLE');
        $this->assertSame(0, DelegateGrant::query()->count());
    }

    // ───────────────────────── 代建编辑：能做的 ─────────────────────────

    public function test_delegate_edits_website_as_partner(): void
    {
        $cfg = $this->customerSite();
        $no = $this->grant();

        $this->d('GET', $no, 'api/v1/website/site')->assertOk()->assertJsonPath('data.site.slug', 'site101');
        $this->d('GET', $no, 'api/v1/website/catalog/sections')->assertOk();
        // 改区块文案（已有数据来源 5:8 原样带着也可以）
        $cfg['pages'][0]['sections'][0]['props']['title'] = '服务商改的标题';
        $site = Site::query()->where('company_id', 101)->first();
        $this->d('PUT', $no, 'api/v1/website/site/config', ['config' => $cfg, 'revision' => $site->revision])->assertOk();
        $this->d('POST', $no, 'api/v1/website/pages', ['key' => 'cases', 'title' => '案例'])->assertStatus(201);
        $this->d('POST', $no, 'api/v1/website/preview', [])->assertOk();

        $site->refresh();
        $this->assertSame('partner:7', $site->built_by, 'J5：站点 built_by = partner:<id>');
        $logs = DB::table('site_delegate_access_logs')->where('company_id', 101)->orderBy('id')->get();
        $this->assertGreaterThanOrEqual(5, $logs->count());
        $this->assertSame('/site/config', $logs->firstWhere('method', 'PUT')->path);
        $this->assertSame(300, (int) $logs[0]->user_id);
        $this->assertNotNull(DelegateGrant::query()->where('grant_no', $no)->value('last_used_at'));
        // 客户能看到访问记录
        $items = $this->getJson("/api/v1/website/delegate/grants/{$no}/logs?size=50", $this->gatewayHeaders(101, 11))->assertOk()->json('data.items');
        $this->assertContains('/pages', array_column($items, 'path'));
        // 审计：side=delegate（log-client outbox）
        if (Schema::hasTable('jdy_log_outbox')) {
            $rows = DB::table('jdy_log_outbox')->get()->map(fn ($r) => (array) $r)->all();
            $blob = json_encode($rows, JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString('website.delegate.request', $blob);
            $this->assertStringContainsString('"side":"delegate"', str_replace('\\"', '"', $blob));
        }
    }

    // ───────────────────────── 越权：范围 / 数据 / 表单 ─────────────────────────

    public function test_delegate_cannot_leave_website_scope(): void
    {
        $cfg = $this->customerSite();
        $no = $this->grant();

        // 授权管理、撤回、改访问地址、AI（扣客户点）、内容表单绑定 / 候选表单、试读数据
        $this->d('GET', $no, 'api/v1/website/delegate/grants')->assertStatus(403)->assertJsonPath('code', 'SITE_DELEGATE_SCOPE');
        $this->d('POST', $no, "api/v1/website/delegate/grants/{$no}/renew", ['days' => 30])->assertStatus(403);
        $this->d('PATCH', $no, "api/v1/website/delegate/grants/{$no}", ['allow_direct_publish' => true])->assertStatus(403);
        $this->d('POST', $no, 'api/v1/website/unpublish')->assertStatus(403)->assertJsonPath('code', 'SITE_DELEGATE_SCOPE');
        $this->d('PATCH', $no, 'api/v1/website/site/slug', ['slug' => 'evil-slug'])->assertStatus(403);
        $this->d('POST', $no, 'api/v1/website/ai/rewrite', ['text' => 'x'])->assertStatus(403);
        $this->d('GET', $no, 'api/v1/website/content/candidates')->assertStatus(403);
        $this->d('PUT', $no, 'api/v1/website/content/forms/news', ['system_id' => 5, 'column_id' => 99])->assertStatus(403);
        $this->d('POST', $no, 'api/v1/website/sources/preview', ['source' => ['system_id' => 5, 'column_id' => 8]])->assertStatus(403)->assertJsonPath('code', 'SITE_DELEGATE_SOURCE_FORBIDDEN');
        $this->assertContains($this->d('GET', $no, 'api/v1/website/no-such-thing')->status(), [403, 404], '没有路由的路径不会被放行');
        // website 以外：平台端、服务商端、任何别的前缀
        $this->d('GET', $no, 'api/v1/website-admin/ping')->assertStatus(403)->assertJsonPath('code', 'SITE_DELEGATE_SCOPE');
        $this->d('GET', $no, 'api/v1/site-delegate/projects')->assertStatus(403);
        $this->assertSame('site101', Site::query()->where('company_id', 101)->value('slug'));

        // 数据来源锁：新接表单（5:99）、换留言表单、预览未保存草稿里夹带新来源、加区块带新来源 → 403
        $site = Site::query()->where('company_id', 101)->first();
        $bad = $cfg;
        $bad['pages'][0]['sections'][0]['source']['column_id'] = 99;
        $this->d('PUT', $no, 'api/v1/website/site/config', ['config' => $bad, 'revision' => $site->revision])->assertStatus(403)->assertJsonPath('code', 'SITE_DELEGATE_SOURCE_FORBIDDEN');
        $this->d('PATCH', $no, 'api/v1/website/site/settings', ['lead_form' => ['system_id' => 6, 'column_id' => 1, 'map' => ['name' => 'f']], 'revision' => $site->revision])->assertStatus(403);
        $this->d('POST', $no, 'api/v1/website/preview', ['config' => $bad])->assertStatus(403);
        $this->d('POST', $no, 'api/v1/website/pages/home/sections', ['type' => 's1_probe', 'source' => ['system_id' => '12', 'column_id' => 3, 'map' => ['title' => 'f_salary']]])->assertStatus(403);
        $this->d('PATCH', $no, 'api/v1/website/pages/home/sections/p1', ['source' => ['system_id' => 5, 'column_id' => 'x']])->assertStatus(403);
        $this->assertSame(8, Site::query()->where('company_id', 101)->first()->pages()->first()->sections[0]['source']['column_id']);
        // 被拦的都记了访问记录
        $this->assertGreaterThanOrEqual(10, DB::table('site_delegate_access_logs')->where('status', 403)->count());
    }

    public function test_delegate_identity_cannot_cross_company_or_be_forged(): void
    {
        $this->customerSite(101);
        $this->customerSite(102);
        $no = $this->grant('WO101A');
        $no102 = $this->grant('WO102A', [], 102);

        // 拿 101 的授权去碰 102：签名按 102 算也不行（授权不属于 102）
        $this->d('GET', $no, 'api/v1/website/site', [], [102])->assertStatus(403)->assertJsonPath('code', 'SITE_DELEGATE_INVALID');
        // 服务商 8（企业 80）冒用服务商 7 的授权
        $this->d('GET', $no, 'api/v1/website/site', [], [101, 300, 80])->assertStatus(403)->assertJsonPath('code', 'SITE_DELEGATE_INVALID');
        // 篡改：签名不对、时间过期、GET 的签名拿去 PUT、换路径、没网关口令
        $this->getJson('/api/v1/website/site', $this->dh($no, 'GET', 'api/v1/website/site', over: ['X-Site-Delegate-Sig' => str_repeat('a', 64)]))->assertStatus(403);
        $this->getJson('/api/v1/website/site', $this->dh($no, 'GET', 'api/v1/website/site', ts: time() - 600))->assertStatus(403);
        $this->putJson('/api/v1/website/site/config', ['config' => []], $this->dh($no, 'GET', 'api/v1/website/site/config'))->assertStatus(403);
        $this->getJson('/api/v1/website/pages', $this->dh($no, 'GET', 'api/v1/website/site'))->assertStatus(403);
        $this->getJson('/api/v1/website/site', $this->dh($no, 'GET', 'api/v1/website/site', over: ['X-Site-Gateway-Token' => 'nope']))->assertStatus(403);
        // 改 X-Company-Id 而签名不变
        $this->getJson('/api/v1/website/site', ['X-Company-Id' => '102'] + $this->dh($no, 'GET', 'api/v1/website/site'))->assertStatus(403);
        // 带代建标记却不带授权号 / 不经 DelegateIdentity 直接以服务商员工身份进客户企业 → S1 的管理员判断挡住
        $this->getJson('/api/v1/website/site', $this->gatewayHeaders(101, 300, ['X-Company-Role' => DelegateSignature::ROLE_MARKER]))->assertStatus(403);
        $this->getJson('/api/v1/website/site', $this->gatewayHeaders(101, 300, ['X-Company-Role' => 'admin']))->assertStatus(403)->assertJsonPath('code', 'SITE_ADMIN_ONLY');
        // 服务商普通员工：没被指派 → 403；管理员指派后可以
        $this->d('GET', $no, 'api/v1/website/site', [], [101, 301, 70, 'member'])->assertStatus(403)->assertJsonPath('code', 'SITE_DELEGATE_NOT_ASSIGNED');
        $this->putJson("/api/v1/site-delegate/projects/{$no}/assignees", ['user_ids' => [301]], $this->ph(70, 301, 'member'))->assertStatus(403);
        $this->putJson("/api/v1/site-delegate/projects/{$no}/assignees", ['user_ids' => [301]], $this->ph(70, 300, 'admin'))->assertOk();
        $this->d('GET', $no, 'api/v1/website/site', [], [101, 301, 70, 'member'])->assertOk()->assertJsonPath('data.site.slug', 'site101');
        // 102 的授权照常可用，且只看到 102 的站
        $this->d('GET', $no102, 'api/v1/website/site', [], [102])->assertOk()->assertJsonPath('data.site.slug', 'site102');
    }

    public function test_revoke_expire_blacklist_and_switch_take_effect_immediately(): void
    {
        $this->customerSite();
        $no = $this->grant();
        $this->d('GET', $no, 'api/v1/website/site')->assertOk();

        // 服务商被拉黑 → 立即不能用
        $this->partnerStatus[70] = 'BLACKLISTED';
        $this->d('GET', $no, 'api/v1/website/site')->assertStatus(403)->assertJsonPath('code', 'SITE_DELEGATE_PARTNER_INVALID');
        $this->partnerStatus[70] = 'NORMAL';
        // partner-service 不通 → fail-closed
        $this->partnerDown = true;
        $this->d('GET', $no, 'api/v1/website/site')->assertStatus(503);
        $this->partnerDown = false;
        $this->d('GET', $no, 'api/v1/website/site')->assertOk();

        // 开关关 → 全部失效
        config(['site_delegate.enabled' => false]);
        $this->d('GET', $no, 'api/v1/website/site')->assertStatus(403)->assertJsonPath('code', 'SITE_DELEGATE_DISABLED');
        $this->getJson('/api/v1/site-delegate/projects', $this->ph())->assertStatus(404);
        $this->postJson('/api/v1/website/delegate/grants', ['work_order_no' => 'WO101B'], $this->gatewayHeaders(101, 11))->assertStatus(403);
        config(['site_delegate.enabled' => true]);

        // 过期 → 立即失效（不靠定时任务）
        $this->travel(8)->days();
        $this->d('GET', $no, 'api/v1/website/site')->assertStatus(403)->assertJsonPath('code', 'SITE_DELEGATE_INACTIVE');
        $this->getJson('/api/v1/site-delegate/internal/resolve?grant='.$no, $this->ph())->assertStatus(403);
        $this->travelBack();
        $this->d('GET', $no, 'api/v1/website/site')->assertOk();

        // 撤销 → 下一个请求就 403
        $this->postJson("/api/v1/website/delegate/grants/{$no}/revoke", [], $this->gatewayHeaders(101, 11))->assertOk();
        $this->d('GET', $no, 'api/v1/website/site')->assertStatus(403)->assertJsonPath('code', 'SITE_DELEGATE_INACTIVE');
        $this->d('PUT', $no, 'api/v1/website/site/config', ['config' => []])->assertStatus(403);
        $this->getJson('/api/v1/site-delegate/internal/resolve?grant='.$no, $this->ph())->assertStatus(403)->assertJsonPath('code', 'SITE_DELEGATE_INACTIVE');
    }

    // ───────────────────────── 确认发布 ─────────────────────────

    public function test_publish_needs_customer_confirmation(): void
    {
        $this->customerSite();
        $no = $this->grant();
        $h = $this->gatewayHeaders(101, 11);

        $r = $this->d('POST', $no, 'api/v1/website/publish', ['note' => '初稿完成'])->assertStatus(403)->assertJsonPath('code', 'SITE_DELEGATE_PUBLISH_PENDING');
        $req = $r->json('data.request.request_no');
        $this->assertSame('draft', Site::query()->where('company_id', 101)->value('status'), '没上线');
        // 再点一次 = 刷新同一张
        $this->assertSame($req, $this->d('POST', $no, 'api/v1/website/publish')->json('data.request.request_no'));
        $this->assertSame(1, $this->getJson('/api/v1/website/delegate/todo', $h)->assertOk()->json('data.pending_publish'));
        // 回滚也算发布：没有「直接发布」权限 → 403
        $this->d('POST', $no, 'api/v1/website/versions/1/rollback')->assertStatus(403)->assertJsonPath('code', 'SITE_DELEGATE_PUBLISH_NEEDS_CONFIRM');
        // 发布前检查可以看
        $this->d('GET', $no, 'api/v1/website/publish/check')->assertOk();

        // 申请之后服务商又改了草稿：客户要明确确认才发
        $this->d('POST', $no, 'api/v1/website/pages', ['key' => 'more', 'title' => '更多'])->assertStatus(201);
        $this->postJson("/api/v1/website/delegate/publish-requests/{$req}/approve", [], $h)->assertStatus(409)->assertJsonPath('code', 'SITE_DELEGATE_DRAFT_CHANGED');
        // 别的企业批不了
        $this->postJson("/api/v1/website/delegate/publish-requests/{$req}/approve", ['confirm_changed' => true], $this->gatewayHeaders(102, 11))->assertStatus(404);
        $this->postJson("/api/v1/website/delegate/publish-requests/{$req}/approve", ['confirm_changed' => true], $h)->assertOk()->assertJsonPath('data.request.status', 'approved');
        $site = Site::query()->where('company_id', 101)->first();
        $this->assertSame('published', $site->status);
        $this->assertSame(1, (int) DB::table('site_delegate_publish_requests')->where('request_no', $req)->value('result_version'));
        $this->postJson("/api/v1/website/delegate/publish-requests/{$req}/approve", [], $h)->assertStatus(409);

        // 驳回要写原因；服务商可以撤回自己的申请
        $req2 = $this->d('POST', $no, 'api/v1/website/publish')->json('data.request.request_no');
        $this->postJson("/api/v1/website/delegate/publish-requests/{$req2}/reject", ['reason' => ''], $h)->assertStatus(422);
        $this->postJson("/api/v1/website/delegate/publish-requests/{$req2}/reject", ['reason' => '图片不对'], $h)->assertOk()->assertJsonPath('data.request.status', 'rejected');
        $req3 = $this->d('POST', $no, 'api/v1/website/publish')->json('data.request.request_no');
        $this->postJson("/api/v1/site-delegate/projects/{$no}/publish-requests/{$req3}/cancel", [], $this->ph(80))->assertStatus(404);
        $this->postJson("/api/v1/site-delegate/projects/{$no}/publish-requests/{$req3}/cancel", [], $this->ph())->assertOk()->assertJsonPath('data.request.status', 'cancelled');

        // 客户勾了「允许直接发布」→ 代建直接发布（版本 2）
        $this->patchJson("/api/v1/website/delegate/grants/{$no}", ['allow_direct_publish' => true], $h)->assertOk();
        $this->d('POST', $no, 'api/v1/website/publish', ['note' => '直接发'])->assertSuccessful();
        $this->assertSame(2, (int) DB::table('site_versions')->where('site_id', $site->id)->max('version'));
        // 撤销授权时没处理的申请作废
        $this->patchJson("/api/v1/website/delegate/grants/{$no}", ['allow_direct_publish' => false], $h)->assertOk();
        $req4 = $this->d('POST', $no, 'api/v1/website/publish')->json('data.request.request_no');
        $this->postJson("/api/v1/website/delegate/grants/{$no}/revoke", [], $h)->assertOk();
        $this->assertSame('cancelled', DB::table('site_delegate_publish_requests')->where('request_no', $req4)->value('status'));
    }

    public function test_publish_guard_rejects_partner_without_direct_publish(): void
    {
        $this->customerSite();
        $no = $this->grant();
        $site = Site::query()->where('company_id', 101)->first();
        $guard = app(DelegatePublishGuard::class);
        $this->assertSame('allow', $guard->check($site, [], SiteActor::platform(1, 1))->decision);
        $this->assertSame('reject', $guard->check($site, [], SiteActor::partner(300, 101, 7))->decision);
        $this->assertSame('reject', $guard->check($site, [], SiteActor::partner(300, 101, 8))->decision, '别的服务商');
        DelegateGrant::query()->where('grant_no', $no)->update(['allow_direct_publish' => true]);
        $this->assertSame('allow', $guard->check($site, [], SiteActor::partner(300, 101, 7))->decision);
        $this->assertInstanceOf(GuardResult::class, $guard->check($site, [], SiteActor::partner(300, 101, 7)));
    }

    // ───────────────────────── 服务商端 ─────────────────────────

    public function test_partner_projects_and_resolve(): void
    {
        $this->customerSite();
        $no = $this->grant('WO101A');
        $noB = $this->grant('WO101B');

        $items = $this->getJson('/api/v1/site-delegate/projects', $this->ph(70))->assertOk()->json('data.items');
        $this->assertSame([$no], array_column($items, 'grant_no'), '只看到发给自己的');
        $this->assertSame('海川评价', $items[0]['company_name']);
        $this->assertSame('site101', $items[0]['site']['slug']);
        $this->assertSame([], $this->getJson('/api/v1/site-delegate/projects', $this->ph(70, 301, 'member'))->assertOk()->json('data.items'));
        $this->getJson("/api/v1/site-delegate/projects/{$noB}", $this->ph(70))->assertStatus(404);

        $this->getJson('/api/v1/site-delegate/internal/resolve?grant='.$no, $this->ph(70))->assertOk()->assertJsonPath('data.company_id', 101);
        $this->getJson('/api/v1/site-delegate/internal/resolve?grant='.$no, $this->ph(80))->assertStatus(404);
        $this->getJson('/api/v1/site-delegate/internal/resolve?grant='.$no, $this->ph(70, 301, 'member'))->assertStatus(403);
        $this->getJson('/api/v1/site-delegate/internal/resolve?grant=SDBAD', $this->ph(70))->assertStatus(404);
        $this->getJson('/api/v1/site-delegate/projects', ['X-Site-Gateway-Token' => 'x'] + $this->ph())->assertStatus(403);

        // 服务商主动结束（只有管理员）
        $this->postJson("/api/v1/site-delegate/projects/{$no}/leave", [], $this->ph(70, 301, 'member'))->assertStatus(403);
        $this->postJson("/api/v1/site-delegate/projects/{$no}/leave", ['reason' => '项目结束'], $this->ph())->assertOk()->assertJsonPath('data.project.revoked_side', 'partner');
        $this->d('GET', $no, 'api/v1/website/site')->assertStatus(403);
    }

    public function test_access_log_prune(): void
    {
        DB::table('site_delegate_access_logs')->insert([
            ['grant_id' => 1, 'company_id' => 1, 'partner_subject_id' => 7, 'user_id' => 1, 'method' => 'GET', 'path' => '/a', 'status' => 200, 'created_at' => now()->subDays(400)],
            ['grant_id' => 1, 'company_id' => 1, 'partner_subject_id' => 7, 'user_id' => 1, 'method' => 'GET', 'path' => '/b', 'status' => 200, 'created_at' => now()],
        ]);
        $this->artisan('site-delegate:prune')->assertExitCode(0);
        $this->assertSame(['/b'], DB::table('site_delegate_access_logs')->pluck('path')->all());
    }
}
