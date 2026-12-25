<?php

namespace Tests\Feature;

use App\Site\Access\SourceAccess;
use App\Site\Content\ContentRefresher;
use App\Site\Models\Site;
use App\Site\Models\SiteVersion;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** XK：试读 / 预览按本人的表单权限；接表单到官网要管得了那张表单；已经在用的不受影响。 */
class SiteSourceAccessTest extends TestCase
{
    use SiteCoreSupport;

    private const OWNER = 11;      // 超级管理员，站点负责人

    private const OTHER = 12;      // 企业管理员，但没有表单权限

    private function src(array $over = []): array
    {
        return array_replace(['system_id' => 5, 'column_id' => 8, 'map' => ['title' => 'f_t', 'body' => 'f_b'], 'limit' => 3], $over);
    }

    private function open(): array
    {
        $this->fakePlatform($this->rows());
        $this->noManage = [self::OTHER];
        $this->formAccess = [self::OTHER => ['can_read' => false, 'is_super_admin' => false]];
        [$site, $config] = $this->openSite();

        return [$site, $this->richConfig($config)];
    }

    private function with(array $config, array $source): array
    {
        $config['pages'][0]['sections'][0]['source'] = $source;

        return $config;
    }

    private function queries(): array
    {
        return Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/forms/instances/query'))->map(fn ($p) => $p[0])->values()->all();
    }

    private function preview(array $body, int $user)
    {
        return $this->postJson('/api/v1/website/sources/preview', $body, $this->gatewayHeaders(101, $user));
    }

    public function test_preview_uses_the_readers_own_rows_and_fields(): void
    {
        $this->open();
        $r = $this->preview(['source' => $this->src(), 'type' => 's1_probe'], self::OTHER);
        $this->assertSame(403, $r->status(), $r->getContent());
        $this->assertSame('SITE_SOURCE_FORBIDDEN', $r->json('code'));
        $this->assertStringContainsString('权限', (string) $r->json('message'));
        $this->assertSame([], $this->queries());

        // 只能看自己的：权限头带给表单服务，隐藏字段去掉并说明
        $this->hiddenFields = ['f_b'];
        $this->formAccess[self::OTHER] = ['can_read' => true, 'is_super_admin' => false, 'data_scope' => 'manage_own', 'created_by_user_ids' => [self::OTHER]];
        $r = $this->preview(['source' => $this->src(), 'type' => 's1_probe', 'slots' => ['x' => 'text']], self::OTHER)->assertOk();
        $q = $this->queries()[0];
        $this->assertSame(['1', 'manage_own', '12', '0'], [$q->header('X-Form-Access-Enforce')[0], $q->header('X-Form-Data-Scope')[0], $q->header('X-Form-Created-By-In')[0], $q->header('X-Form-Is-Super-Admin')[0]]);
        $this->assertSame(['f_t'], $q['field_ids']);
        $this->assertSame('submitted', $q['status']);
        $this->assertNull($r->json('data.items.0.body'));
        $this->assertNotEmpty($r->json('data.notices'));

        foreach ([['filter' => [['field' => 'f_b', 'op' => 'contains', 'value' => 'x']]], ['sort' => ['field' => 'f_b', 'order' => 'asc']], ['filter' => [['field' => 'f_gone', 'op' => 'not_empty']]]] as $x) {
            $r = $this->preview(['source' => $this->src($x), 'type' => 's1_probe'], self::OTHER);
            $this->assertSame([422, 'SITE_SOURCE_FIELD_HIDDEN'], [$r->status(), $r->json('code')]);
        }
        // 请求里带内部标记没有用
        $this->formAccess[self::OTHER] = ['can_read' => false];
        $this->preview(['source' => $this->src(['viewer' => self::OWNER, 'drafts' => true]), 'type' => 's1_probe'], self::OTHER)->assertStatus(403);
        $this->preview(['source' => $this->src(), 'type' => 's1_probe'], self::OWNER)->assertOk()->assertJsonCount(2, 'data.items');
    }

