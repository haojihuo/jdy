<?php

namespace Tests\Feature;

use App\Services\Flow\DataSourcePreviewReader;
use App\Services\Flow\OutputEffectiveColumnsResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * jdy2-k1（overlay/patches.d/60-k1-datafactory-aggregate.mjs）：分组汇总节点的上游只有列、没有数据行时（新企业的表单还没数据），
 * 输出列按分组字段 + 指标别名推出来，不再是空——否则「指定输出可见列」的汇总流保存时报「输出字段无法从上游推导」。
 * 上游列也没有时仍返回空（与 join / union 节点一致）。
 */
class K1AggregateShapeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $ts = function (Blueprint $t): void {
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('app_id')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        };
        Schema::create('df_flow_nodes', function (Blueprint $t) use ($ts) {
            $t->id();
            $t->unsignedBigInteger('flow_id');
            $t->string('node_code')->nullable();
            $t->string('node_name')->nullable();
            $t->string('node_type');
            $t->decimal('pos_x')->nullable();
            $t->decimal('pos_y')->nullable();
            $t->text('config_json')->nullable();
            $t->integer('sort_no')->default(0);
            $t->tinyInteger('status')->default(1);
            $ts($t);
        });
        Schema::create('df_flow_edges', function (Blueprint $t) use ($ts) {
            $t->id();
            $t->unsignedBigInteger('flow_id');
            $t->unsignedBigInteger('from_node_id');
            $t->unsignedBigInteger('to_node_id');
            $t->integer('sort_no')->default(0);
            $ts($t);
        });
        Schema::create('df_node_input_config', function (Blueprint $t) use ($ts) {
            $t->id();
            $t->unsignedBigInteger('flow_id');
            $t->unsignedBigInteger('node_id');
            $t->unsignedBigInteger('data_source_id');
            $t->unsignedBigInteger('object_id')->nullable();
            $t->text('select_fields_json')->nullable();
            $t->text('filter_json')->nullable();
            $t->text('incremental_json')->nullable();
            $t->text('extra_json')->nullable();
            $ts($t);
        });
        Schema::create('df_node_aggregate_config', function (Blueprint $t) use ($ts) {
            $t->id();
            $t->unsignedBigInteger('flow_id');
            $t->unsignedBigInteger('node_id');
            $t->text('group_fields_json')->nullable();
            $t->text('aggregate_fields_json')->nullable();
            $t->text('having_json')->nullable();
            $t->text('extra_json')->nullable();
            $ts($t);
        });
        Schema::create('df_data_sources', function (Blueprint $t) use ($ts) {
            $t->id();
            $t->string('source_code');
            $t->string('source_name')->nullable();
            $t->string('source_type')->nullable();
            $t->string('source_category')->nullable();
            $t->string('connection_type')->nullable();
            $t->text('config_json')->nullable();
            $t->tinyInteger('status')->default(1);
            $ts($t);
        });
        $ds = DB::table('df_data_sources')->insertGetId(['app_id' => 2, 'company_id' => 11, 'source_code' => 'cube_2_29', 'config_json' => '{}']);
        DB::table('df_flow_nodes')->insert([
            ['id' => 1, 'flow_id' => 9, 'node_type' => 'input', 'app_id' => 2, 'company_id' => 11, 'config_json' => '{}'],
            ['id' => 2, 'flow_id' => 9, 'node_type' => 'aggregate', 'app_id' => 2, 'company_id' => 11, 'config_json' => '{}'],
            ['id' => 3, 'flow_id' => 9, 'node_type' => 'output', 'app_id' => 2, 'company_id' => 11, 'config_json' => '{}'],
        ]);
        DB::table('df_flow_edges')->insert([['flow_id' => 9, 'from_node_id' => 1, 'to_node_id' => 2], ['flow_id' => 9, 'from_node_id' => 2, 'to_node_id' => 3]]);
        DB::table('df_node_input_config')->insert(['flow_id' => 9, 'node_id' => 1, 'data_source_id' => $ds, 'object_id' => $ds, 'app_id' => 2]);
        DB::table('df_node_aggregate_config')->insert(['flow_id' => 9, 'node_id' => 2, 'app_id' => 2,
            'group_fields_json' => json_encode([['field_code' => 'member', 'field_name' => '用户姓名', 'field_type' => 'string', 'sort_order' => 0]]),
            'aggregate_fields_json' => json_encode([['alias_code' => 'm_0', 'alias_name' => '积分合计', 'field_code' => 'points', 'field_name' => '变动积分', 'field_type' => 'number', 'sort_order' => 0, 'aggregate_func' => 'sum']])]);
    }

    private function preview(array $columns, array $rows): void
    {
        $reader = Mockery::mock(DataSourcePreviewReader::class);
        $reader->shouldReceive('preview')->andReturn(['columns' => $columns, 'rows' => $rows]);
        $this->app->instance(DataSourcePreviewReader::class, $reader);
    }

    public function test_aggregate_columns_are_derived_without_rows(): void
    {
        $this->preview(['member', 'points'], []);
        $cols = app(OutputEffectiveColumnsResolver::class)->resolveColumnLabels(2, 9, 3, null);
        $this->assertCount(2, $cols, json_encode($cols, JSON_UNESCAPED_UNICODE));
        $this->assertContains('积分合计', $cols);
    }

    public function test_no_columns_and_no_rows_stays_empty(): void
    {
        $this->preview([], []);
        $this->assertSame([], app(OutputEffectiveColumnsResolver::class)->resolveColumnLabels(2, 9, 3, null));
    }

    public function test_with_rows_unchanged(): void
    {
        $this->preview(['member', 'points'], [['member' => '张三', 'points' => 3], ['member' => '张三', 'points' => 2]]);
        $cols = app(OutputEffectiveColumnsResolver::class)->resolveColumnLabels(2, 9, 3, null);
        $this->assertContains('积分合计', $cols);
        $this->assertCount(2, $cols);
    }
}
