<?php

namespace Tests\Modules\License;

use App\Modules\License\Services\Licenses;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** MI.md §4 MA：sign.done 换签名包 sha、部门绑定透传、导出下载、残留重试 / 忽略、实例查询 */
class InstallerOpsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(function ($r) {
            $url = $r->url();
            if (str_contains($url, '/exports/T9')) {
                return Http::response('PK-zip-bytes', 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="inst7-t9.zip"']);
            }
            if (str_contains($url, '/exports/T10')) {
                return Http::response(['code' => 'EXPORT_EXPIRED', 'message' => '过期'], 410);
            }
            if (str_contains($url, '/residuals/')) {
                return Http::response(['code' => 'OK', 'data' => ['id' => 3, 'status' => str_ends_with($url, 'dismiss') ? 'DISMISSED' : 'RETRYING']]);
            }
            if (str_contains($url, '/installations?')) {
                return Http::response(['code' => 'OK', 'data' => ['items' => [['id' => 7]]]]);
            }

            return Http::response(['code' => 'OK', 'data' => ['task_id' => 'T1']]);
        });
    }

    public function test_sign_done_replaces_version_sha(): void
    {
        [, , $vid] = $this->makeProduct();
        $signed = str_repeat('b', 64);
        $ev = ['event_uid' => 's1', 'type' => 'sign.done', 'task_id' => '5', 'company_id' => 0, 'data' => ['unsigned_sha256' => str_repeat('a', 64), 'package_sha256' => $signed, 'key_id' => 'k1']];
        $this->postJson('/api/v1/internal/market/installer-events', $ev, $this->internal('installer'))->assertOk();
        $v = DB::table('mkt_product_versions')->where('id', $vid)->first();
        $this->assertSame($signed, $v->package_sha256);
        $this->assertNotNull($v->signed_at);
        // 非法 sha 不动
        $this->postJson('/api/v1/internal/market/installer-events', ['event_uid' => 's2', 'type' => 'sign.done', 'data' => ['unsigned_sha256' => $signed, 'package_sha256' => 'x']], $this->internal('installer'))->assertOk();
        $this->assertSame($signed, DB::table('mkt_product_versions')->where('id', $vid)->value('package_sha256'));
    }

    public function test_dept_bindings_pass_through(): void
    {
        [$pid] = $this->makeProduct();
        $id = app(Licenses::class)->grant(['company_id' => 5, 'product_id' => $pid, 'type' => 'PERPETUAL', 'mode' => 'COPY', 'source' => 'ORDER', 'source_ref' => 'b1']);
        $this->postJson("/api/v1/market/licenses/{$id}/install", ['target' => ['kind' => 'new_system'], 'bindings' => ['dept:x' => 'oops']], $this->gw(5))->assertStatus(422);
        $this->postJson("/api/v1/market/licenses/{$id}/install", ['target' => ['kind' => 'new_system'],
            'bindings' => ['approver' => [11, 12], 'dept:d1' => [3, '4', 3, 0], 'dept:d2' => []]], $this->gw(5))->assertOk();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/tasks') && $r['task_type'] === 'install'
            && $r['payload']['bindings'] === ['approver' => [11, 12], 'dept:d1' => [3, 4], 'dept:d2' => []]);
    }

    public function test_export_download_and_residuals(): void
    {
        DB::table('lic_tasks')->insert([['task_id' => 'T9', 'task_type' => 'uninstall', 'company_id' => 5, 'license_id' => 1, 'idempotency_key' => 'u9', 'status' => 'DONE', 'created_by' => 10, 'created_at' => now(), 'updated_at' => now()],
            ['task_id' => 'T10', 'task_type' => 'uninstall', 'company_id' => 5, 'license_id' => 1, 'idempotency_key' => 'u10', 'status' => 'DONE', 'created_by' => 10, 'created_at' => now(), 'updated_at' => now()]]);
        $res = $this->get('/api/v1/market/tasks/T9/export', $this->gw(5))->assertOk();
        $this->assertSame('PK-zip-bytes', $res->getContent());
        $this->assertStringContainsString('inst7-t9.zip', (string) $res->headers->get('Content-Disposition'));
        $this->get('/api/v1/market/tasks/T9/export', $this->gw(6))->assertStatus(404);
        $this->get('/api/v1/market/tasks/T9/export', $this->gw(5, 12, 'admin'))->assertStatus(403);
        $this->getJson('/api/v1/market/tasks/T10/export', $this->gw(5))->assertStatus(410)->assertJsonPath('code', 'EXPORT_EXPIRED');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/exports/T9?company_id=5'));

        $this->postJson('/api/v1/market/admin/installer/residuals/3/retry', [], $this->gw(5))->assertStatus(403);
        $this->postJson('/api/v1/market/admin/installer/residuals/3/retry', [], $this->admin())->assertOk()->assertJsonPath('data.status', 'RETRYING');
        $this->postJson('/api/v1/market/admin/installer/residuals/3/dismiss', [], $this->admin())->assertOk()->assertJsonPath('data.status', 'DISMISSED');
        $this->getJson('/api/v1/market/admin/installer/installations?company_id=5&license_id=2', $this->admin())->assertOk()->assertJsonPath('data.items.0.id', 7);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/installations?company_id=5&license_id=2'));
    }
}