    public function test_unknown_permission_is_not_treated_as_allowed_or_denied(): void
    {
        $this->fakePlatform($this->rows());
        $this->openSite();
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['company.test/api/v1/internal/admin-perm/*' => Http::response(['permission_level' => 'super_admin']), '*' => Http::response(['message' => 'x'], 500)]);
        $r = $this->preview(['source' => $this->src(), 'type' => 's1_probe'], self::OWNER);
        $this->assertSame([503, 'SITE_SOURCE_UNAVAILABLE'], [$r->status(), $r->json('code')]);
    }

    public function test_draft_preview_page_hides_sources_the_reader_cannot_see(): void
    {
        [, $config] = $this->open();
        $this->saveConfig($config)->assertOk();
        $h = $this->gatewayHeaders(101, self::OTHER);
        $show = function (array $c) use ($h): array {
            $r = $this->postJson('/api/v1/website/preview', ['config' => $c], $h)->assertOk();

            return [$this->get($r->json('data.url'))->getContent(), $r->json('data.notices')];
        };
        [$html, $notices] = $show($config);
        $this->assertStringContainsString('新闻1', $html);
        $this->assertSame([], $notices);
        [$html, $notices] = $show($this->with($config, $this->src(['column_id' => 9])));
        $this->assertStringNotContainsString('新闻1', $html);
        $this->assertSame(['home', 'p1'], [$notices[0]['page'], $notices[0]['section']]);
        $this->assertStringContainsString('权限', $notices[0]['message']);
    }

    public function test_binding_needs_form_management_permission_everywhere(): void
    {
        [, $config] = $this->open();
        $this->saveConfig($config)->assertOk();
        $h = $this->gatewayHeaders(101, self::OTHER);
        $lead = ['system_id' => 5, 'column_id' => 77] + $config['lead_form'];
        $tries = [
            '换表单' => fn () => $this->saveConfig($this->with($config, $this->src(['column_id' => 9])), 101, self::OTHER),
            '换字段' => fn () => $this->saveConfig($this->with($config, $this->src(['map' => ['title' => 'f_s']])), 101, self::OTHER),
            '加筛选探测' => fn () => $this->saveConfig($this->with($config, $this->src(['filter' => [['field' => 'f_s', 'op' => 'gt', 'value' => 1]]])), 101, self::OTHER),
            '按没公开的字段排序' => fn () => $this->saveConfig($this->with($config, $this->src(['sort' => ['field' => 'f_s', 'order' => 'asc']])), 101, self::OTHER),
            '加区块' => fn () => $this->postJson('/api/v1/website/pages/about/sections', ['type' => 's1_probe', 'variant' => 'plain', 'source' => $this->src(['column_id' => 9])], $h),
            '改区块' => fn () => $this->patchJson('/api/v1/website/pages/home/sections/p1', ['source' => $this->src(['map' => ['title' => 'f_s']])], $h),
            '留言表单' => fn () => $this->patchJson('/api/v1/website/site/settings', ['lead_form' => $lead], $h),
        ];
        foreach ($tries as $name => $try) {
            $r = $try();
            $this->assertSame(422, $r->status(), $name.' '.$r->getContent());
            $this->assertSame('source_forbidden', $r->json('data.errors.0.code'), $name.' '.$r->getContent());
        }
        $this->assertSame(self::OWNER, (int) Site::query()->value('owner_user_id'));
        // 服务商、平台代客：企业接好的表单也不能自己换字段
        foreach ([\App\Site\Support\SiteActor::partner(500, 101, 7), \App\Site\Support\SiteActor::platform(1, 1)] as $actor) {
            try {
                app(\App\Site\SiteService::class)->saveConfig(Site::query()->first(), $actor, $this->with($config, $this->src(['map' => ['title' => 'f_s']])));
                $this->fail($actor->type.' 换了字段');
            } catch (\App\Site\Support\SiteException $e) {
                $this->assertSame(422, $e->status);
            }
            app(\App\Site\SiteService::class)->saveConfig(Site::query()->first(), $actor, $config);
        }
        // 没放宽的照常能改
        $ok = $this->with($config, $this->src(['limit' => 2, 'map' => ['title' => 'f_t'], 'filter' => [['field' => 'f_t', 'op' => 'not_empty']], 'sort' => ['field' => 'f_t', 'order' => 'asc']]));
        $ok['pages'][0]['sections'][0]['props']['title'] = '新标题';
        $ok['lead_form']['daily_limit'] = 9;
        $this->saveConfig($ok, 101, self::OTHER)->assertOk();
    }

    public function test_binding_needs_all_rows_not_just_own_rows(): void
    {
        [, $config] = $this->open();
        $this->saveConfig($config)->assertOk();
        $this->noManage = [];   // 能搭建、能维护
        $this->formAccess[self::OTHER] = ['can_read' => true, 'is_super_admin' => false, 'data_scope' => 'manage_own', 'created_by_user_ids' => [self::OTHER]];
        \Illuminate\Support\Facades\Cache::flush();
        $r = $this->saveConfig($this->with($config, $this->src(['column_id' => 9])), 101, self::OTHER)->assertStatus(422);
        $this->assertSame('source_forbidden', $r->json('data.errors.0.code'));
        $this->assertStringContainsString('部分数据', $r->json('data.errors.0.message'));
        $this->saveConfig($this->with($config, $this->src(['limit' => 2])), 101, self::OTHER)->assertOk();   // 已在用的照旧
        $this->formAccess[self::OTHER] = ['can_read' => true, 'is_super_admin' => false, 'data_scope' => 'manage_all', 'created_by_user_ids' => null];
        \Illuminate\Support\Facades\Cache::flush();
        $this->saveConfig($this->with($config, $this->src(['column_id' => 9])), 101, self::OTHER)->assertOk();
    }

    public function test_opening_a_site_with_a_config_is_checked_too(): void
    {
        [, $config] = $this->open();
        DB::table('site_pages')->delete();
        DB::table('sites')->delete();
        $this->postJson('/api/v1/website/site', ['config' => $config], $this->gatewayHeaders(101, self::OTHER))->assertStatus(422)->assertJsonPath('data.errors.0.code', 'source_forbidden');
        $this->assertSame(0, Site::query()->count());
        $this->postJson('/api/v1/website/site', ['config' => $config], $this->gatewayHeaders())->assertStatus(201);
    }

    public function test_hidden_fields_cannot_be_newly_published_but_live_ones_stay(): void
    {
        [, $config] = $this->open();
        $this->hiddenFields = ['f_h'];
        $this->saveConfig($this->with($config, $this->src(['map' => ['title' => 'f_h']])))->assertStatus(422)->assertJsonPath('data.errors.0.code', 'source_hidden');
        $this->hiddenFields = [];
        $this->saveConfig($config)->assertOk();
        $this->publish()->assertStatus(201);

        // 上线以后才在表单里隐藏的：谁来保存、发布都照常，检查里提醒
        $this->hiddenFields = ['f_t'];
        \Illuminate\Support\Facades\Cache::flush();
        $this->saveConfig($config, 101, self::OTHER)->assertOk();
        $this->saveConfig($this->with($config, $this->src(['map' => ['title' => 'f_t', 'body' => 'f_s']])))->assertOk();
        $this->saveConfig($config)->assertOk();
        $c = $this->getJson('/api/v1/website/publish/check', $this->gatewayHeaders())->assertOk();
        $this->assertTrue($c->json('data.ok'));
        $this->assertContains('hidden_public', array_column($c->json('data.problems'), 'code'));
        $this->publish(101, self::OTHER)->assertStatus(201);
        $this->assertStringContainsString('新闻1', (string) file_get_contents($this->live((string) Site::query()->value('slug')).'/index.html'));
    }

    public function test_never_published_source_is_checked_when_publishing(): void
    {
        [, $config] = $this->open();
        $this->saveConfig($config)->assertOk();
        // 发布本补丁之前，没权限的人存下、从没上线过的草稿
        Site::query()->update(['owner_user_id' => self::OTHER]);
        $this->publish(101, self::OTHER)->assertStatus(422)->assertJsonPath('data.errors.0.code', 'source_forbidden');
        $this->publish()->assertStatus(201);
        $this->assertSame(self::OWNER, (int) Site::query()->value('owner_user_id'), '发布的人读得到，负责人自动换过来');
    }

    public function test_owner_is_kept_when_the_new_editor_cannot_read_what_is_live(): void
    {
        [, $config] = $this->open();
        $this->saveConfig($config)->assertOk();
        // 13 能搭建，14 什么都行；负责人 11 一直读得到 → 不换
        $this->saveConfig($this->with($config, $this->src(['column_id' => 9])), 101, 13)->assertOk();
        $this->assertSame(self::OWNER, (int) Site::query()->value('owner_user_id'));
        // 负责人读不到了，操作的人读得到 → 换
        $this->noManage[] = self::OWNER;
        \Illuminate\Support\Facades\Cache::flush();
        $this->saveConfig($config, 101, 13)->assertOk();
        $this->assertSame(13, (int) Site::query()->value('owner_user_id'));
    }

    public function test_drafts_stay_on_versions_published_before_and_go_away_after(): void
    {
        [, $config] = $this->open();
        $this->saveConfig($config)->assertOk();
        $this->publish()->assertStatus(201);
        $status = fn (): array => array_map(fn (HttpRequest $r) => $r->data()['status'] ?? null, $this->queries());
        $this->assertSame(['submitted'], array_values(array_unique($status())));
        $v = SiteVersion::query()->latest('id')->first();
        $this->assertArrayNotHasKey('submitted_only', $v->siteConfig());
        $r = $this->getJson('/api/v1/website/versions/'.$v->version, $this->gatewayHeaders())->assertOk();
        $this->saveConfig($r->json('data.config'))->assertOk();

        $v->update(['config' => $v->siteConfig()]);   // 以前发布的版本
        $this->noManage[] = self::OWNER;
        \Illuminate\Support\Facades\Cache::flush();
        $this->artisan('site:source-audit')->expectsOutputToContain('读不到')->assertExitCode(0);
        $this->noManage = [];
        $n = count($this->queries());
        $this->assertSame(0, app(ContentRefresher::class)->refreshSite(Site::query()->first())['errors']);
        $this->assertSame([null], array_values(array_unique(array_slice($status(), $n))));

        // 自有域名变了要重新生成：以前发布的版本内容不能悄悄变少
        $n = count($this->queries());
        $rerender = app(\App\SiteDomain\Services\Rerender::class);
        $rerender->request((int) Site::query()->value('id'));
        $this->assertSame(1, $rerender->runPending());
        $this->assertSame([null], array_values(array_unique(array_slice($status(), $n))));
    }

    public function test_publishing_works_when_there_are_more_rows_than_shown(): void
    {
        [$site, $config] = $this->open();
        $this->fakePlatform($this->rows(5));
        $this->saveConfig($config)->assertOk();
        $this->publish()->assertStatus(201);
        $r = $this->getJson('/site-api/v1/s/'.Site::query()->value('public_key').'/items?page=home&section=p1&n=2')->assertOk();
        $this->assertSame(5, $r->json('data.total'));
    }

    public function test_covers(): void
    {
        $f = fn (string $field, string $v = '1'): array => ['field' => $field, 'op' => 'eq', 'value' => $v];
        $used = $this->src(['filter' => [$f('pub')], 'sort' => ['field' => 'd', 'order' => 'desc']]);
        $yes = [[], ['limit' => 50], ['map' => ['summary' => 'f_t']], ['map' => []], ['sort' => null], ['sort' => ['field' => 'd', 'order' => 'asc']], ['filter' => [$f('pub'), $f('f_t', '2')]]];
        $no = [['column_id' => 9], ['system_id' => 6], ['map' => ['title' => 'f_h']], ['filter' => []], ['filter' => [$f('pub', '2')]], ['filter' => [$f('pub'), $f('f_h')]], ['sort' => ['field' => 'f_h', 'order' => 'asc']]];
        foreach ($yes as $x) {
            $this->assertTrue(SourceAccess::covers($used, array_replace($used, $x)), json_encode($x));
        }
        foreach ($no as $x) {
            $this->assertFalse(SourceAccess::covers($used, array_replace($used, $x)), json_encode($x));
        }
    }
}
