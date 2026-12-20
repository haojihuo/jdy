<?php

namespace Tests\Feature;

use App\Models\DfDataSource;
use App\Models\DfExternalConnection;
use App\Models\DfFlow;
use App\Support\Jdy2DesignScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** XL / RG-2：网关带来的可搭建范围决定能管哪些流、数据源、连接。企业 7，操作人 50，范围只有系统 3。 */
class Jdy2DesignScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // 测试里 HTTP Kernel 比 Provider 晚建，会把中间件组冲回上游的；这里按真实顺序补挂
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        (new \App\Providers\Jdy2DataFactoryGuardServiceProvider($this->app))->boot();
    }

    private function source(string $code, string $type, ?int $system, ?int $creator, int $appId = 1): int
    {
        return (int) DfDataSource::query()->create(['company_id' => 7, 'app_id' => $appId, 'source_code' => $code, 'source_name' => $code, 'source_type' => $type,
            'source_category' => 'import', 'connection_type' => 'push', 'config_json' => $system === null ? [] : ['system_id' => $system], 'status' => 1, 'created_by' => $creator])->id;
    }

    /** @param list<int> $sources */
    private function flow(array $sources, ?int $creator = 9, int $appId = 1): int
    {
        $id = (int) DfFlow::query()->create(['app_id' => $appId, 'company_id' => 7, 'flow_code' => 'xl_'.bin2hex(random_bytes(5)), 'flow_name' => 'xl', 'flow_type' => 'etl', 'status' => 1, 'created_by' => $creator])->id;
        Schema::disableForeignKeyConstraints();
        foreach ($sources as $source) {
            DB::table('df_node_input_config')->insert(['app_id' => $appId, 'flow_id' => $id, 'node_id' => random_int(1, 1 << 30), 'data_source_id' => $source, 'object_id' => 1]);
        }

        return $id;
    }

    private function connection(int $appId, ?int $creator): int
    {
        $id = (int) DfExternalConnection::query()->forceCreate(['company_id' => 7, 'app_id' => $appId, 'connection_name' => 'c'.bin2hex(random_bytes(4)), 'db_type' => 'mysql', 'host' => '203.0.113.1', 'port' => 3306, 'username' => 'u', 'password_encrypted' => 'x', 'status' => 1])->id;
        DB::table('df_external_connections')->where('id', $id)->update(['created_by' => $creator]); // 不让「记下建的人」补上

        return $id;
    }

    /** @return array<string, string> */
    private function as(?string $scope): array
    {
        return array_filter(['X-Company-Id' => '7', 'X-Operator-Id' => '50', Jdy2DesignScope::HEADER => $scope], static fn ($v): bool => $v !== null);
    }

    public function test_every_source_system_must_be_in_scope(): void
    {
        $mine = $this->source('a', 'cube_menu', 3, 9);
        $other = $this->source('b', 'cube_menu', 4, 9);
        $cases = [[$this->flow([$mine]), 1, true], [$this->flow([$other]), 1, false], [$this->flow([$mine, $other]), 1, false],
            [$this->flow([], 50), 1, true], [$this->flow([], 9), 1, false], [$this->flow([], null), 1, false], [$this->flow([], 50, 4), 4, false], [$this->flow([], 9, 3), 3, true]];
        foreach ($cases as $i => [$id, $appId, $allowed]) {
            $this->withHeaders($this->as('3'))->getJson("/api/v1/flows/$id/schedule?app_id=$appId")->assertStatus($allowed ? 200 : 403);
            $this->withHeaders($this->as('all'))->getJson("/api/v1/flows/$id/schedule?app_id=$appId")->assertOk();
            if (! $allowed) {
                $this->withHeaders($this->as('3'))->deleteJson("/api/v1/flows/$id?app_id=$appId")->assertStatus(403)->assertJsonPath('code', 'DESIGN_SCOPE_DENIED');
                $this->withHeaders($this->as('3'))->patchJson('/api/v1/flows/title', ['app_id' => $appId, 'flow_id' => $id, 'flow_name' => '改'])->assertStatus(403);
                $this->assertSame('xl', DfFlow::query()->findOrFail($id)->flow_name, 'case '.$i);
            }
        }
        // 流不在自己写的 app_id 下时，也不能拿公共空间的 app_id 混过去
        $this->withHeaders($this->as('3'))->deleteJson('/api/v1/flows/'.$cases[6][0].'?app_id=1')->assertStatus(403);
        // 一个系统都没有
        $this->withHeaders($this->as('0'))->getJson('/api/v1/flows/'.$cases[0][0].'/schedule?app_id=1')->assertStatus(403);
    }

    public function test_lists_only_return_what_is_in_scope(): void
    {
        $mine = $this->source('a', 'cube_menu', 3, 9);
        $other = $this->source('b', 'cube_menu', 4, 9);
        $this->source('c', 'file', null, 50);
        $this->source('d', 'file', null, 9);
        $flow = $this->flow([$mine]);
        $this->flow([$other]);
        $connection = $this->connection(1, 50);
        $this->connection(1, 9);
        $this->connection(1, null);

        $this->assertSame([$flow], array_map('intval', array_column($this->withHeaders($this->as('3'))->getJson('/api/v1/flows?app_id=1')->assertOk()->json('data'), 'id')));
        $this->assertSame(1, $this->withHeaders($this->as('3'))->getJson('/api/v1/flows?app_id=1')->json('pagination.total'));
        $codes = array_column($this->withHeaders($this->as('3'))->getJson('/api/v1/data-sources?app_id=1')->assertOk()->json('data'), 'source_code');
        sort($codes);
        $this->assertSame(['a', 'c'], $codes);
        $this->assertSame([$connection], array_map('intval', array_column($this->withHeaders($this->as('3'))->getJson('/api/v1/connections?app_id=1')->assertOk()->json('data'), 'id')));
        // 不是从网关透传来的（AI 搭建、应用安装、定时）不限制
        $this->assertCount(2, $this->flushHeaders()->withHeaders($this->as(null))->getJson('/api/v1/flows?app_id=1')->assertOk()->json('data'));
    }

    public function test_sources_and_connections_by_id(): void
    {
        $this->source('b', 'cube_menu', 4, 9);
        $this->source('d', 'file', null, 9);
        foreach (['b', 'd'] as $code) {
            $this->withHeaders($this->as('3'))->getJson("/api/v1/data-sources/$code/fields?app_id=1")->assertStatus(403);
            $this->withHeaders($this->as('3'))->getJson("/api/v1/data-sources/$code/preview?app_id=1")->assertStatus(403);
            $this->withHeaders($this->as('3'))->deleteJson("/api/v1/file-import/sources/$code?app_id=1")->assertStatus(403);
        }
        foreach ([[1, 9, 403], [1, null, 403], [4, 50, 403], [1, 50, 200], [3, 9, 200]] as [$appId, $creator, $status]) {
            $id = $this->connection($appId, $creator);
            $this->withHeaders($this->as('3'))->deleteJson("/api/v1/connections/$id?app_id=$appId")->assertStatus($status);
            $this->assertSame($status === 403 ? 1 : 0, (int) DB::table('df_external_connections')->where('id', $id)->value('status'));
        }
        $this->withHeaders($this->as('3'))->getJson('/api/v1/cube/apps/4/menus?app_id=1')->assertStatus(403);
        $this->withHeaders($this->as('3'))->postJson('/api/v1/datasets/cube-menu', ['app_id' => 1, 'system_id' => 4])->assertStatus(403);
    }

    public function test_save_may_only_bring_in_sources_in_scope_and_records_the_creator(): void
    {
        $this->source('b', 'cube_menu', 4, 9);
        $body = ['app_id' => 1, 'flow_name' => 'n', 'nodes' => [['client_id' => 'i', 'type' => 'input', 'name' => 'i', 'config' => ['datasetCode' => 'b']]], 'edges' => []];
        $this->withHeaders($this->as('3'))->postJson('/api/v1/flows/save', $body)->assertStatus(403);
        $this->assertSame(0, DfFlow::query()->count());

        request()->headers->set('X-Operator-Id', '50');
        $this->assertSame(50, (int) DfFlow::query()->create(['app_id' => 1, 'company_id' => 7, 'flow_code' => 'z', 'flow_name' => 'z', 'flow_type' => 'etl', 'status' => 1])->created_by);
    }
}
