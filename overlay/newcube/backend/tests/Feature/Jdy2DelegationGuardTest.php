<?php

namespace Tests\Feature;

use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2DelegationAuditSpool;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 合作伙伴 F 包：网关委托闸门 Jdy2DelegationGuard、设计锁 Jdy2DelegationDesignLock、出站委托头（overlay 新增文件）。
 * 跑法（网关目录）：php vendor/bin/phpunit tests/Feature/Jdy2DelegationGuardTest.php
 * 全部 Http::fake：users / company / forms / partner 都是假的，不连库。
 */
class Jdy2DelegationGuardTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 9|delegate-test', 'Accept' => 'application/json'];

    /** @var list<ClientRequest> */
    private array $calls = [];

    /** @var array<string, mixed>|null 委托块；null = 普通会话 */
    private ?array $delegate = null;

    private int $meCompanyId = 12;

    /** @var array<string, mixed>|int partner delegate-context 的 data；int = 直接回这个 HTTP 状态 */
    private array|int $context = [];

    /** @var array<string, mixed>|int design-locks 的 data.locks；int = 状态码 */
    private array|int $locks = [];

    private int $changeStatus = 200;

    /** X2：designer/definitions 的应答状态（非 200 = 读不到定义） */
    private int $definitionStatus = 200;

    /** X2：instances/detail 返回的 root_values；null = 默认样例 */
    private ?array $detailValues = null;

    /** W2：company-service 栏目树 / 栏目列表的应答体（裸数组）；string = 非 JSON 原文 */
    private array|string $columnsTree = [];

    /** W2：company 委托内部口 visible-tree 的 data.tree；int = 直接回这个状态码 */
    private array|int $internalTree = [];

    /** W2：company effective-access 的状态码 */
    private int $effectiveStatus = 200;

    /** 同线上 public/index.php 的启动顺序（见 Jdy2BillingGatewayTest 的说明） */
    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function tearDown(): void
    {
        foreach (['jdy2-dlg-spool-', 'jdy2-dlg-active-'] as $p) {
            $dir = sys_get_temp_dir().'/'.$p.getmypid();
            @array_map('unlink', glob($dir.'/*') ?: []);
            @rmdir($dir);
        }
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        GatewayIdentity::flushMemo();
        Cache::flush();
        $spool = sys_get_temp_dir().'/jdy2-dlg-spool-'.getmypid();
        @array_map('unlink', glob($spool.'/*') ?: []);
        $active = sys_get_temp_dir().'/jdy2-dlg-active-'.getmypid();
        @array_map('unlink', glob($active.'/*') ?: []);
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub',
            'atomic.forms_url' => 'http://forms.stub',
            'atomic.workflow_url' => 'http://workflow.stub',
            'atomic.print_url' => 'http://print.stub',
            'atomic.billing_url' => 'http://billing.stub',
            'atomic.oss_url' => 'http://oss.stub',
            'atomic.billing_enforce' => false,
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_delegation.partner_url' => 'http://partner.stub',
            'jdy2_delegation.partner_internal_token' => 'p-int',
            'jdy2_delegation.spool_dir' => $spool,
            'jdy2_delegation.active_store_dir' => $active,
            'jdy2_guard.internal_service_token' => 'svc-tok',
        ]);
        $this->context = $this->defaultContext();
        $this->fake();
    }

    private function defaultContext(): array
    {
        return [
            'valid' => true, 'delegation_id' => 77, 'delegation_no' => 'WT77', 'status' => 'IN_PROGRESS', 'mode' => 'production',
            'target_company_id' => 12, 'customer_company_id' => 12, 'partner_subject_id' => 5, 'payer_company_id' => 30,
            'scope_version' => 1, 'staff_role' => 'data_operator',
            'scopes' => [
                'data' => ['systems' => [['system_id' => 3, 'columns' => [['column_id' => 31, 'ops' => ['view', 'update']]]]], 'bulk_delete_confirm' => 2],
                'build' => ['systems' => [], 'objects' => []],
                'sensitive_fields' => [['system_id' => 3, 'column_id' => 31, 'field_code' => 'f_mobile', 'mask_rule' => 'mobile']],
            ],
        ];
    }

    private function asDelegate(string $mode = 'production', int $target = 12): void
    {
        $this->delegate = [
            'delegation_id' => 77, 'delegation_no' => 'WT77', 'real_user_id' => 5, 'partner_subject_id' => 5,
            'target_company_id' => $target, 'mode' => $mode, 'role' => 'data_operator', 'scope_version' => 1,
        ];
        if (is_array($this->context)) {
            $this->context['mode'] = $mode;
        }
    }

    private bool $faked = false;

    /**
     * 只注册一次：应答闭包每次都读 $this 上的当前状态，所以改状态后不用重注册。
     * 不能用 Http::swap 换新工厂——那样会把各 Provider 在 boot 时挂上的 globalRequestMiddleware（出站委托头、内部口令）一起丢掉。
     */
    private function fake(): void
    {
        if ($this->faked) {
            return;
        }
        $this->faked = true;
        Http::fake(function (ClientRequest $request) {
            $this->calls[] = $request;
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                $me = ['user_id' => 5, 'company_id' => $this->meCompanyId, 'username' => 'u', 'identity' => '企业成员', 'company_status' => 'active'];
                if ($this->delegate !== null) {
                    $me['delegate'] = $this->delegate;
                }

                return Http::response($me, 200);
            }
            if (str_contains($url, 'partner.stub/api/v1/internal/partner/delegate-context')) {
                return is_int($this->context) ? Http::response(['code' => 'ERR'], $this->context) : Http::response(['code' => 'OK', 'data' => $this->context], 200);
            }
            if (str_contains($url, 'partner.stub/api/v1/internal/partner/design-locks')) {
                return is_int($this->locks) ? Http::response(['code' => 'ERR'], $this->locks) : Http::response(['code' => 'OK', 'data' => ['locks' => $this->locks]], 200);
            }
            if (str_contains($url, 'partner.stub/api/v1/internal/partner/data-changes')) {
                return Http::response(['code' => 'OK', 'data' => ['id' => 501]], $this->changeStatus);
            }
            if (str_contains($url, 'partner.stub')) {
                return Http::response(['code' => 'OK', 'data' => []], 200);
            }
            if (str_contains($url, '/internal/jdy2/forms/definition-scope')) {
                $def = (int) ($request->data()['definition_id'] ?? 0);

                return Http::response($def === 900 ? ['system_id' => 3, 'column_id' => 31] : ['system_id' => 3, 'column_id' => 32], 200);
            }
            if (str_contains($url, 'forms.stub/api/v1/forms/designer/data-sources/display-fields')) {
                return Http::response(['fields' => [['field_code' => 'f_name']]], 200);
            }
            if (str_contains($url, 'forms.stub/api/v1/forms/designer/data-sources')) {
                return Http::response(['items' => [
                    ['column_id' => 31, 'name' => '客户台账', 'definition_id' => 900],
                    ['column_id' => 32, 'name' => '范围外栏目', 'definition_id' => 901],
                    ['name' => '认不出栏目的条目'],
                ]], 200);
            }
            if (str_contains($url, 'oss.stub')) {
                if (str_contains($url, '/owner')) {
                    return Http::response(['found' => true, 'enterprise_id' => $this->meCompanyId, 'trashed' => false], 200);
                }
                if (str_ends_with(parse_url($url, PHP_URL_PATH) ?? '', '/oss/files') && $request->method() === 'POST') {
                    return Http::response(['id' => 7001, 'name' => 'a.png'], 201);
                }

                return Http::response(['id' => 1, 'access_url' => 'http://x/y'], 200);
            }
            if (str_contains($url, 'forms.stub/api/v1/forms/designer/definitions')) {
                // X2：表单定义里的字段类型（附件 / 图片字段才收集文件 id）；definitionStatus 非 200 时模拟读不到定义
                if ($this->definitionStatus !== 200) {
                    return Http::response(['message' => 'down'], $this->definitionStatus);
                }

                return Http::response(['definition' => ['id' => 900, 'system_id' => 3, 'column_id' => 31], 'schema' => ['fieldSchema' => [
                    ['id' => 'fld_1', 'code' => 'f_mobile', 'type' => 'input_text'],
                    ['id' => 'fld_2', 'code' => 'f_name', 'type' => 'input_text'],
                    ['id' => 'fld_3', 'code' => 'f_files', 'type' => 'attachment'],
                    ['id' => 'fld_4', 'code' => 'f_pics', 'type' => 'image_upload'],
                    ['id' => 'fld_5', 'code' => 'f_note', 'type' => 'textarea'],
                    ['id' => 'fld_6', 'code' => 'f_secret_files', 'type' => 'attachment'],
                ]]], 200);
            }
            if (str_contains($url, 'forms.stub/api/v1/forms/instances/detail')) {
                if ($this->detailValues !== null) {
                    return Http::response(['mongo_instance_id' => str_repeat('a', 24), 'updated_at' => '2026-12-08 10:00:00', 'root_values' => $this->detailValues], 200);
                }
                return Http::response(['mongo_instance_id' => str_repeat('a', 24), 'updated_at' => '2026-12-08 10:00:00',
                    'root_values' => ['f_mobile' => '13812345678', 'f_name' => '张三', 'f_files' => [['id' => 6001, 'name' => '合同.pdf', 'url' => 'http://x/1']]]], 200);
            }
            if (str_contains($url, 'forms.stub/api/v1/forms/instances')) {
                return Http::response(['mongo_instance_id' => str_repeat('a', 24), 'root_values' => ['f_mobile' => '13812345678']], 200);
            }
            if (str_contains($url, '/publish/effective-access')) {
                if ($this->effectiveStatus !== 200) {
                    return Http::response(['code' => 'DELEGATE_OUT_OF_SCOPE', 'message' => '该栏目不在委托范围内'], $this->effectiveStatus);
                }

                return Http::response(['can_create' => false, 'can_read' => false, 'can_mutate' => false, 'data_scope' => 'manage_own', 'created_by_user_ids' => [5]], 200);
            }
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => false, 'readonly' => false, 'status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub/api/v1/internal/jdy2/delegate/visible-tree')) {
                return is_int($this->internalTree) ? Http::response(['code' => 'ERR'], $this->internalTree)
                    : Http::response(['code' => 'OK', 'message' => 'ok', 'data' => ['tree' => $this->internalTree]], 200);
            }
            if (preg_match('#company\.stub/api/v1/system-apps/\d+/columns(/tree|/visible-tree)?(\?|$)#', $url) === 1) {
                return is_string($this->columnsTree) ? Http::response($this->columnsTree, 200, ['Content-Type' => 'text/html'])
                    : Http::response($this->columnsTree, 200);
            }
            if (str_contains($url, 'company.stub/api/v1/system-apps/designable')) {
                // C 包 Jdy2FormsDesignerSourceGuard 查「能设计的应用」（影子成员在 company-service 里已被裁到委托范围）
                return Http::response(['items' => [['id' => 3], ['id' => 4]]], 200);
            }
            if (str_contains($url, 'company.stub/api/v1/system-apps')) {
                return Http::response(['data' => [['id' => 3, 'name' => 'A'], ['id' => 4, 'name' => 'B']]], 200);
            }
            if (str_contains($url, 'company.stub/api/v1/admin-perm/effective')) {
                return Http::response(['permission_level' => 'employee', 'perm_keys' => []], 200);
            }
            if (str_contains($url, 'company.stub') || str_contains($url, 'workflow.stub') || str_contains($url, 'print.stub')) {
                return Http::response(['ok' => true, 'is_platform' => false], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    /** @return list<ClientRequest> */
    private function callsTo(string $needle): array
    {
        return array_values(array_filter($this->calls, static fn (ClientRequest $r) => str_contains($r->url(), $needle)));
    }

    // ------------------------------------------------------------------ 普通会话

    public function test_normal_session_unaffected_and_forged_delegate_headers_stripped(): void
    {
        $this->withHeaders(self::AUTH + ['X-Delegate-Id' => '77', 'X-Real-User-Id' => '1', 'X-Delegate-Payer-Company-Id' => '99'])
            ->getJson('/api/v1/system-apps')->assertOk();

        $this->assertSame([], $this->callsTo('partner.stub'), '普通会话不该问 partner');
        foreach ($this->callsTo('company.stub/api/v1/system-apps') as $r) {
            $this->assertFalse($r->hasHeader('X-Delegate-Id'));
            $this->assertFalse($r->hasHeader('X-Real-User-Id'));
            $this->assertFalse($r->hasHeader('X-Delegate-Payer-Company-Id'));
        }
        $this->assertSame([], Jdy2DelegationAuditSpool::readyFiles('audit', true), '普通会话不写委托审计');
    }

    // ------------------------------------------------------------------ 身份 / 上下文

    public function test_cross_company_token_is_rejected(): void
    {
        $this->asDelegate('production', 99); // token 的企业 12 ≠ 委托目标 99
        $this->fake();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertStatus(403)->assertJson(['code' => 'DELEGATION_CONTEXT_MISMATCH']);
    }

    public function test_context_target_mismatch_is_rejected(): void
    {
        $this->asDelegate();
        $this->context['target_company_id'] = 13;
        $this->fake();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertStatus(403)->assertJson(['code' => 'DELEGATION_CONTEXT_MISMATCH']);
    }

    public function test_partner_unavailable_fails_closed(): void
    {
        $this->asDelegate();
        $this->context = 500;
        $this->fake();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertStatus(503)->assertJson(['code' => 'DELEGATION_CONTEXT_UNAVAILABLE']);
        $this->assertSame([], $this->callsTo('company.stub/api/v1/system-apps'), '上下文拿不到时不往下游送');
    }

    public function test_revoked_delegation_is_401(): void
    {
        $this->asDelegate();
        $this->context = ['valid' => false, 'reason' => 'TERMINATED'];
        $this->fake();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertStatus(401)->assertJson(['code' => 'DELEGATION_INVALID']);
    }

    public function test_context_is_cached(): void
    {
        $this->asDelegate();
        $this->fake();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertOk();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertOk();
        $this->assertCount(1, $this->callsTo('delegate-context'));
    }

    // ------------------------------------------------------------------ 路由白名单 / 黑名单

    public function test_blacklisted_routes_are_denied(): void
    {
        $this->asDelegate();
        $this->fake();
        foreach ([
            ['GET', '/api/v1/admin-perm/domains'],
            ['GET', '/api/v1/member-menu-grants/catalog'],
            ['GET', '/api/v1/billing/wallet'],
            ['GET', '/api/v1/partner/me'],
            ['GET', '/api/v1/company-cert/me'],
            ['POST', '/api/v1/org/members'],
            ['POST', '/api/v1/auth/change-password'],
            ['POST', '/api/v1/auth/delegate/exchange'],
            ['DELETE', '/api/v1/system-apps/3'],
            ['PUT', '/api/v1/system-apps/3/access-members'],
            ['POST', '/api/v1/approval-runtime/start'],
            ['GET', '/api/v1/users'],
            ['POST', '/api/v1/forms/designer/definitions'],
            ['GET', '/api/v1/data-factory/flows'],
            ['GET', '/api/v1/ai-generator/tools'],
        ] as [$m, $u]) {
            $res = $this->withHeaders(self::AUTH)->json($m, $u, []);
            if ($res->status() === 404 && $u === '/api/v1/users') {
                continue; // A 包的平台路由守卫（JDY2_GW_USERS_API 未开）先回了 404，同样到不了下游
            }
            $this->assertSame(403, $res->status(), "$m $u");
            $this->assertContains($res->json('code'), ['DELEGATION_ROUTE_FORBIDDEN', 'DELEGATION_SCOPE_DENIED'], "$m $u");
        }
    }

    public function test_exports_are_denied(): void
    {
        $this->asDelegate('sandbox');
        $this->fake();
        foreach ([['POST', '/api/v1/print-templates/5/export'], ['POST', '/api/v1/print-templates/5/export-batch'], ['GET', '/api/v1/data-factory/flows/1/download']] as [$m, $u]) {
            $this->withHeaders(self::AUTH)->json($m, $u, [])->assertStatus(403)->assertJson(['code' => 'DELEGATION_EXPORT_FORBIDDEN']);
        }
    }

    public function test_out_of_scope_system_denied_and_list_trimmed(): void
    {
        $this->asDelegate();
        $this->fake();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps/4')->assertStatus(403)->assertJson(['code' => 'DELEGATION_SCOPE_DENIED']);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps/4/columns/tree')->assertStatus(403);
        $res = $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertOk();
        $this->assertSame([3], array_column((array) $res->json('data'), 'id'));
        // 出站带委托头（company-service 据此按范围裁剪）
        $r = $this->callsTo('company.stub/api/v1/system-apps')[0];
        $this->assertSame(['77'], $r->header('X-Delegate-Id'));
        $this->assertSame(['5'], $r->header('X-Real-User-Id'));
        $this->assertSame(['30'], $r->header('X-Delegate-Payer-Company-Id'));
        $this->assertNotEmpty(Jdy2DelegationAuditSpool::readyFiles('audit', true), '委托请求写审计');
    }

    // ------------------------------------------------------------------ 表单数据

    public function test_form_instance_out_of_scope_column_denied(): void
    {
        $this->asDelegate();
        $this->fake();
        // definition 901 实际属于栏目 32（不在范围），请求里谎称 31 也没用
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/instances/detail?definition_id=901&mongo_instance_id='.str_repeat('a', 24).'&system_id=3&column_id=31')
            ->assertStatus(403)->assertJson(['code' => 'DELEGATION_SCOPE_DENIED']);
        $this->assertSame([], $this->callsTo('forms.stub/api/v1/forms/instances/detail'));
    }

    public function test_op_not_granted_denied(): void
    {
        $this->asDelegate();
        $this->fake();
        $this->withHeaders(self::AUTH)->deleteJson('/api/v1/forms/instances', ['definition_id' => 900, 'mongo_instance_id' => str_repeat('a', 24)])
            ->assertStatus(403)->assertJson(['code' => 'DELEGATION_SCOPE_DENIED']);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances', ['definition_id' => 900, 'submit_mode' => 'draft', 'root_values' => []])
            ->assertStatus(403);
    }

    public function test_in_scope_read_rewrites_form_headers_and_masks(): void
    {
        $this->asDelegate();
        $this->fake();
        $res = $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/instances/detail?definition_id=900&mongo_instance_id='.str_repeat('a', 24))->assertOk();
        $this->assertSame('138****5678', $res->json('root_values.f_mobile'));
        $this->assertSame('张三', $res->json('root_values.f_name'));

        $r = $this->callsTo('forms.stub/api/v1/forms/instances/detail');
        $r = end($r);
        $this->assertSame(['1'], $r->header('X-Form-Access-Enforce'));
        $this->assertSame(['manage_all'], $r->header('X-Form-Data-Scope'));
        $this->assertSame(['*'], $r->header('X-Form-Created-By-In'));
        $this->assertSame(['1'], $r->header('X-Form-Can-Read'));
        $this->assertSame(['0'], $r->header('X-Form-Can-Create'));
        $this->assertSame(['1'], $r->header('X-Form-Can-Mutate'));
        $this->assertSame(['0'], $r->header('X-Form-Is-Super-Admin'));
    }

    public function test_sensitive_filter_only_eq(): void
    {
        $this->asDelegate();
        $this->fake();
        $body = ['definition_id' => 900, 'system_id' => 3, 'column_id' => 31, 'filters' => [['fieldId' => 'f_mobile', 'operator' => 'contains', 'value' => '138']]];
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances/query', $body)->assertStatus(422)->assertJson(['code' => 'DELEGATION_SENSITIVE_FILTER']);
        $body['filters'][0]['operator'] = 'eq';
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances/query', $body)->assertOk();
        $body = ['definition_id' => 900, 'system_id' => 3, 'column_id' => 31, 'keyword' => '138'];
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances/query', $body)->assertStatus(422);
    }

    public function test_write_is_refused_when_change_log_fails(): void
    {
        $this->asDelegate();
        $this->changeStatus = 500;
        $this->fake();
        $this->withHeaders(self::AUTH)->patchJson('/api/v1/forms/instances', [
            'definition_id' => 900, 'mongo_instance_id' => str_repeat('a', 24), 'root_values' => ['f_name' => '李四'],
        ])->assertStatus(503)->assertJson(['code' => 'DELEGATION_CHANGE_LOG_UNAVAILABLE']);
        foreach ($this->callsTo('forms.stub/api/v1/forms/instances') as $r) {
            $this->assertNotSame('PATCH', $r->method(), '账本写不进去时不能真的去改数据');
        }
    }

    public function test_write_records_before_and_after_images(): void
    {
        $this->asDelegate();
        $this->fake();
        $this->withHeaders(self::AUTH)->patchJson('/api/v1/forms/instances', [
            'definition_id' => 900, 'mongo_instance_id' => str_repeat('a', 24), 'root_values' => ['f_name' => '李四'],
        ])->assertOk();

        $posts = array_values(array_filter($this->callsTo('partner.stub/api/v1/internal/partner/data-changes'), static fn ($r) => $r->method() === 'POST'));
        $this->assertCount(1, $posts);
        $this->assertSame('update', $posts[0]->data()['op']);
        $this->assertSame('13812345678', $posts[0]->data()['before']['root_values']['f_mobile'], '账本里存原值（回滚要用），不打码');
        $this->assertSame(['p-int'], $posts[0]->header('X-Partner-Internal-Token'));
        $puts = array_values(array_filter($this->callsTo('data-changes/501'), static fn ($r) => $r->method() === 'PUT'));
        $this->assertCount(1, $puts);
        $this->assertSame('applied', $puts[0]->data()['status']);
        $patch = array_values(array_filter($this->callsTo('forms.stub/api/v1/forms/instances'), static fn ($r) => $r->method() === 'PATCH'));
        $this->assertCount(1, $patch);
    }

    public function test_bulk_delete_threshold(): void
    {
        $this->asDelegate();
        $this->context['scopes']['data']['systems'][0]['columns'][0]['ops'] = ['view', 'delete'];
        $this->fake();
        $body = ['definition_id' => 900, 'mongo_instance_id' => str_repeat('a', 24)];
        $this->withHeaders(self::AUTH)->deleteJson('/api/v1/forms/instances', $body)->assertOk();
        $this->withHeaders(self::AUTH)->deleteJson('/api/v1/forms/instances', $body)->assertOk();
        $this->withHeaders(self::AUTH)->deleteJson('/api/v1/forms/instances', $body)->assertStatus(409)->assertJson(['code' => 'DELEGATION_BULK_DELETE_CONFIRM_REQUIRED']);
    }

    public function test_sandbox_reference_only_system_not_writable(): void
    {
        $this->asDelegate('sandbox');
        $this->context['scopes']['build']['systems'] = [['system_id' => 8, 'mode' => 'reference_only']];
        $this->fake();
        $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/8', ['name' => 'x'])->assertStatus(403)->assertJson(['code' => 'DELEGATION_SCOPE_DENIED']);
    }

    // ------------------------------------------------------------------ 审计投递

    public function test_audit_flush_posts_and_keeps_on_failure(): void
    {
        $this->asDelegate();
        $this->fake();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertOk();
        Artisan::call('jdy2:delegation-audit-flush', ['--all' => true]);
        $ingest = $this->callsTo('audit/ingest');
        $this->assertCount(1, $ingest);
        $this->assertSame(77, $ingest[0]->data()['items'][0]['delegation_id']);
        $this->assertSame([], Jdy2DelegationAuditSpool::readyFiles('audit', true));
    }

    // ------------------------------------------------------------------ 设计锁

    public function test_design_lock_423_for_normal_user_and_cached(): void
    {
        $this->locks = [['system_id' => 3, 'delegation_id' => 77, 'delegation_no' => 'WT77', 'expected_end_at' => '2026-12-31']];
        $this->fake();
        $this->withHeaders(self::AUTH)->postJson('/api/v1/approval-flows', ['system_id' => 3])
            ->assertStatus(423)->assertJson(['code' => 'DESIGN_LOCKED_BY_DELEGATION', 'data' => ['delegation_id' => 77, 'system_ids' => [3]]]);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/designer/definitions', ['system_id' => 3, 'column_id' => 1, 'schema' => []])->assertStatus(423);
        $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/3/columns/9/name', ['name' => 'x'])->assertStatus(423);
        $this->assertCount(1, $this->callsTo('design-locks'), '30 秒内只问一次');

        // 没锁的系统、读接口照常
        $res = $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/4/columns/9/name', ['name' => 'x']);
        $this->assertNotSame(423, $res->status());
        $res = $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps/3/columns/tree');
        $this->assertNotSame(423, $res->status());
    }

    public function test_design_lock_fail_open_without_any_copy(): void
    {
        $this->locks = 500;
        $this->fake();
        $res = $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/3/columns/9/name', ['name' => 'x']);
        $this->assertNotSame(423, $res->status());
    }

    public function test_design_lock_uses_last_known_copy_when_partner_down(): void
    {
        $this->locks = [['system_id' => 3, 'delegation_id' => 77]];
        $this->fake();
        $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/3/columns/9/name', ['name' => 'x'])->assertStatus(423);
        Cache::forget('jdy2:dlg:locks:12'); // 新鲜缓存过期
        $this->locks = 500;
        $this->fake();
        $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/3/columns/9/name', ['name' => 'x'])->assertStatus(423);
    }

    // ------------------------------------------------------------------ 总控补充：设计锁 fail-closed、发布类写、数据源 / 文件归属、菜单裁剪

    public function test_design_lock_fails_closed_for_company_with_active_delegation(): void
    {
        $this->locks = 500;
        $this->fake();
        // 与委托无关的企业：照旧放行（不因 partner 宕机全平台不能改表单）
        $res = $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/3/columns/9/name', ['name' => 'x']);
        $this->assertNotContains($res->status(), [423, 503]);

        // 这家企业来过一个有效的生产委托请求 → 网关记住「有生效委托」
        $this->asDelegate();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertOk();
        $this->delegate = null;
        $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/3/columns/9/name', ['name' => 'x'])
            ->assertStatus(503)->assertJson(['code' => 'DESIGN_LOCK_UNKNOWN']);
        // 读接口、表单数据不受影响
        $this->assertNotSame(503, $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps/3/columns/tree')->status());

        // 别的企业仍放行
        $this->meCompanyId = 13;
        $res = $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/3/columns/9/name', ['name' => 'x']);
        $this->assertNotContains($res->status(), [423, 503]);
    }

    public function test_design_lock_fails_closed_for_delegate_token_when_unknown(): void
    {
        $this->locks = 500;
        $this->meCompanyId = 40;
        $this->asDelegate('sandbox', 40);
        $this->context['target_company_id'] = 40;
        $this->context['scopes']['build']['systems'] = [['system_id' => 8, 'mode' => 'modify']];
        $this->fake();
        $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/8/columns/9/name', ['name' => 'x'])
            ->assertStatus(503)->assertJson(['code' => 'DESIGN_LOCK_UNKNOWN']);
        // 锁清单拿得到且为空：正常放行
        $this->locks = [];
        Cache::forget('jdy2:dlg:locks:40');
        $res = $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/8/columns/9/name', ['name' => 'x']);
        $this->assertNotContains($res->status(), [423, 503]);
    }

    public function test_publish_and_access_member_writes_are_design_locked(): void
    {
        $this->locks = [['system_id' => 3, 'delegation_id' => 77, 'delegation_no' => 'WT77']];
        $this->fake();
        $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/3/columns/9/publish', ['data_scope' => 'all'])->assertStatus(423);
        $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/3/access-members', ['members' => []])->assertStatus(423);
        $this->assertNotSame(423, $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps/3/columns/9/publish')->status());
        $this->assertNotSame(423, $this->withHeaders(self::AUTH)->postJson('/api/v1/system-apps/3/columns/9/dashboard/runtime-query', [])->status());
        $res = $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/4/columns/9/publish', ['data_scope' => 'all']);
        $this->assertNotSame(423, $res->status());
    }

    public function test_data_sources_trimmed_and_display_fields_checked_by_real_column(): void
    {
        $this->asDelegate();
        $this->fake();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/designer/data-sources?system_id=4')->assertStatus(403);
        $res = $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/designer/data-sources?system_id=3')->assertOk();
        $this->assertSame([31], array_column((array) $res->json('items'), 'column_id'));

        // definition 901 实际属于栏目 32（范围外），谎称 31 也不行
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/designer/data-sources/display-fields?definition_id=901&system_id=3&column_id=31')
            ->assertStatus(403)->assertJson(['code' => 'DELEGATION_SCOPE_DENIED']);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/designer/data-sources/display-fields?definition_id=901')->assertStatus(403);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/designer/data-sources/display-fields?system_id=3&column_id=32')->assertStatus(403);
        // 参数不够判断 → 拒绝
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/designer/data-sources/display-fields?system_id=3')->assertStatus(403);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/designer/data-sources/display-fields?definition_id=900')->assertOk();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/designer/data-sources/display-fields?system_id=3&column_id=31')->assertOk();
    }

    public function test_oss_files_only_seen_or_uploaded_by_delegation(): void
    {
        $this->asDelegate();
        $this->fake();
        // 枚举文件 id：没见过的一律拒绝
        foreach (['/api/v1/oss/files/6001', '/api/v1/oss/files/6001/raw'] as $u) {
            $this->withHeaders(self::AUTH)->getJson($u)->assertStatus(403)->assertJson(['code' => 'DELEGATION_SCOPE_DENIED']);
        }
        $this->withHeaders(self::AUTH)->postJson('/api/v1/oss/files/6001/temporary-url', [])->assertStatus(403);
        // 在范围内的表单里见过 → 可以打开
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/instances/detail?definition_id=900&mongo_instance_id='.str_repeat('a', 24))->assertOk();
        $res = $this->withHeaders(self::AUTH)->getJson('/api/v1/oss/files/6001');
        $this->assertNotSame('DELEGATION_SCOPE_DENIED', $res->json('code'));
        $this->withHeaders(self::AUTH)->getJson('/api/v1/oss/files/6002')->assertStatus(403);
        // 其他委托单的名单互不相通
        $this->assertFalse(\App\Support\Jdy2\Jdy2DelegationFiles::allows(78, 6001));
        // 沙箱模式不受此限（沙箱企业里只有克隆数据）
        \App\Support\Jdy2\Jdy2DelegationFiles::remember(77, [7001]);
        $this->assertTrue(\App\Support\Jdy2\Jdy2DelegationFiles::allows(77, 7001));
        // 只认附件 / 图片字段的值，自由文本里的 /oss/files/N、普通对象都不算
        $keys = ['f_files' => true, 'fld_3' => true];
        $this->assertSame([6001], \App\Support\Jdy2\Jdy2DelegationFiles::harvest(['f_files' => [['id' => 6001, 'url' => 'u']], 'b' => 'see /api/v1/oss/files/9/raw', 'c' => ['id' => 5, 'url' => 'x', 'name' => 'y']], $keys));
        $this->assertSame([], \App\Support\Jdy2\Jdy2DelegationFiles::harvest(['f_files' => [['id' => 6001]]], $keys, ['f_files' => true]));
    }

    /** X2 / R1 P1-1：在文本字段里写 /oss/files/N（或像文件的对象）再读回来，不能把 N 加进名单 */
    public function test_text_field_oss_path_does_not_unlock_file(): void
    {
        $this->asDelegate();
        $this->context['scopes']['data']['systems'][0]['columns'][0]['ops'] = ['view', 'update'];
        $this->detailValues = [
            'f_name' => '见 /api/v1/oss/files/123/raw',
            'f_note' => '/oss/files/124 /oss/files/125',
            'f_mobile' => [['id' => 126, 'name' => 'x.pdf', 'url' => 'http://x']],
            'f_files' => [['id' => 6001, 'name' => '合同.pdf', 'url' => 'http://x/1']],
            'f_secret_files' => [['id' => 6009, 'name' => '身份证.jpg', 'url' => 'http://x/9']],
            'subform_x' => [['f_pics' => [['id' => 6100, 'name' => 'a.png']], 'f_note' => '/oss/files/127']],
        ];
        $this->context['scopes']['sensitive_fields'][] = ['system_id' => 3, 'column_id' => 31, 'field_code' => 'f_secret_files', 'mask_rule' => 'full'];
        $this->fake();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/instances/detail?definition_id=900&mongo_instance_id='.str_repeat('a', 24))->assertOk();
        foreach ([123, 124, 125, 126, 127] as $fid) {
            $this->withHeaders(self::AUTH)->getJson("/api/v1/oss/files/$fid/raw")->assertStatus(403)->assertJson(['code' => 'DELEGATION_SCOPE_DENIED']);
        }
        // 敏感字段（打码）里的附件也不放
        $this->withHeaders(self::AUTH)->getJson('/api/v1/oss/files/6009')->assertStatus(403);
        // 真正的附件 / 图片字段（含子表行）照常可开
        foreach ([6001, 6100] as $fid) {
            $this->assertNotSame('DELEGATION_SCOPE_DENIED', $this->withHeaders(self::AUTH)->getJson("/api/v1/oss/files/$fid")->json('code'));
        }
    }

    /** X2：写附件字段时塞进没见过的文件 id → 拒绝；写响应不收集；读不到定义时带附件的写不放行 */
    public function test_attachment_write_cannot_smuggle_foreign_file_ids(): void
    {
        $this->asDelegate();
        $this->fake();
        $body = ['definition_id' => 900, 'mongo_instance_id' => str_repeat('a', 24), 'root_values' => ['f_files' => [['id' => 555, 'name' => 'x']]]];
        $this->withHeaders(self::AUTH)->patchJson('/api/v1/forms/instances', $body)->assertStatus(403)->assertJson(['code' => 'DELEGATION_SCOPE_DENIED']);
        $this->assertSame([], array_values(array_filter($this->callsTo('forms.stub/api/v1/forms/instances'), static fn ($r) => $r->method() === 'PATCH')));
        $this->assertFalse(\App\Support\Jdy2\Jdy2DelegationFiles::allows(77, 555));
        // 自己上传的（POST oss/files 的应答 id 会进名单，见 test_oss_files_only_seen_or_uploaded_by_delegation）可以写进附件字段
        \App\Support\Jdy2\Jdy2DelegationFiles::remember(77, [7001]);
        $body['root_values']['f_files'] = [['id' => 7001, 'name' => 'a.png']];
        $this->withHeaders(self::AUTH)->patchJson('/api/v1/forms/instances', $body)->assertOk();
        // 写文本字段不受影响；写操作的应答 / 后镜像（detail 里带 6001）都不进名单
        $this->withHeaders(self::AUTH)->patchJson('/api/v1/forms/instances', ['definition_id' => 900, 'mongo_instance_id' => str_repeat('a', 24), 'root_values' => ['f_name' => '/oss/files/6001']])->assertOk();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/oss/files/6001')->assertStatus(403);
        // 读不到表单定义：带附件的写 503，纯文本写照常
        \Illuminate\Support\Facades\Cache::flush();
        $this->definitionStatus = 500;
        $this->withHeaders(self::AUTH)->patchJson('/api/v1/forms/instances', $body)->assertStatus(503)->assertJson(['code' => 'DELEGATION_FILE_CHECK_UNAVAILABLE']);
        $this->withHeaders(self::AUTH)->patchJson('/api/v1/forms/instances', ['definition_id' => 900, 'mongo_instance_id' => str_repeat('a', 24), 'root_values' => ['f_name' => 'x']])->assertOk();
    }

    public function test_users_menu_trimmed_for_delegate_session(): void
    {
        $menus = [
            ['routeKey' => 'home'],
            ['routeKey' => 'cube', 'children' => [['routeKey' => 'cube_system-manage'], ['routeKey' => 'cube_new-upstream']]],
            ['routeKey' => 'org-permission', 'children' => [['routeKey' => 'org-permission_internal-org']]],
            ['routeKey' => 'basic-settings', 'children' => [['routeKey' => 'basic-settings_cube-system'], ['routeKey' => 'basic-settings_data-factory'], ['routeKey' => 'basic-settings_message-push']]],
            ['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_package-config']]],
            ['routeKey' => 'service-provider', 'children' => [['routeKey' => 'service-provider_directory']]],
            ['routeKey' => 'partner-center', 'children' => [['routeKey' => 'partner-center_overview']]],
            ['routeKey' => 'ai-studio'],
            ['routeKey' => 'user-center'],
        ];
        $mw = new \App\Http\Middleware\Jdy2DelegationMenu();
        $keys = static fn (array $list) => array_map(static fn ($m) => $m['routeKey'].(isset($m['children']) ? '['.implode(',', array_column($m['children'], 'routeKey')).']' : ''), $list);

        // 数据维护（生产）：只剩首页与系统工作台
        $prod = \App\Http\Middleware\Jdy2DelegationMenu::trim($menus, \App\Http\Middleware\Jdy2DelegationMenu::allowed(['mode' => 'production', 'scopes' => []]));
        $this->assertSame(['home', 'cube[cube_system-manage]'], $keys($prod));
        // W2 / F §5-26：上游新增的 cube_xxx 不再按前缀放行，白名单外的都裁掉并报出来（记日志）
        $dropped = [];
        \App\Http\Middleware\Jdy2DelegationMenu::trim($menus, \App\Http\Middleware\Jdy2DelegationMenu::allowed(['mode' => 'production', 'scopes' => []]), $dropped);
        $this->assertContains('cube_new-upstream', $dropped);
        $this->assertContains('platform-manage_package-config', $dropped);
        $this->assertNotContains('cube_system-manage', $dropped);
        // 运维追加的白名单
        config(['jdy2_delegation.menu_extra_keys' => 'cube_new-upstream']);
        $extra = \App\Http\Middleware\Jdy2DelegationMenu::trim($menus, \App\Http\Middleware\Jdy2DelegationMenu::allowed(['mode' => 'production', 'scopes' => []]));
        $this->assertSame(['home', 'cube[cube_system-manage,cube_new-upstream]'], $keys($extra));
        config(['jdy2_delegation.menu_extra_keys' => '']);
        // 搭建（沙箱）：加系统设计；数据工厂、AI 按范围
        $sb = \App\Http\Middleware\Jdy2DelegationMenu::trim($menus, \App\Http\Middleware\Jdy2DelegationMenu::allowed(['mode' => 'sandbox', 'scopes' => ['build' => ['objects' => ['data_factory' => true]]]]));
        $this->assertSame(['home', 'cube[cube_system-manage]', 'basic-settings[basic-settings_cube-system,basic-settings_data-factory]'], $keys($sb));
        $sb2 = \App\Http\Middleware\Jdy2DelegationMenu::trim($menus, \App\Http\Middleware\Jdy2DelegationMenu::allowed(['mode' => 'sandbox', 'scopes' => ['build' => ['objects' => ['ai_studio' => true]]]]));
        $this->assertContains('ai-studio', $keys($sb2));

        // 中间件本身：委托会话的 users/menu 被裁；普通会话、其他路径不动；格式认不出时给空菜单
        $next = static fn () => new \Illuminate\Http\JsonResponse(['menus' => $menus]);
        $req = \Illuminate\Http\Request::create('/api/v1/users/menu', 'GET');
        $this->assertCount(count($menus), $mw->handle($req, $next)->getData(true)['menus'], '普通会话不动');
        $req->attributes->set(\App\Http\Middleware\Jdy2DelegationGuard::ATTR, ['mode' => 'production', 'scopes' => []]);
        $this->assertSame(['home', 'cube'], array_column($mw->handle($req, $next)->getData(true)['menus'], 'routeKey'));
        $odd = $mw->handle($req, static fn () => new \Illuminate\Http\JsonResponse(['weird' => 1]));
        $this->assertSame(['menus' => []], $odd->getData(true));
        $other = \Illuminate\Http\Request::create('/api/v1/system-apps', 'GET');
        $other->attributes->set(\App\Http\Middleware\Jdy2DelegationGuard::ATTR, ['mode' => 'production']);
        $this->assertSame(['menus' => $menus], $mw->handle($other, $next)->getData(true));
        $this->assertContains(\App\Http\Middleware\Jdy2DelegationMenu::class, app('router')->getMiddlewareGroups()['api']);
        $this->assertSame(\App\Http\Middleware\Jdy2DelegationMenu::class, app('router')->getMiddlewareGroups()['api'][0], '必须是 api 组最外层（在 InjectPartnerMenus 之后执行）');
    }

    // ------------------------------------------------------------------ W2 第二批加固

    /** 一棵带分组的栏目树：分组 1 下有 31（范围内）、32（范围外）；分组 2 下只有 33（范围外）；根上 34（范围外） */
    private function sampleTree(): array
    {
        return [
            ['id' => 1, 'node_type' => 'group', 'name' => '台账', 'parent_id' => null, 'children' => [
                ['id' => 31, 'node_type' => 'form', 'name' => '客户', 'parent_id' => 1],
                ['id' => 32, 'node_type' => 'form', 'name' => '合同', 'parent_id' => 1],
            ]],
            ['id' => 2, 'node_type' => 'group', 'name' => '财务', 'parent_id' => null, 'children' => [
                ['id' => 33, 'node_type' => 'flow_form', 'name' => '报销', 'parent_id' => 2],
            ]],
            ['id' => 34, 'node_type' => 'dashboard', 'name' => '看板', 'parent_id' => null],
        ];
    }

    /** F §5-9：栏目树 / 栏目列表在网关按委托范围裁剪，不再只靠 company-service */
    public function test_w2_column_tree_and_list_trimmed_by_gateway(): void
    {
        $this->asDelegate();
        // 假设 company-service 的裁剪失效，原样回了整棵树
        $this->columnsTree = $this->sampleTree();
        $res = $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps/3/columns/visible-tree')->assertOk();
        $this->assertSame([1], array_column($res->json(), 'id'), '只剩含范围内栏目的分组');
        $this->assertSame([31], array_column($res->json('0.children'), 'id'));

        $tree = $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps/3/columns/tree')->assertOk();
        $this->assertSame([31], array_column($tree->json('0.children'), 'id'));

        // 扁平列表：范围内栏目 + 它的祖先分组
        $flat = [];
        foreach ($this->sampleTree() as $n) {
            $kids = $n['children'] ?? [];
            unset($n['children']);
            $flat[] = $n;
            foreach ($kids as $k) {
                $flat[] = $k;
            }
        }
        $this->columnsTree = $flat;
        $list = $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps/3/columns')->assertOk();
        $this->assertSame([1, 31], array_column($list->json(), 'id'));

        // 认不出格式的成功响应：不放原文
        $this->columnsTree = '<html>oops</html>';
        $odd = $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps/3/columns/visible-tree');
        $this->assertStringNotContainsString('oops', (string) $odd->getContent());
        $this->assertTrue($odd->status() === 502 || in_array($odd->json(), [[], null], true), '认不出的响应不能把原文给出去');

        // 普通会话不裁
        $this->delegate = null;
        $this->columnsTree = $this->sampleTree();
        $res = $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps/3/columns/visible-tree')->assertOk();
        $this->assertSame([1, 2, 34], array_column($res->json(), 'id'));
    }

    public function test_w2_tree_trim_unit(): void
    {
        $t = \App\Support\Jdy2\Jdy2DelegationColumns::trim(['code' => 'OK', 'data' => ['tree' => $this->sampleTree()]], [31, 33]);
        $this->assertSame([1, 2], array_column($t['data']['tree'], 'id'));
        $this->assertSame([], \App\Support\Jdy2\Jdy2DelegationColumns::trim($this->sampleTree(), []));
        // 没有 id 的节点一律去掉
        $this->assertSame([], \App\Support\Jdy2\Jdy2DelegationColumns::trim([['name' => 'x', 'children' => []]], [31]));
        $ctx = $this->defaultContext();
        $this->assertSame([31], \App\Support\Jdy2\Jdy2DelegationColumns::scopeColumnIds($ctx, 3));
        $this->assertSame([], \App\Support\Jdy2\Jdy2DelegationColumns::scopeColumnIds($ctx, 4));
    }

    /** F §5-12：流程表单以 submit_mode=submit 保存会直接启动审批，生产委托一并拦住 */
    public function test_w2_flow_form_submit_is_denied(): void
    {
        $this->asDelegate();
        $this->context['scopes']['data']['systems'][0]['columns'][0]['ops'] = ['view', 'create', 'update'];
        $this->internalTree = [['id' => 1, 'node_type' => 'group', 'children' => [['id' => 31, 'node_type' => 'flow_form']]]];
        $iid = str_repeat('a', 24);

        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances', ['definition_id' => 900, 'submit_mode' => 'submit', 'root_values' => ['f_name' => 'x']])
            ->assertStatus(403)->assertJson(['code' => 'DELEGATION_ROUTE_FORBIDDEN']);
        $this->withHeaders(self::AUTH)->patchJson('/api/v1/forms/instances', ['definition_id' => 900, 'mongo_instance_id' => $iid, 'submit_mode' => 'SUBMIT'])
            ->assertStatus(403);
        foreach ($this->callsTo('forms.stub/api/v1/forms/instances') as $r) {
            $this->assertNotContains($r->method(), ['POST', 'PATCH'], '被拦的提交不能到 forms-service');
        }
        $this->assertSame([], $this->callsTo('internal/partner/data-changes'), '被拦的提交不登记账本');
        $q = $this->callsTo('internal/jdy2/delegate/visible-tree')[0];
        $this->assertStringContainsString('delegation_id=77', $q->url());
        $this->assertSame(['svc-tok'], $q->header('X-Internal-Service-Token'));

        // 存草稿照常
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances', ['definition_id' => 900, 'submit_mode' => 'draft', 'root_values' => ['f_name' => 'x']])->assertOk();

        // 普通表单可以提交（没有审批）
        Cache::flush();
        $this->internalTree = [['id' => 31, 'node_type' => 'form']];
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances', ['definition_id' => 900, 'submit_mode' => 'submit', 'root_values' => ['f_name' => 'x']])->assertOk();

        // 查不到栏目类型：拒绝（fail-closed）
        Cache::flush();
        $this->internalTree = 500;
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances', ['definition_id' => 900, 'submit_mode' => 'submit', 'root_values' => []])
            ->assertStatus(503)->assertJson(['code' => 'DELEGATION_COLUMN_TYPE_UNAVAILABLE']);

        // 沙箱试填不限
        $this->calls = [];
        $this->asDelegate('sandbox');
        Cache::flush();
        $this->withHeaders(self::AUTH)->postJson('/api/v1/forms/instances', ['definition_id' => 900, 'submit_mode' => 'submit', 'root_values' => []])->assertOk();
        $this->assertSame([], $this->callsTo('internal/jdy2/delegate/visible-tree'));
    }

    /** F §5-13：effective-access 走网关 → company-service 的整条链路（company 端的应答见服务器 /tmp 端到端测试，交接单 W2.md） */
    public function test_w2_effective_access_chain(): void
    {
        $this->asDelegate();
        // 直接调：范围内栏目转发给 company，带委托头（company 据此按范围应答，不读客户的发布配置）
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps/3/columns/31/publish/effective-access')->assertOk();
        $r = $this->callsTo('/columns/31/publish/effective-access')[0];
        $this->assertSame(['77'], $r->header('X-Delegate-Id'));
        $this->assertSame(['5'], $r->header('X-Real-User-Id'));
        $this->assertSame(['production'], $r->header('X-Delegate-Mode'));
        $this->assertSame(['12'], $r->header('X-Company-Id'));
        $this->assertSame(['5'], $r->header('X-User-Id'));
        // 范围外栏目：网关先拒，不问 company
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps/3/columns/32/publish/effective-access')->assertStatus(403);
        $this->assertSame([], $this->callsTo('/columns/32/publish/effective-access'));

        // 表单读：company 按范围回 403（影子成员登记与 partner 不一致时）→ 网关在转发 forms 之前就返回 403
        $this->effectiveStatus = 403;
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/instances/detail?definition_id=900&mongo_instance_id='.str_repeat('a', 24))->assertStatus(403);
        $this->assertSame([], $this->callsTo('forms.stub/api/v1/forms/instances/detail'));
        $ea = $this->callsTo('/columns/31/publish/effective-access');
        $this->assertSame(['77'], end($ea)->header('X-Delegate-Id'));
    }

    /** F §5-16：审计 spool 写不了时委托请求 fail-closed，普通请求不变 */
    public function test_w2_audit_spool_unwritable_fails_closed_for_delegate_only(): void
    {
        $blocker = sys_get_temp_dir().'/jdy2-dlg-blocker-'.getmypid();
        @file_put_contents($blocker, 'x');
        config(['jdy2_delegation.spool_dir' => $blocker.'/spool']);
        try {
            $this->asDelegate();
            $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertStatus(503)->assertJson(['code' => 'DELEGATION_AUDIT_UNAVAILABLE']);
            $this->assertSame([], $this->callsTo('company.stub/api/v1/system-apps'), '审计写不了时不转发');
            $this->assertSame([], $this->callsTo('partner.stub'));

            $this->delegate = null;
            $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertOk();
        } finally {
            @unlink($blocker);
        }

        // 磁盘剩余低于阈值同样拒绝
        config(['jdy2_delegation.spool_dir' => sys_get_temp_dir().'/jdy2-dlg-spool-'.getmypid(), 'jdy2_delegation.spool_min_free_mb' => PHP_INT_MAX >> 21]);
        $this->asDelegate();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertStatus(503);
        config(['jdy2_delegation.spool_min_free_mb' => 0]);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertOk();
    }

    /** F §5-14：网关自己观察到的生效委托落盘，缓存清空后设计锁仍 fail-closed */
    public function test_w2_observed_active_marker_survives_cache_flush(): void
    {
        $this->locks = 500;
        $this->asDelegate();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertOk();
        Cache::flush();
        $this->delegate = null;
        $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/3/columns/9/name', ['name' => 'x'])
            ->assertStatus(503)->assertJson(['code' => 'DESIGN_LOCK_UNKNOWN']);
        $this->assertArrayHasKey('observed', \App\Support\Jdy2\Jdy2DelegationActiveStore::entries(12));
    }

    /** F §5-14、15：partner 推送：落盘生效标记、作废上下文 / 锁清单缓存；口令不对当接口不存在 */
    public function test_w2_partner_notify_endpoint(): void
    {
        $url = '/api/v1/internal/jdy2/delegation/notify';
        $this->postJson($url, ['event' => 'active', 'company_id' => 12, 'delegation_id' => 77])->assertStatus(404);
        $this->withHeaders(['X-Internal-Service-Token' => 'bad'])->postJson($url, ['event' => 'active', 'company_id' => 12, 'delegation_id' => 77])->assertStatus(404);
        $this->assertFalse(\App\Support\Jdy2\Jdy2DelegationActiveStore::has(12));

        $h = ['X-Internal-Service-Token' => 'svc-tok'];
        $this->withHeaders($h)->postJson($url, ['event' => 'active', 'company_id' => 12, 'delegation_id' => 77, 'until' => now()->addDays(3)->toIso8601String()])
            ->assertOk()->assertJson(['code' => 'OK']);
        $this->assertTrue(\App\Support\Jdy2\Jdy2DelegationActiveStore::has(12));
        $this->assertSame([], $this->callsTo('partner.stub'), '推送本身不回调 partner');

        // 缓存全清 + partner 宕机：普通员工的设计写仍被拦（标记在盘上）
        Cache::flush();
        $this->locks = 500;
        $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/3/columns/9/name', ['name' => 'x'])->assertStatus(503)->assertJson(['code' => 'DESIGN_LOCK_UNKNOWN']);
        // 别的企业不受影响
        $this->meCompanyId = 13;
        $this->assertNotContains($this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/3/columns/9/name', ['name' => 'x'])->status(), [423, 503]);
        $this->meCompanyId = 12;

        // inactive：标记去掉，同一情形放行
        $this->withHeaders(['X-Partner-Internal-Token' => 'p-int'])->postJson($url, ['items' => [['event' => 'inactive', 'company_id' => 12, 'delegation_id' => 77, 'user_ids' => [5]]]])->assertOk();
        $this->assertFalse(\App\Support\Jdy2\Jdy2DelegationActiveStore::has(12));
        Cache::flush();
        $this->assertNotContains($this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/3/columns/9/name', ['name' => 'x'])->status(), [423, 503]);

        // 批量里有坏条目：其余照常生效，整体回 422
        $this->withHeaders($h)->postJson($url, ['items' => [
            ['event' => 'active', 'company_id' => 12, 'delegation_id' => 78],
            ['event' => 'nope', 'company_id' => 12, 'delegation_id' => 78],
        ]])->assertStatus(422)->assertJsonPath('data.results.1.error', 'BAD_EVENT');
        $this->assertArrayHasKey('78', \App\Support\Jdy2\Jdy2DelegationActiveStore::entries(12));
        $this->withHeaders($h)->postJson($url, ['items' => []])->assertStatus(422);
    }

    /** XB2（RB2 P2-7）：生效标记读写加锁 + 原子写——并发写的时候读方从来读不到「没有」，也不留临时文件 */
    public function test_xb2_active_store_reads_never_see_partial_write(): void
    {
        $store = \App\Support\Jdy2\Jdy2DelegationActiveStore::class;
        $this->assertTrue($store::activate(12, 1));
        if (! function_exists('pcntl_fork')) {
            $this->assertTrue($store::has(12));
            $this->markTestSkipped('没有 pcntl：只做了单进程检查');
        }
        $pids = [];
        for ($w = 0; $w < 3; $w++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                for ($i = 0; $i < 300; $i++) {
                    $store::activate(12, 100 + $w * 1000 + $i);
                    $store::deactivate(12, 100 + $w * 1000 + $i);
                }
                posix_kill(getmypid(), SIGKILL);
            }
            $pids[] = $pid;
        }
        $misses = 0;
        for ($i = 0; $i < 3000; $i++) {
            $misses += $store::has(12) ? 0 : 1;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $st);
        }
        $this->assertSame(0, $misses, '委托 1 一直生效，读方不能读到空文件');
        $this->assertSame(['1'], array_map('strval', array_keys($store::entries(12))));
        $this->assertSame([], glob($store::dir().'/*.tmp.*') ?: [], '不留临时文件');
    }

    /** F §5-15：范围变更推送后，上下文立即重新拉取（不等 30 秒缓存） */
    public function test_w2_scope_change_notify_invalidates_context_cache(): void
    {
        $this->asDelegate();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertOk();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertOk();
        $this->assertCount(1, $this->callsTo('delegate-context'), '30 秒内走缓存');

        // 范围收窄：系统 3 不再在范围内
        $this->context['scopes']['data']['systems'] = [['system_id' => 4, 'columns' => [['column_id' => 41, 'ops' => ['view']]]]];
        $this->withHeaders(['X-Internal-Service-Token' => 'svc-tok'])
            ->postJson('/api/v1/internal/jdy2/delegation/notify', ['event' => 'scope_changed', 'company_id' => 12, 'delegation_id' => 77])->assertOk();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps/3')->assertStatus(403);
        $this->assertCount(2, $this->callsTo('delegate-context'));

        // 锁变化：新鲜锁清单作废
        $this->delegate = null;
        $this->locks = [['system_id' => 3, 'delegation_id' => 77]];
        $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/3/columns/9/name', ['name' => 'x'])->assertStatus(423);
        $this->locks = [];
        $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/3/columns/9/name', ['name' => 'x'])->assertStatus(423);
        $this->withHeaders(['X-Internal-Service-Token' => 'svc-tok'])
            ->postJson('/api/v1/internal/jdy2/delegation/notify', ['event' => 'locks_changed', 'company_id' => 12])->assertOk();
        $this->assertNotSame(423, $this->withHeaders(self::AUTH)->putJson('/api/v1/system-apps/3/columns/9/name', ['name' => 'x'])->status());
    }
}
