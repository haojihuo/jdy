<?php

namespace Tests\Modules\License;

use App\Modules\License\Services\Licenses;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 系统关闭与删除（契约 product/60）：重装、升级时系统关着或删了 */
class ShutSystemsTest extends TestCase
{
    public function test_reinstall_and_operate(): void
    {
        Http::fake(['*' => Http::response(['code' => 'OK', 'data' => ['task_id' => 'T1']])]);
        [$pid] = $this->makeProduct();
        $id = app(Licenses::class)->grant(['company_id' => 5, 'product_id' => $pid, 'type' => 'PERPETUAL', 'mode' => 'COPY', 'source' => 'ORDER', 'source_ref' => 'b1']);
        DB::table('lic_installations')->insert(['installation_id' => '7', 'license_id' => $id, 'company_id' => 5, 'product_id' => $pid, 'state' => 'ACTIVE', 'mode' => 'COPY',
            'system_ids' => '[40,41]', 'created_at' => now(), 'updated_at' => now()]);
        $install = fn (string $shut, array $target = ['kind' => 'new_system']) => $this->postJson("/api/v1/market/licenses/{$id}/install", ['target' => $target], $this->gw(5) + ['X-Jdy2-Shut-Systems' => $shut]);
        $op = fn (string $op, string $shut) => $this->postJson("/api/v1/market/installations/7/{$op}", ['mode' => 'keep'], $this->gw(5) + ['X-Jdy2-Shut-Systems' => $shut]);

        $install('')->assertStatus(409)->assertJsonPath('data.state', 'INSTANCE_LIMIT');
        $install('99=gone')->assertStatus(409)->assertJsonPath('data.state', 'INSTANCE_LIMIT');
        $install('40=gone')->assertStatus(409)->assertJsonPath('data.state', 'INSTANCE_LIMIT');
        $install('40=closed,41=gone')->assertStatus(409)->assertJsonPath('data.state', 'SYSTEM_CLOSED');
        $op('repair', '40=closed')->assertStatus(409)->assertJsonPath('data.state', 'SYSTEM_CLOSED');
        $op('repair', '40=gone,41=gone')->assertStatus(409)->assertJsonPath('data.state', 'SYSTEM_DELETED');
        Http::assertNothingSent();
        $install('40=gone,41=gone,50=closed', ['kind' => 'into_system', 'system_id' => 50])->assertStatus(409)->assertJsonPath('data.state', 'SYSTEM_CLOSED');
        $install('40=gone,41=gone')->assertOk();
        // 安装记录不改成「已卸载」：平台把系统找回来以后，授权还管得到它
        $this->assertSame('ACTIVE', DB::table('lic_installations')->where('installation_id', '7')->value('state'));
    }

    public function test_uninstall_is_not_blocked(): void
    {
        Http::fake(['*' => Http::response(['code' => 'OK', 'data' => ['task_id' => 'T2']])]);
        [$pid] = $this->makeProduct();
        $id = app(Licenses::class)->grant(['company_id' => 5, 'product_id' => $pid, 'type' => 'PERPETUAL', 'mode' => 'COPY', 'source' => 'ORDER', 'source_ref' => 'b2']);
        DB::table('lic_installations')->insert(['installation_id' => '8', 'license_id' => $id, 'company_id' => 5, 'product_id' => $pid, 'state' => 'ACTIVE', 'mode' => 'COPY', 'system_ids' => '[40]', 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/api/v1/market/installations/8/uninstall', ['mode' => 'keep'], $this->gw(5) + ['X-Jdy2-Shut-Systems' => '40=closed'])->assertOk();
    }
}
