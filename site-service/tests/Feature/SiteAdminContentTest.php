<?php

namespace Tests\Feature;

use App\SiteContent\ContentKinds;
use App\SiteContent\Provisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** S5 · 内容开通（5 张表单，只调现有 company / forms 接口）与「选已有表单」兜底 */
class SiteAdminContentTest extends TestCase
{
    use RefreshDatabase;
    use SiteAdminSupport;

    /** @var list<string> */
    private array $calls = [];

    private int $seq = 700;

    private bool $failDefinitions = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSiteAdmin();
        Http::preventStrayRequests();
        Http::fake($this->levelStub() + [
            'log.test/*' => Http::response(['ok' => true]),
            'company.test/*' => fn (Request $r) => $this->company($r),
            'forms.test/*' => fn (Request $r) => $this->forms($r),
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSiteAdmin();
        parent::tearDown();
    }

    public function test_kinds_are_well_formed(): void
    {
        $types = ['input_text', 'textarea', 'date_time', 'select', 'radio', 'image_upload', 'attachment', 'rich_text'];
        $this->assertSame(ContentKinds::KEYS, array_keys(ContentKinds::all()));
        foreach (ContentKinds::all() as $kind => $k) {
            $doc = ContentKinds::document($kind);
            $ids = array_column($doc['fieldSchema'], 'id');
            $this->assertSame(count($ids), count(array_unique($ids)), $kind);
            foreach ($doc['fieldSchema'] as $f) {
                $this->assertContains($f['type'], $types);
                $this->assertSame($f['id'], $f['code']);
                $this->assertMatchesRegularExpression('/^f_[a-z_]+$/', $f['id']);
            }
            foreach ($k['slot_map'] as $slot => $fid) {
                $this->assertContains($fid, $ids, "$kind.$slot");
            }
            foreach ($k['filter'] as $flt) {
                $this->assertContains($flt['field'], $ids);
            }
            $this->assertSame(count($ids), $doc['runtimeState']['visibleFieldCount']);
        }
        $this->assertSame(['name', 'phone', 'company', 'email', 'need', 'message', 'source'], array_keys(ContentKinds::all()['leads']['slot_map']));
    }

    public function test_provision_creates_app_and_five_forms_idempotently(): void
    {
        $this->makeSite(5, 'acme-five');
        $state = $this->postJson('/api/v1/website/content/provision', [], $this->tenantHeaders(5, 100))->assertOk()->json('data');
        $this->assertSame('done', $state['provision']['status']);
        foreach ($state['kinds'] as $k) {
            $this->assertNotNull($k['bound'], $k['kind']);
            $this->assertSame('provisioned', $k['bound']['source']);
            $this->assertSame(701, $k['bound']['system_id']);
        }
        $this->assertSame(1, $this->calls('POST /api/v1/system-apps'));
        $this->assertSame(5, $this->calls('POST /api/v1/forms/designer/definitions'));
        $this->assertSame(5, $this->calls('PUT publish'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'company.test') && $r->hasHeader('X-Company-Id', '5')
            && $r->hasHeader('X-User-Id', '100') && $r->hasHeader('X-Internal-Service-Token', 'tok-internal'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/columns') && $r->method() === 'POST' && $r['client_node_id'] === 'site-content-news');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'definitions') && $r['schema']['formSchema']['title'] === '官网线索');

        // 再点一次：不重复建
        $this->postJson('/api/v1/website/content/provision', [], $this->tenantHeaders(5, 100))->assertOk();
        $this->assertSame(1, $this->calls('POST /api/v1/system-apps'));
        $this->assertSame(5, $this->calls('POST /api/v1/forms/designer/definitions'));

        // 别家看不到
        $other = $this->getJson('/api/v1/website/content/forms', $this->tenantHeaders(6))->assertOk()->json('data');
        $this->assertNull($other['kinds'][0]['bound']);
        $this->assertSame('none', $other['provision']['status']);
        // 平台后台详情能看到
        $site = DB::table('sites')->where('company_id', 5)->first();
        $this->getJson('/api/v1/website-admin/sites/'.$site->id, $this->adminHeaders())->assertOk()
            ->assertJsonPath('data.content.provision.status', 'done')->assertJsonPath('data.content.kinds.4.bound.field_map.phone', 'f_phone');
    }

    public function test_partial_failure_then_retry_resumes(): void
    {
        $this->failDefinitions = true;
        $state = $this->postJson('/api/v1/website/content/provision', [], $this->tenantHeaders(5, 100))->assertOk()->json('data');
        $this->assertSame('partial', $state['provision']['status']);
        $this->assertNotNull($state['provision']['error']);
        $this->assertNull($state['kinds'][0]['bound']);

        $this->failDefinitions = false;
        $state = $this->postJson('/api/v1/website/content/provision', [], $this->tenantHeaders(5, 100))->assertOk()->json('data');
        $this->assertSame('done', $state['provision']['status']);
        $this->assertSame(1, $this->calls('POST /api/v1/system-apps'));
        $this->assertSame(5, $this->calls('POST columns'), '栏目只建一次（续建用记下的 id）');
    }

    public function test_bind_existing_form_fallback(): void
    {
        $c = $this->getJson('/api/v1/website/content/candidates', $this->tenantHeaders(5))->assertOk()->json('data.items');
        $this->assertSame([['system_id' => 300, 'system_name' => '已有应用', 'columns' => [['column_id' => 31, 'name' => '新闻表']]]], $c);

        $this->putJson('/api/v1/website/content/forms/news', ['system_id' => 300, 'column_id' => 99], $this->tenantHeaders(5))->assertStatus(422)->assertJsonPath('code', 'CONTENT_FORM_NOT_FOUND');
        $this->putJson('/api/v1/website/content/forms/nope', ['system_id' => 300, 'column_id' => 31], $this->tenantHeaders(5))->assertStatus(404);
        $state = $this->putJson('/api/v1/website/content/forms/news', ['system_id' => 300, 'column_id' => 31], $this->tenantHeaders(5))->assertOk()->json('data');
        $this->assertSame('selected', $state['kinds'][0]['bound']['source']);
        $this->assertSame('新闻表', $state['kinds'][0]['bound']['name']);

        // 一键创建时跳过已选的那类
        $this->postJson('/api/v1/website/content/provision', [], $this->tenantHeaders(5))->assertOk();
        $this->assertSame(4, $this->calls('POST /api/v1/forms/designer/definitions'));
        $this->assertSame(31, DB::table('site_content_bindings')->where('company_id', 5)->where('kind', 'news')->value('column_id'));
    }

    public function test_non_admin_tenant_and_platform_scope(): void
    {
        $this->getJson('/api/v1/website/content/forms', $this->tenantHeaders(5, 200))->assertStatus(403);
        // 平台头不能借企业端路由给别家建表单：企业号只认网关头
        $this->postJson('/api/v1/website/content/provision', ['company_id' => 9], $this->tenantHeaders(5))->assertOk();
        Http::assertNotSent(fn (Request $r) => $r->hasHeader('X-Company-Id', '9'));
    }

    public function test_site_created_listener_without_owner_does_nothing(): void
    {
        config(['site_admin.content_provision_in_tests' => true]);
        $site = $this->makeSite(5, 'acme-five');
        $site->update(['owner_user_id' => 0]);
        app(Provisioner::class)->onSiteCreated($site->refresh(), new \App\Site\Support\SiteActor('platform', 10, 1));
        $this->assertSame(0, $this->calls('POST /api/v1/system-apps'));
    }

    private function calls(string $what): int
    {
        return count(array_filter($this->calls, fn ($c) => $c === $what));
    }

    private function company(Request $r): mixed
    {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        if ($r->method() === 'POST' && $path === '/api/v1/system-apps') {
            $this->calls[] = 'POST /api/v1/system-apps';

            return Http::response(['id' => ++$this->seq], 201);
        }
        if ($r->method() === 'POST' && preg_match('#^/api/v1/system-apps/\d+/columns$#', $path)) {
            $this->calls[] = 'POST columns';

            return Http::response(['id' => ++$this->seq], 201);
        }
        if (str_ends_with($path, '/publish')) {
            $this->calls[] = $r->method() === 'PUT' ? 'PUT publish' : 'GET publish';

            return Http::response($r->method() === 'GET' ? ['id' => 0, 'scopes' => []] : ['ok' => true]);
        }
        if ($r->method() === 'GET' && $path === '/api/v1/system-apps') {
            return Http::response([['id' => 300, 'name' => '已有应用'], ['id' => 301, 'name' => '空应用']]);
        }
        if ($r->method() === 'GET' && $path === '/api/v1/system-apps/300/columns') {
            return Http::response([['id' => 30, 'name' => '分组', 'node_type' => 'group'], ['id' => 31, 'name' => '新闻表', 'node_type' => 'form']]);
        }
        if ($r->method() === 'GET' && preg_match('#^/api/v1/system-apps/\d+/columns$#', $path)) {
            return Http::response([]);
        }

        return Http::response(['message' => 'unexpected '.$path], 404);
    }

    private function forms(Request $r): mixed
    {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        if ($r->method() === 'POST' && $path === '/api/v1/forms/designer/definitions') {
            if ($this->failDefinitions) {
                return Http::response(['message' => '服务忙'], 500);
            }
            $this->calls[] = 'POST /api/v1/forms/designer/definitions';

            return Http::response(['id' => ++$this->seq], 201);
        }

        return Http::response(['data' => []]);
    }
}
