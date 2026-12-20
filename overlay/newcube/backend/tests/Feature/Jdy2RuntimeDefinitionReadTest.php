<?php

namespace Tests\Feature;

use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * jdy2 overlay（FD8 E02 F-02 / E03 P0-1）：GET /api/v1/forms/designer/definitions 运行态只读。
 * 有搭建权限照旧；没有的按栏目发布授权（可见 / 可填）或审批参与人放行；都没有仍 403；mongo_object_id 方式不放开。
 *
 * 跑法（网关目录下）：php vendor/bin/phpunit tests/Feature/Jdy2RuntimeDefinitionReadTest.php
 */
class Jdy2RuntimeDefinitionReadTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|rt-def-test', 'Accept' => 'application/json'];

    /** @var list<int> */
    private array $designable = [];

    /** @var array<string, mixed> */
    private array $access = ['can_read' => false, 'can_create' => false];

    private bool $participant = false;

    /** forms-service 回包里定义所属的栏目 */
    private int $defColumn = 7;

    /** @var list<ClientRequest> */
    private array $formsCalls = [];

    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
            'atomic.workflow_url' => 'http://workflow.stub',
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_forms.runtime_definition_read' => true,
        ]);
        $this->fake();
    }

    private function fake(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->formsCalls = [];
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'u', 'identity' => '员工', 'company_status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => false, 'readonly' => false, 'status' => 'active', 'exempt' => true], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'member', 'perm_keys' => []], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/system-apps/designable')) {
                return Http::response(['items' => array_map(static fn ($id) => ['id' => $id], $this->designable)], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/publish/effective-access')) {
                return Http::response($this->access + ['data_scope' => 'manage_own', 'created_by_user_ids' => [5], 'can_mutate' => false, 'is_super_admin' => false], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/menu')) {
                return Http::response([], 200);
            }
            if (str_contains($url, 'workflow.stub') && str_contains($url, '/internal/jdy2/approval/participation')) {
                return Http::response(['participant' => $this->participant], 200);
            }
            if (str_contains($url, 'forms.stub') && str_contains($url, '/internal/jdy2/forms/definition-scope')) {
                return Http::response(['system_id' => 3, 'column_id' => 7], 200);
            }
            if (str_contains($url, 'forms.stub') && str_contains($url, '/forms/designer/definitions')) {
                $this->formsCalls[] = $request;

                return Http::response([
                    'definition' => ['id' => 41, 'system_id' => 3, 'column_id' => $this->defColumn, 'title' => '客户档案', 'version' => 1, 'status' => 'draft'],
                    'schema' => ['fieldSchema' => [['id' => 'f1', 'code' => 'name', 'type' => 'input_text', 'label' => '名称']]],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    public function test_designer_keeps_original_path(): void
    {
        $this->designable = [3];
        $this->get('/api/v1/forms/designer/definitions?system_id=3&column_id=7', self::AUTH)
            ->assertOk()->assertJsonPath('definition.id', 41);
        $this->assertCount(1, $this->formsCalls);
    }

    public function test_member_with_publish_access_can_read_by_column(): void
    {
        $this->access = ['can_read' => false, 'can_create' => true];
        $this->get('/api/v1/forms/designer/definitions?system_id=3&column_id=7', self::AUTH)
            ->assertOk()->assertJsonPath('schema.fieldSchema.0.code', 'name');
        $this->assertCount(1, $this->formsCalls);
        $q = [];
        parse_str((string) parse_url($this->formsCalls[0]->url(), PHP_URL_QUERY), $q);
        $this->assertSame(['system_id' => '3', 'column_id' => '7'], $q);
        $this->assertSame('5', $this->formsCalls[0]->header('X-User-Id')[0] ?? null);
    }

    public function test_member_without_access_still_denied(): void
    {
        $this->get('/api/v1/forms/designer/definitions?system_id=3&column_id=7', self::AUTH)->assertStatus(403);
        $this->assertCount(0, $this->formsCalls);
        // 按定义号取：上游控制器先取定义再按归属应用核对搭建权限，照旧 403（定义内容不返回）
        $this->get('/api/v1/forms/designer/definitions?definition_id=41', self::AUTH + ['X-System-Id' => '3'])
            ->assertStatus(403)->assertJsonMissingPath('schema');
    }

    public function test_approval_participant_can_read_by_definition(): void
    {
        $this->participant = true;
        $this->get('/api/v1/forms/designer/definitions?definition_id=41', self::AUTH + ['X-System-Id' => '3'])
            ->assertOk()->assertJsonPath('definition.column_id', 7);
    }

    public function test_definition_from_other_column_is_refused(): void
    {
        $this->participant = true;
        $this->defColumn = 99;
        $this->get('/api/v1/forms/designer/definitions?definition_id=41', self::AUTH + ['X-System-Id' => '3'])->assertStatus(403);
    }

    public function test_mongo_mode_not_opened(): void
    {
        $this->access = ['can_read' => true, 'can_create' => true];
        $this->get('/api/v1/forms/designer/definitions?mongo_object_id=0123456789abcdef01234567', self::AUTH)->assertStatus(403);
    }

    public function test_switch_off_restores_designer_only(): void
    {
        config(['jdy2_forms.runtime_definition_read' => false]);
        $this->access = ['can_read' => true, 'can_create' => true];
        $this->get('/api/v1/forms/designer/definitions?system_id=3&column_id=7', self::AUTH)->assertStatus(403);
    }
}
