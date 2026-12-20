<?php

namespace Tests\Feature;

use App\Tenant\HttpProductionWriter;
use Illuminate\Support\Facades\Http;
use Jdy2\TenantKit\Store\Db as KitDb;
use Jdy2\TenantKit\Store\TableNames;
use Jdy2\TenantKit\Tests\Support\SqliteTenant;
use PDO;
use Tests\TestCase;

/**
 * K1：安装写表单发布配置时带上本栏目最新一版定义 id（company-service 发布是整份替换，不带就把 definition_id 置空，
 * docgen 认不出「已发布」，装出来的单据转换规则全部启用失败）。
 */
final class K1PublishDefinitionTest extends TestCase
{
    public function test_publish_form_carries_latest_definition_id(): void
    {
        $db = new KitDb(new PDO('sqlite::memory:'));
        SqliteTenant::create($db);
        $db->exec("INSERT INTO form_designer_definitions (system_id, column_id, title) VALUES (1, 2, 'v1'), (1, 2, 'v2'), (1, 3, 'other')");
        Http::fake(['*' => Http::response(['id' => 9, 'scopes' => []])]);
        $w = new HttpProductionWriter(501, 1001, $db, new TableNames());
        $scopes = [['data_scope' => 'manage_own', 'member_scope' => 'all', 'sort_order' => 0]];

        $w->publishForm(1, 2, $scopes);
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/system-apps/1/columns/2/publish')
            && $r['definition_id'] === 2 && $r['form_key'] === '2' && $r['scopes'] === $scopes);

        // 栏目还没有定义（不该发生，兜底）：不带 definition_id，保持原行为
        $w->publishForm(1, 4, $scopes);
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/columns/4/publish') && ! isset($r['definition_id']));
    }
}
