<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('df_data_sources')) {
            Schema::create('df_data_sources', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID（共享库扩展预留）')->index();
                $table->unsignedBigInteger('app_id')->comment('所属应用ID')->index();
                $table->string('source_code', 64)->comment('数据源编码（应用内唯一）');
                $table->string('source_name', 128)->comment('数据源名称');
                $table->string('source_type', 32)->comment('数据源类型：internal_app/mysql/api/file')->index();
                $table->string('source_category', 32)->comment('数据源分类：platform/external/import');
                $table->string('connection_type', 32)->comment('连接方式：direct/proxy/pull/push');
                $table->json('config_json')->comment('连接配置JSON（地址、鉴权、参数等）');
                $table->tinyInteger('status')->default(1)->comment('状态：0禁用 1启用')->index();
                $table->string('description', 500)->nullable()->comment('描述');
                $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
                $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人ID');
                $table->dateTime('created_at')->useCurrent()->comment('创建时间');
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('更新时间');
                $table->unique(['app_id', 'source_code'], 'uk_df_data_sources_app_code');
                $table->comment('数据工厂-数据源主表');
            });
        }

        if (! Schema::hasTable('df_data_source_objects')) {
            Schema::create('df_data_source_objects', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID（共享库扩展预留）')->index();
                $table->unsignedBigInteger('app_id')->comment('所属应用ID')->index();
                $table->unsignedBigInteger('data_source_id')->comment('数据源ID')->index();
                $table->string('object_code', 64)->comment('对象编码（源内唯一）');
                $table->string('object_name', 128)->comment('对象名称');
                $table->string('object_type', 32)->comment('对象类型：table/view/api_resource/file_sheet');
                $table->string('origin_name', 128)->nullable()->comment('源端原始名称（表名/路径/sheet名）');
                $table->string('schema_name', 128)->nullable()->comment('模式名（数据库schema）');
                $table->json('primary_key_json')->nullable()->comment('主键信息JSON');
                $table->json('extra_json')->nullable()->comment('扩展配置JSON');
                $table->tinyInteger('status')->default(1)->comment('状态：0禁用 1启用');
                $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
                $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人ID');
                $table->dateTime('created_at')->useCurrent()->comment('创建时间');
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('更新时间');
                $table->unique(['data_source_id', 'object_code'], 'uk_df_source_objects_source_code');
                $table->foreign('data_source_id', 'fk_df_source_objects_source_id')->references('id')->on('df_data_sources');
                $table->comment('数据工厂-数据源对象表');
            });
        }

        if (! Schema::hasTable('df_data_source_fields')) {
            Schema::create('df_data_source_fields', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID（共享库扩展预留）')->index();
                $table->unsignedBigInteger('app_id')->comment('所属应用ID')->index();
                $table->unsignedBigInteger('data_source_id')->comment('数据源ID');
                $table->unsignedBigInteger('object_id')->comment('对象ID');
                $table->string('field_code', 64)->comment('字段编码');
                $table->string('field_name', 128)->comment('字段名称');
                $table->string('field_type', 64)->comment('字段类型（源端类型）');
                $table->integer('field_length')->nullable()->comment('字段长度');
                $table->integer('field_scale')->nullable()->comment('小数位');
                $table->tinyInteger('is_nullable')->default(1)->comment('是否可空：0否 1是');
                $table->tinyInteger('is_primary_key')->default(0)->comment('是否主键：0否 1是');
                $table->tinyInteger('is_partition_key')->default(0)->comment('是否分区键：0否 1是');
                $table->string('default_value', 255)->nullable()->comment('默认值（字符串表示）');
                $table->integer('sort_no')->default(0)->comment('字段顺序');
                $table->tinyInteger('status')->default(1)->comment('状态：0禁用 1启用');
                $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
                $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人ID');
                $table->dateTime('created_at')->useCurrent()->comment('创建时间');
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('更新时间');
                $table->unique(['object_id', 'field_code'], 'uk_df_source_fields_obj_code');
                $table->index(['data_source_id', 'object_id'], 'idx_df_source_fields_source_obj');
                $table->foreign('data_source_id', 'fk_df_source_fields_source_id')->references('id')->on('df_data_sources');
                $table->foreign('object_id', 'fk_df_source_fields_object_id')->references('id')->on('df_data_source_objects');
                $table->comment('数据工厂-数据源字段元数据表');
            });
        }

        if (! Schema::hasTable('df_flows')) {
            Schema::create('df_flows', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID（共享库扩展预留）')->index();
                $table->unsignedBigInteger('app_id')->comment('所属应用ID')->index();
                $table->string('flow_code', 64)->comment('数据流编码（应用内唯一）');
                $table->string('flow_name', 128)->comment('数据流名称');
                $table->string('flow_type', 32)->default('etl')->comment('数据流类型：etl/stream/report');
                $table->tinyInteger('status')->default(1)->comment('状态：0停用 1启用')->index();
                $table->json('canvas_json')->nullable()->comment('画布布局JSON（节点坐标、缩放等）');
                $table->string('description', 500)->nullable()->comment('描述');
                $table->dateTime('last_run_time')->nullable()->comment('最近运行时间');
                $table->string('last_run_status', 16)->nullable()->comment('最近运行状态：success/failed/running');
                $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
                $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人ID');
                $table->dateTime('created_at')->useCurrent()->comment('创建时间');
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('更新时间');
                $table->unique(['app_id', 'flow_code'], 'uk_df_flows_app_code');
                $table->index(['app_id', 'status'], 'idx_df_flows_app_status');
                $table->comment('数据工厂-数据流主表');
            });
        }

        if (! Schema::hasTable('df_flow_nodes')) {
            Schema::create('df_flow_nodes', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID（共享库扩展预留）')->index();
                $table->unsignedBigInteger('app_id')->comment('所属应用ID')->index();
                $table->unsignedBigInteger('flow_id')->comment('数据流ID')->index();
                $table->string('node_code', 64)->comment('节点编码（流内唯一）');
                $table->string('node_name', 128)->comment('节点名称');
                $table->string('node_type', 32)->comment('节点类型：input/join/aggregate/filter/output');
                $table->decimal('pos_x', 12, 2)->default(0)->comment('画布X坐标');
                $table->decimal('pos_y', 12, 2)->default(0)->comment('画布Y坐标');
                $table->json('config_json')->nullable()->comment('节点通用配置JSON');
                $table->integer('sort_no')->default(0)->comment('节点排序号');
                $table->tinyInteger('status')->default(1)->comment('状态：0停用 1启用');
                $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
                $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人ID');
                $table->dateTime('created_at')->useCurrent()->comment('创建时间');
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('更新时间');
                $table->unique(['flow_id', 'node_code'], 'uk_df_flow_nodes_flow_code');
                $table->index(['flow_id', 'node_type'], 'idx_df_flow_nodes_flow_type');
                $table->foreign('flow_id', 'fk_df_flow_nodes_flow_id')->references('id')->on('df_flows');
                $table->comment('数据工厂-数据流节点表');
            });
        }

        if (! Schema::hasTable('df_flow_edges')) {
            Schema::create('df_flow_edges', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID（共享库扩展预留）')->index();
                $table->unsignedBigInteger('app_id')->comment('所属应用ID')->index();
                $table->unsignedBigInteger('flow_id')->comment('数据流ID');
                $table->string('edge_code', 64)->comment('连线编码（流内唯一）');
                $table->unsignedBigInteger('from_node_id')->comment('起始节点ID');
                $table->unsignedBigInteger('to_node_id')->comment('目标节点ID');
                $table->string('from_port', 32)->nullable()->comment('起始端口标识');
                $table->string('to_port', 32)->nullable()->comment('目标端口标识');
                $table->json('condition_json')->nullable()->comment('连线条件JSON（可选）');
                $table->integer('sort_no')->default(0)->comment('连线排序号');
                $table->tinyInteger('status')->default(1)->comment('状态：0停用 1启用');
                $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
                $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人ID');
                $table->dateTime('created_at')->useCurrent()->comment('创建时间');
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('更新时间');
                $table->unique(['flow_id', 'edge_code'], 'uk_df_flow_edges_flow_code');
                $table->index(['flow_id', 'from_node_id', 'to_node_id'], 'idx_df_flow_edges_flow_from_to');
                $table->foreign('flow_id', 'fk_df_flow_edges_flow_id')->references('id')->on('df_flows');
                $table->foreign('from_node_id', 'fk_df_flow_edges_from_node_id')->references('id')->on('df_flow_nodes');
                $table->foreign('to_node_id', 'fk_df_flow_edges_to_node_id')->references('id')->on('df_flow_nodes');
                $table->comment('数据工厂-数据流节点连线表');
            });
        }

        if (! Schema::hasTable('df_node_input_config')) {
            Schema::create('df_node_input_config', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID（共享库扩展预留）')->index();
                $table->unsignedBigInteger('app_id')->comment('所属应用ID');
                $table->unsignedBigInteger('flow_id')->comment('数据流ID');
                $table->unsignedBigInteger('node_id')->comment('节点ID（node_type=input）');
                $table->unsignedBigInteger('data_source_id')->comment('数据源ID');
                $table->unsignedBigInteger('object_id')->comment('数据源对象ID');
                $table->json('select_fields_json')->nullable()->comment('选择字段JSON');
                $table->json('filter_json')->nullable()->comment('输入过滤条件JSON');
                $table->json('incremental_json')->nullable()->comment('增量抽取配置JSON');
                $table->json('extra_json')->nullable()->comment('扩展配置JSON');
                $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
                $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人ID');
                $table->dateTime('created_at')->useCurrent()->comment('创建时间');
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('更新时间');
                $table->unique(['node_id'], 'uk_df_node_input_node');
                $table->index(['app_id', 'flow_id'], 'idx_df_node_input_app_flow');
                $table->index(['data_source_id', 'object_id'], 'idx_df_node_input_source_object');
                $table->foreign('flow_id', 'fk_df_node_input_flow_id')->references('id')->on('df_flows');
                $table->foreign('node_id', 'fk_df_node_input_node_id')->references('id')->on('df_flow_nodes');
                $table->foreign('data_source_id', 'fk_df_node_input_source_id')->references('id')->on('df_data_sources');
                $table->foreign('object_id', 'fk_df_node_input_object_id')->references('id')->on('df_data_source_objects');
                $table->comment('数据工厂-输入节点配置表');
            });
        }

        if (! Schema::hasTable('df_node_join_config')) {
            Schema::create('df_node_join_config', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID（共享库扩展预留）')->index();
                $table->unsignedBigInteger('app_id')->comment('所属应用ID');
                $table->unsignedBigInteger('flow_id')->comment('数据流ID');
                $table->unsignedBigInteger('node_id')->comment('节点ID（node_type=join）');
                $table->string('join_type', 16)->comment('关联类型：inner/left/right/full');
                $table->unsignedBigInteger('left_node_id')->comment('左输入节点ID');
                $table->unsignedBigInteger('right_node_id')->comment('右输入节点ID');
                $table->json('join_conditions_json')->comment('关联条件JSON');
                $table->json('select_fields_json')->nullable()->comment('输出字段配置JSON');
                $table->json('post_filter_json')->nullable()->comment('关联后过滤JSON');
                $table->json('extra_json')->nullable()->comment('扩展配置JSON');
                $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
                $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人ID');
                $table->dateTime('created_at')->useCurrent()->comment('创建时间');
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('更新时间');
                $table->unique(['node_id'], 'uk_df_node_join_node');
                $table->index(['app_id', 'flow_id'], 'idx_df_node_join_app_flow');
                $table->index(['left_node_id', 'right_node_id'], 'idx_df_node_join_left_right');
                $table->foreign('flow_id', 'fk_df_node_join_flow_id')->references('id')->on('df_flows');
                $table->foreign('node_id', 'fk_df_node_join_node_id')->references('id')->on('df_flow_nodes');
                $table->comment('数据工厂-关联节点配置表');
            });
        }

        if (! Schema::hasTable('df_node_aggregate_config')) {
            Schema::create('df_node_aggregate_config', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID（共享库扩展预留）')->index();
                $table->unsignedBigInteger('app_id')->comment('所属应用ID');
                $table->unsignedBigInteger('flow_id')->comment('数据流ID');
                $table->unsignedBigInteger('node_id')->comment('节点ID（node_type=aggregate）');
                $table->json('group_fields_json')->comment('分组字段JSON');
                $table->json('aggregate_fields_json')->comment('聚合字段表达式JSON');
                $table->json('having_json')->nullable()->comment('HAVING条件JSON');
                $table->json('extra_json')->nullable()->comment('扩展配置JSON');
                $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
                $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人ID');
                $table->dateTime('created_at')->useCurrent()->comment('创建时间');
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('更新时间');
                $table->unique(['node_id'], 'uk_df_node_aggregate_node');
                $table->index(['app_id', 'flow_id'], 'idx_df_node_aggregate_app_flow');
                $table->foreign('flow_id', 'fk_df_node_aggregate_flow_id')->references('id')->on('df_flows');
                $table->foreign('node_id', 'fk_df_node_aggregate_node_id')->references('id')->on('df_flow_nodes');
                $table->comment('数据工厂-聚合节点配置表');
            });
        }

        if (! Schema::hasTable('df_node_filter_config')) {
            Schema::create('df_node_filter_config', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID（共享库扩展预留）')->index();
                $table->unsignedBigInteger('app_id')->comment('所属应用ID');
                $table->unsignedBigInteger('flow_id')->comment('数据流ID');
                $table->unsignedBigInteger('node_id')->comment('节点ID（node_type=filter）');
                $table->json('filter_conditions_json')->nullable()->comment('过滤条件JSON');
                $table->json('clean_rules_json')->nullable()->comment('清洗规则JSON');
                $table->tinyInteger('dedup_enabled')->default(0)->comment('是否启用去重：0否 1是');
                $table->json('dedup_keys_json')->nullable()->comment('去重键JSON');
                $table->json('extra_json')->nullable()->comment('扩展配置JSON');
                $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
                $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人ID');
                $table->dateTime('created_at')->useCurrent()->comment('创建时间');
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('更新时间');
                $table->unique(['node_id'], 'uk_df_node_filter_node');
                $table->index(['app_id', 'flow_id'], 'idx_df_node_filter_app_flow');
                $table->foreign('flow_id', 'fk_df_node_filter_flow_id')->references('id')->on('df_flows');
                $table->foreign('node_id', 'fk_df_node_filter_node_id')->references('id')->on('df_flow_nodes');
                $table->comment('数据工厂-过滤清洗去重节点配置表');
            });
        }

        if (! Schema::hasTable('df_node_output_config')) {
            Schema::create('df_node_output_config', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID（共享库扩展预留）')->index();
                $table->unsignedBigInteger('app_id')->comment('所属应用ID');
                $table->unsignedBigInteger('flow_id')->comment('数据流ID');
                $table->unsignedBigInteger('node_id')->comment('节点ID（node_type=output）');
                $table->string('output_mode', 32)->comment('输出模式：result_table/mysql/api/file');
                $table->string('dataset_name', 128)->comment('数据集名称');
                $table->string('target_table_name', 128)->nullable()->comment('目标物理表名');
                $table->string('write_mode', 32)->default('replace')->comment('写入模式：replace/append/upsert');
                $table->json('partition_json')->nullable()->comment('分区策略JSON');
                $table->integer('batch_size')->default(1000)->comment('批量写入条数');
                $table->json('extra_json')->nullable()->comment('扩展配置JSON');
                $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
                $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人ID');
                $table->dateTime('created_at')->useCurrent()->comment('创建时间');
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('更新时间');
                $table->unique(['node_id'], 'uk_df_node_output_node');
                $table->index(['app_id', 'flow_id'], 'idx_df_node_output_app_flow');
                $table->index(['dataset_name'], 'idx_df_node_output_dataset');
                $table->foreign('flow_id', 'fk_df_node_output_flow_id')->references('id')->on('df_flows');
                $table->foreign('node_id', 'fk_df_node_output_node_id')->references('id')->on('df_flow_nodes');
                $table->comment('数据工厂-输出节点配置表');
            });
        }

        if (! Schema::hasTable('df_flow_runs')) {
            Schema::create('df_flow_runs', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID（共享库扩展预留）')->index();
                $table->unsignedBigInteger('app_id')->comment('所属应用ID');
                $table->unsignedBigInteger('flow_id')->comment('数据流ID')->index();
                $table->string('run_no', 64)->comment('运行批次号（全局唯一）');
                $table->string('run_type', 16)->comment('运行类型：test/manual');
                $table->string('trigger_source', 32)->nullable()->comment('触发来源：ui/api/schedule');
                $table->string('status', 16)->comment('运行状态：pending/running/success/failed/cancelled')->index();
                $table->dateTime('start_time')->nullable()->comment('开始时间')->index();
                $table->dateTime('end_time')->nullable()->comment('结束时间');
                $table->bigInteger('duration')->nullable()->comment('耗时毫秒');
                $table->json('input_summary_json')->nullable()->comment('输入统计JSON');
                $table->json('output_summary_json')->nullable()->comment('输出统计JSON');
                $table->text('error_message')->nullable()->comment('错误信息');
                $table->unsignedBigInteger('result_table_id')->nullable()->comment('结果表注册ID');
                $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
                $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人ID');
                $table->dateTime('created_at')->useCurrent()->comment('创建时间');
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('更新时间');
                $table->unique(['run_no'], 'uk_df_flow_runs_run_no');
                $table->index(['app_id', 'flow_id', 'status'], 'idx_df_flow_runs_app_flow_status');
                $table->foreign('flow_id', 'fk_df_flow_runs_flow_id')->references('id')->on('df_flows');
                $table->comment('数据工厂-数据流执行记录表');
            });
        }

        if (! Schema::hasTable('df_flow_run_logs')) {
            Schema::create('df_flow_run_logs', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID（共享库扩展预留）')->index();
                $table->unsignedBigInteger('app_id')->comment('所属应用ID');
                $table->unsignedBigInteger('run_id')->comment('运行ID')->index();
                $table->unsignedBigInteger('flow_id')->comment('数据流ID');
                $table->unsignedBigInteger('node_id')->nullable()->comment('节点ID（可空，表示全局日志）');
                $table->string('log_level', 16)->comment('日志级别：DEBUG/INFO/WARN/ERROR');
                $table->dateTime('log_time')->comment('日志时间')->index();
                $table->string('message', 1000)->comment('日志消息');
                $table->json('detail_json')->nullable()->comment('日志详情JSON（上下文、统计、堆栈）');
                $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
                $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人ID');
                $table->dateTime('created_at')->useCurrent()->comment('创建时间');
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('更新时间');
                $table->index(['app_id', 'run_id'], 'idx_df_flow_run_logs_app_run');
                $table->index(['flow_id', 'node_id'], 'idx_df_flow_run_logs_flow_node');
                $table->foreign('run_id', 'fk_df_flow_run_logs_run_id')->references('id')->on('df_flow_runs');
                $table->foreign('flow_id', 'fk_df_flow_run_logs_flow_id')->references('id')->on('df_flows');
                $table->comment('数据工厂-数据流执行日志表');
            });
        }

        if (! Schema::hasTable('df_result_tables')) {
            Schema::create('df_result_tables', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID（共享库扩展预留）')->index();
                $table->unsignedBigInteger('app_id')->comment('所属应用ID')->index();
                $table->unsignedBigInteger('flow_id')->comment('来源数据流ID');
                $table->string('dataset_name', 128)->comment('结果数据集名称');
                $table->string('dataset_code', 64)->comment('结果数据集编码（应用内唯一）');
                $table->string('table_name', 128)->comment('物理结果表名');
                $table->string('table_comment', 500)->nullable()->comment('结果表说明');
                $table->string('storage_type', 32)->default('mysql')->comment('存储类型：mysql');
                $table->dateTime('last_update_time')->nullable()->comment('最近更新时间')->index();
                $table->unsignedBigInteger('last_run_id')->nullable()->comment('最近成功运行ID');
                $table->tinyInteger('status')->default(1)->comment('状态：0停用 1启用');
                $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
                $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人ID');
                $table->dateTime('created_at')->useCurrent()->comment('创建时间');
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('更新时间');
                $table->unique(['app_id', 'dataset_code'], 'uk_df_result_tables_app_dataset_code');
                $table->unique(['table_name'], 'uk_df_result_tables_table_name');
                $table->index(['app_id', 'flow_id'], 'idx_df_result_tables_app_flow');
                $table->foreign('flow_id', 'fk_df_result_tables_flow_id')->references('id')->on('df_flows');
                $table->comment('数据工厂-结果数据集注册表');
            });
        }

        if (! Schema::hasTable('df_result_table_fields')) {
            Schema::create('df_result_table_fields', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID（共享库扩展预留）')->index();
                $table->unsignedBigInteger('app_id')->comment('所属应用ID')->index();
                $table->unsignedBigInteger('result_table_id')->comment('结果表注册ID');
                $table->string('field_code', 64)->comment('字段编码');
                $table->string('field_name', 128)->comment('字段名称');
                $table->string('field_type', 64)->comment('字段类型');
                $table->integer('field_length')->nullable()->comment('字段长度');
                $table->integer('field_scale')->nullable()->comment('小数位');
                $table->tinyInteger('is_nullable')->default(1)->comment('是否可空：0否 1是');
                $table->tinyInteger('is_primary_key')->default(0)->comment('是否主键：0否 1是');
                $table->string('source_expr', 500)->nullable()->comment('来源表达式（来源字段/函数）');
                $table->integer('sort_no')->default(0)->comment('字段顺序');
                $table->tinyInteger('status')->default(1)->comment('状态：0停用 1启用');
                $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
                $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人ID');
                $table->dateTime('created_at')->useCurrent()->comment('创建时间');
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('更新时间');
                $table->unique(['result_table_id', 'field_code'], 'uk_df_result_fields_table_code');
                $table->index(['result_table_id', 'sort_no'], 'idx_df_result_fields_table_sort');
                $table->foreign('result_table_id', 'fk_df_result_fields_result_table_id')->references('id')->on('df_result_tables');
                $table->comment('数据工厂-结果表字段注册表');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('df_result_table_fields');
        Schema::dropIfExists('df_result_tables');
        Schema::dropIfExists('df_flow_run_logs');
        Schema::dropIfExists('df_flow_runs');
        Schema::dropIfExists('df_node_output_config');
        Schema::dropIfExists('df_node_filter_config');
        Schema::dropIfExists('df_node_aggregate_config');
        Schema::dropIfExists('df_node_join_config');
        Schema::dropIfExists('df_node_input_config');
        Schema::dropIfExists('df_flow_edges');
        Schema::dropIfExists('df_flow_nodes');
        Schema::dropIfExists('df_flows');
        Schema::dropIfExists('df_data_source_fields');
        Schema::dropIfExists('df_data_source_objects');
        Schema::dropIfExists('df_data_sources');
    }
};

