<?php

namespace Tests\Feature;

use App\Support\Jdy2\FormShareSchema;
use App\Support\Jdy2\FormShareService;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * jdy2 G5：聚合页已发布版 + 取数（缺口 5）、表单分享链接（缺口 7）。下游全部 Http::fake。
 */
class Jdy2G5AggregateShareGatewayTest extends TestCase
{
    /** 当前登录人：user_id / company_id */
    private array $me = ['user_id' => 7, 'company_id' => 24];

    /** 每个 (system:column) 的 effective-access */
    private array $access = [];

    private bool $designer = true;

    private bool $requiredMember = false;

    private array $sentToForms = [];

    private array $dfFields = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
            'atomic.data_factory_url' => 'http://df.stub',
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_log.enabled' => false,
            'database.default' => 'g5test',
            'database.connections.g5test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
        ]);
        DB::purge('g5test');
        Schema::dropIfExists('jdy2_form_share_submissions');
        Schema::dropIfExists('jdy2_form_shares');
        (require base_path('database/migrations/2026_12_19_500001_create_jdy2_form_shares_tables.php'))->up();
        $this->dfFields = [
            'flow_id' => 219, 'dataset_name' => '退费统计', 'last_update_time' => '2026-12-18 10:00:00',
            'fields' => [
                ['field_code' => 'c_0', 'field_name' => '申请部门', 'field_type' => 'text'],
                ['field_code' => 'c_1', 'field_name' => '退费金额合计', 'field_type' => 'decimal'],
                ['field_code' => 'c_2', 'field_name' => '没勾选的列', 'field_type' => 'text'],
            ],
            'source_forms' => [['system_id' => 31, 'column_id' => 500]],
            'all_grouped' => true,
        ];
        $this->fake();
    }

    private function fake(): void
    {
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            $path = (string) parse_url($url, PHP_URL_PATH);
            if (str_contains($url, 'users.stub') && str_contains($path, '/auth/me')) {
                return Http::response($this->me + ['username' => 'u'], 200);
            }
            if (str_contains($url, 'company.stub')) {
                $uid = (int) ($request->header('X-User-Id')[0] ?? 0);
                if (preg_match('#/system-apps/(\d+)/columns/(\d+)/publish/effective-access$#', $path, $m)) {
                    $a = $this->access[$m[1].':'.$m[2].':'.$uid] ?? $this->access[$m[1].':'.$m[2]] ?? null;

                    return $a === null ? Http::response(['message' => 'no'], 403) : Http::response($a, 200);
                }
                if (preg_match('#/system-apps/31/columns/689/aggregate/published$#', $path)) {
                    $a = $this->access['31:689'] ?? null;
                    if ($a === null || (empty($a['can_read']) && empty($a['is_super_admin']))) {
                        return Http::response(['message' => '无权查看该聚合页'], 403);
                    }

                    return Http::response(['id' => 140, 'schema' => [
                        'pageType' => 'aggregate', 'source' => ['flowId' => 219], 'selectedFields' => ['申请部门', '退费金额合计'],
                    ] + ($this->access['scope'] ?? [])], 200);
                }
                if (preg_match('#/system-apps/3/columns/88/publish$#', $path)) {
                    return Http::response(['status' => 1], 200);
                }
                if (str_contains($path, '/internal/companies/24/summary')) {
                    return Http::response(['id' => 24, 'status' => 'active'], 200);
                }
                if (str_contains($path, '/companies/me/subscription')) {
                    return Http::response(['readonly' => false], 200);
                }
                if (str_contains($path, '/form-designer/maintain-access')) {
                    return Http::response(['access' => $this->designer ? 'edit' : 'none'], 200);
                }
                if (str_contains($path, '/system-apps/designable')) {
                    return Http::response(['items' => $this->designer ? [['id' => 3]] : []], 200);
                }
            }
            if (str_contains($url, 'df.stub')) {
                if (str_contains($path, '/flows/219/fields')) {
                    return Http::response($this->dfFields, 200);
                }
                if (str_contains($path, '/dashboard-query/rows')) {
                    $codes = $request->data()['field_codes'] ?? [];

                    return Http::response(['items' => [array_intersect_key(['c_0' => '财务部', 'c_1' => 120.5, 'c_2' => 'x'], array_flip($codes))], 'total' => 1, 'page' => 1], 200);
                }
            }
            if (str_contains($url, 'forms.stub')) {
                if ($request->method() === 'GET' && str_contains($path, '/forms/designer/definitions')) {
                    return Http::response(['definition' => ['id' => 900, 'system_id' => 3, 'column_id' => 88], 'schema' => $this->formSchema($this->requiredMember)], 200);
                }
                if ($request->method() === 'POST' && str_ends_with($path, '/forms/instances')) {
                    $this->sentToForms[] = ['headers' => $request->headers(), 'body' => $request->data()];

                    return Http::response(['mongo_instance_id' => str_repeat('a', 24)], 201);
                }
            }

            return Http::response(['message' => 'unexpected '.$url], 599);
        });
    }

    private function formSchema(bool $requiredMember = false): array
    {
        return [
            'formSchema' => ['title' => '访客登记', 'layoutMode' => 'double', 'frontendEvents' => 'alert(1)', 'externalStyle' => 'x'],
            'fieldSchema' => [
                ['id' => 'f1', 'code' => 'name', 'label' => '姓名', 'type' => 'input_text', 'required' => true, 'visible' => true, 'parentId' => null],
                ['id' => 'f2', 'code' => 'owner', 'label' => '接待人', 'type' => 'member_picker', 'required' => $requiredMember, 'visible' => true, 'parentId' => null],
                ['id' => 'f3', 'code' => 'cost', 'label' => '内部成本', 'type' => 'number', 'required' => false, 'visible' => false, 'parentId' => null],
                ['id' => 'f4', 'code' => 'items', 'label' => '明细', 'type' => 'subform', 'required' => false, 'visible' => true, 'parentId' => null],
                ['id' => 'f5', 'code' => 'item_name', 'label' => '物品', 'type' => 'input_text', 'required' => false, 'visible' => true, 'parentId' => 'f4'],
                ['id' => 'f6', 'code' => 'item_file', 'label' => '照片', 'type' => 'image_upload', 'required' => false, 'visible' => true, 'parentId' => 'f4'],
            ],
        ];
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer t', 'Accept' => 'application/json'];
    }

    // ---------------- 聚合页 ----------------

    public function test_aggregate_published_passes_company_answer(): void
    {
        $this->access['31:689'] = ['can_read' => false];
        $this->getJson('/api/v1/system-apps/31/columns/689/aggregate/published', $this->auth())->assertStatus(403);

        $this->access['31:689'] = ['can_read' => true];
        $this->getJson('/api/v1/system-apps/31/columns/689/aggregate/published', $this->auth())
            ->assertOk()->assertJsonPath('schema.source.flowId', 219);
    }

    public function test_aggregate_data_full_access_employee_sees_only_selected_columns(): void
    {
        $this->access['31:689'] = ['can_read' => true];
        $this->access['31:500'] = ['can_read' => true, 'data_scope' => 'manage_all', 'created_by_user_ids' => null];
        $this->dfFields['all_grouped'] = false;
        $r = $this->getJson('/api/v1/system-apps/31/columns/689/aggregate/published/data?page=1&per_page=20', $this->auth())->assertOk();
        $this->assertSame(['申请部门', '退费金额合计'], array_column($r->json('data.columns'), 'name'));
        $this->assertSame([['申请部门' => '财务部', '退费金额合计' => 120.5]], $r->json('data.rows'));
    }

    public function test_aggregate_data_own_scope_employee_sees_grouped_result_but_not_row_level(): void
    {
        $this->access['31:689'] = ['can_read' => true];
        $this->access['31:500'] = ['can_read' => true, 'data_scope' => 'manage_own', 'created_by_user_ids' => [7]];
        $this->getJson('/api/v1/system-apps/31/columns/689/aggregate/published/data', $this->auth())->assertOk()
            ->assertJsonPath('data.rows.0.申请部门', '财务部');

        $this->dfFields['all_grouped'] = false;
        $this->getJson('/api/v1/system-apps/31/columns/689/aggregate/published/data', $this->auth())
            ->assertStatus(403)->assertJsonPath('code', 'AGGREGATE_SOURCE_DENIED');
    }

    public function test_aggregate_data_viewer_scope_and_no_access(): void
    {
        $this->access['31:689'] = ['can_read' => true];
        $this->access['scope'] = ['dataScope' => 'viewer'];
        $this->access['31:500'] = ['can_read' => true, 'data_scope' => 'manage_own', 'created_by_user_ids' => [7]];
        $this->getJson('/api/v1/system-apps/31/columns/689/aggregate/published/data', $this->auth())->assertStatus(403);

        unset($this->access['scope']);
        $this->access['31:689'] = ['can_read' => false];
        $this->getJson('/api/v1/system-apps/31/columns/689/aggregate/published/data', $this->auth())->assertStatus(403);
    }

    public function test_aggregate_data_old_datafactory_only_super_admin(): void
    {
        unset($this->dfFields['source_forms'], $this->dfFields['all_grouped']);
        $this->access['31:689'] = ['can_read' => true];
        $this->getJson('/api/v1/system-apps/31/columns/689/aggregate/published/data', $this->auth())
            ->assertStatus(503)->assertJsonPath('code', 'AGGREGATE_ACCESS_UPDATING');
        $this->access['31:689'] = ['can_read' => true, 'is_super_admin' => true];
        $this->getJson('/api/v1/system-apps/31/columns/689/aggregate/published/data', $this->auth())->assertOk();
    }

    // ---------------- 分享链接：结构过滤 ----------------

    public function test_public_schema_drops_login_only_and_hidden_fields(): void
    {
        $p = FormShareSchema::forPublic($this->formSchema());
        $this->assertSame(['f1', 'f4', 'f5'], array_column($p['schema']['fieldSchema'], 'id'));
        $this->assertArrayNotHasKey('frontendEvents', $p['schema']['formSchema']);
        $this->assertSame([], $p['blocked']);
        $this->assertSame(['name' => true], $p['allowed']['root']);
        $this->assertSame(['f4' => ['item_name' => true]], $p['allowed']['subforms']);

        [$root, $subs] = FormShareSchema::filterValues($p['allowed'], ['name' => '张三', 'owner' => [1], 'cost' => 9], ['f4' => [['item_name' => '伞', 'item_file' => 'x']], 'zz' => [[]]]);
        $this->assertSame(['name' => '张三'], $root);
        $this->assertSame(['f4' => [['item_name' => '伞']]], $subs);

        $this->assertSame(['接待人'], FormShareSchema::forPublic($this->formSchema(true))['blocked']);
    }

    // ---------------- 分享链接：管理 + 匿名 ----------------

    private function createShare(array $body = []): array
    {
        $this->access['3:88'] = ['can_create' => true, 'can_read' => true, 'data_scope' => 'manage_own', 'created_by_user_ids' => [7]];

        return $this->postJson('/api/v1/system-apps/3/columns/88/form-shares', $body, $this->auth())->assertStatus(201)->json();
    }

    public function test_admin_create_requires_designer(): void
    {
        $this->designer = false;
        $this->postJson('/api/v1/system-apps/3/columns/88/form-shares', [], $this->auth())->assertStatus(403);
        $this->designer = true;
        $s = $this->createShare(['max_submissions' => 2]);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $s['token']);
        $this->assertSame('访客登记', $s['form_title']);
        $this->getJson('/api/v1/system-apps/3/columns/88/form-shares', $this->auth())->assertOk()->assertJsonCount(1, 'items');
    }

    public function test_public_show_and_submit_without_login(): void
    {
        $s = $this->createShare();
        $show = $this->getJson('/api/v1/public/form-share/'.$s['token'])->assertOk();
        $this->assertSame('访客登记', $show->json('title'));
        $this->assertSame(['f1', 'f4', 'f5'], array_column($show->json('schema.fieldSchema'), 'id'));

        $this->postJson('/api/v1/public/form-share/'.$s['token'].'/submit', [
            'root_values' => ['name' => '李四', 'owner' => [1]],
            'subform_values' => ['f4' => [['item_name' => '伞']]],
        ], ['X-Company-Id' => '1', 'X-User-Id' => '1'])->assertStatus(201);

        $sent = $this->sentToForms[0];
        $this->assertSame('24', $sent['headers']['X-Company-Id'][0]);
        $this->assertSame('7', $sent['headers']['X-User-Id'][0]);
        $this->assertSame('3', $sent['headers']['X-System-Id'][0]);
        $this->assertSame('share', $sent['headers']['X-Jdy2-Submit-Source'][0]);
        $this->assertSame(['name' => '李四'], (array) $sent['body']['root_values']);
        $this->assertSame(900, $sent['body']['definition_id']);
        $this->assertSame(1, DB::table('jdy2_form_share_submissions')->count());
        $this->assertSame(1, (int) DB::table('jdy2_form_shares')->value('submit_count'));
    }

    public function test_disable_delete_expire_unknown(): void
    {
        $s = $this->createShare();
        $this->patchJson('/api/v1/form-shares/'.$s['id'], ['enabled' => false], $this->auth())->assertOk()->assertJsonPath('status', 'disabled');
        $this->getJson('/api/v1/public/form-share/'.$s['token'])->assertStatus(410)->assertJsonPath('code', 'SHARE_DISABLED');
        $this->postJson('/api/v1/public/form-share/'.$s['token'].'/submit', ['root_values' => ['name' => 'a']])->assertStatus(410);

        $this->patchJson('/api/v1/form-shares/'.$s['id'], ['enabled' => true], $this->auth())->assertOk();
        DB::table('jdy2_form_shares')->update(['expires_at' => date('Y-m-d H:i:s', time() - 5)]);
        $this->getJson('/api/v1/public/form-share/'.$s['token'])->assertStatus(410)->assertJsonPath('code', 'SHARE_EXPIRED');

        $this->deleteJson('/api/v1/form-shares/'.$s['id'], [], $this->auth())->assertOk();
        $this->getJson('/api/v1/public/form-share/'.$s['token'])->assertStatus(404);
        $this->getJson('/api/v1/public/form-share/'.FormShareService::newToken())->assertStatus(404);
        $this->getJson('/api/v1/public/form-share/short')->assertStatus(404);
    }

    public function test_other_company_cannot_manage_share(): void
    {
        $s = $this->createShare();
        $this->me = ['user_id' => 8, 'company_id' => 25];
        \App\Support\Jdy2\GatewayIdentity::flushMemo();
        $other = ['Authorization' => 'Bearer other', 'Accept' => 'application/json'];
        $this->patchJson('/api/v1/form-shares/'.$s['id'], ['enabled' => false], $other)->assertStatus(404);
        $this->deleteJson('/api/v1/form-shares/'.$s['id'], [], $other)->assertStatus(404);
        $this->assertTrue((bool) DB::table('jdy2_form_shares')->value('enabled'));
    }

    public function test_submit_rate_limit_and_quota(): void
    {
        $s = $this->createShare(['max_submissions' => 3]);
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/public/form-share/'.$s['token'].'/submit', ['root_values' => ['name' => 'n'.$i]])->assertStatus(201);
        }
        $this->postJson('/api/v1/public/form-share/'.$s['token'].'/submit', ['root_values' => ['name' => 'x']])->assertStatus(410)->assertJsonPath('code', 'SHARE_FULL');

        $t = $this->createShare();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/public/form-share/'.$t['token'].'/submit', ['root_values' => ['name' => 'm'.$i]])->assertStatus(201);
        }
        $this->postJson('/api/v1/public/form-share/'.$t['token'].'/submit', ['root_values' => ['name' => 'over']])->assertStatus(429);
    }

    public function test_required_login_only_field_blocks_share(): void
    {
        $this->requiredMember = true;
        $this->access['3:88'] = ['can_create' => true];
        $this->postJson('/api/v1/system-apps/3/columns/88/form-shares', [], $this->auth())
            ->assertStatus(422)->assertJsonPath('code', 'SHARE_FORM_NEEDS_LOGIN');
    }

    protected function tearDown(): void
    {
        RateLimiter::clear('x');
        Schema::dropIfExists('jdy2_form_share_submissions');
        Schema::dropIfExists('jdy2_form_shares');
        parent::tearDown();
    }
}
