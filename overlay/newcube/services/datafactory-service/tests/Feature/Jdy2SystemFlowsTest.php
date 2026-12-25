<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** jdy2 overlay 新增测试（契约 product/60 §3.3）：关闭、删除系统前，列出本企业用到它的数据流。要 MySQL（临时库）。 */
class Jdy2SystemFlowsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        if ((int) getenv('JDY2_E2E_COMPANY_ID') <= 0) {
            $this->markTestSkipped('JDY2_E2E_COMPANY_ID 未设置');
        }
        parent::setUp();
    }

    private int $node = 0;

    /** 只填关心的列，必填的其余列补个值 @param array<string, mixed> $row */
    private function row(string $table, array $row): int
    {
        foreach (Schema::getColumns($table) as $c) {
            if (! $c['nullable'] && $c['default'] === null && ! $c['auto_increment'] && ! array_key_exists($c['name'], $row)) {
                $row[$c['name']] = match (true) {
                    str_contains($c['type_name'], 'int'), $c['type_name'] === 'decimal' => 1,
                    $c['type_name'] === 'json' => '{}',
                    in_array($c['type_name'], ['datetime', 'timestamp', 'date'], true) => now()->toDateTimeString(),
                    default => 'x'.bin2hex(random_bytes(4)),
                };
            }
        }

        return (int) DB::table($table)->insertGetId($row);
    }

    private function flow(int $company, string $name, string ...$sources): void
    {
        $flow = $this->row('df_flows', ['company_id' => $company, 'flow_name' => $name]);
        foreach ($sources as $code) {
            $id = DB::table('df_data_sources')->where(['company_id' => $company, 'source_code' => $code])->value('id') ?? $this->row('df_data_sources', ['company_id' => $company, 'source_code' => $code]);
            $this->row('df_node_input_config', ['flow_id' => $flow, 'node_id' => ++$this->node, 'data_source_id' => $id]);
        }
    }

    public function test_lists_only_flows_of_this_company_and_system(): void
    {
        Schema::disableForeignKeyConstraints();
        $this->flow(24, '库存汇总', 'cube_4_11', 'cube_4_12');
        $this->flow(24, '别的系统', 'cube_40_1', 'cube_5_4');
        $this->flow(24, '两边都用', 'cube_5_4', 'cube_4_11');
        $this->flow(24, '上传的表', 'file_4_1', 'cubex4x1');
        $this->flow(25, '别家的', 'cube_4_11');
        $get = fn (int $company, int $system) => $this->getJson("/api/v1/internal/jdy2/system-flows?system_id=$system", ['X-Company-Id' => (string) $company]);

        $get(24, 4)->assertOk()->assertExactJson(['count' => 2, 'items' => ['库存汇总', '两边都用']]);
        $get(24, 7)->assertOk()->assertExactJson(['count' => 0, 'items' => []]);
        $get(0, 4)->assertStatus(422);
        $get(24, 0)->assertStatus(422);
    }
}
