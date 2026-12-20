<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2-market: MG —— 应用市场内部口（数据迁移 bulk-patch、示例数据 demo-seed）的三张登记表。overlay 新增文件。
 *
 * 放在 forms-service 主库（和 docgen_idempotency 同一个库，不是企业库）：
 *   - 只建一次，不用给每个企业库建表，新开的企业也不用补；
 *   - 三张表都带 company_id，每个查询都按可信头里的企业过滤；
 *   - 写的是「谁、哪次迁移、哪条记录、旧值、新值」这种小行，量随市场安装次数增长，不随企业业务数据增长。
 * 没放 Mongo 的理由：主库是 MySQL，有唯一索引做幂等占位（Mongo 那边是按企业分库的，要按企业建集合和索引）；测试也能用 sqlite 跑。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 幂等占位：同一个企业、同一种操作、同一个 idempotency_key 只执行一次，再来返回第一次的结果
        if (! Schema::hasTable('market_instance_ops')) {
            Schema::create('market_instance_ops', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('company_id');
                $table->string('op', 32);                         // bulk_patch / bulk_patch_revert / demo_seed
                $table->string('idem_key', 120);
                $table->string('state', 16)->default('pending');  // pending / done
                $table->longText('result')->nullable();           // JSON：第一次的返回 data
                $table->timestamps();
                $table->unique(['company_id', 'op', 'idem_key'], 'uk_market_instance_ops');
            });
        }

        // 数据迁移日志：一条记录的一个字段一行。回滚按 migration_id 取每个（记录, 字段）最早那一行的旧值
        if (! Schema::hasTable('market_instance_patch_logs')) {
            Schema::create('market_instance_patch_logs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('company_id');
                $table->string('migration_id', 64);
                $table->string('idem_key', 120)->nullable();
                $table->unsignedBigInteger('system_id');
                $table->unsignedBigInteger('column_id');
                $table->unsignedBigInteger('definition_id');
                $table->string('instance_id', 24);
                $table->string('field_code', 64);
                $table->boolean('had_old')->default(true);        // 迁移前这个键在不在（不在时回滚写回 null）
                $table->longText('old_value')->nullable();        // JSON
                $table->longText('new_value')->nullable();        // JSON
                $table->unsignedBigInteger('operator_id')->default(0);
                $table->string('service_name', 64)->default('');
                $table->string('state', 16)->default('applied');  // applied / reverted
                $table->timestamp('reverted_at')->nullable();
                $table->timestamps();
                $table->index(['company_id', 'migration_id', 'state'], 'idx_market_patch_mig');
                $table->index(['company_id', 'instance_id'], 'idx_market_patch_inst');
            });
        }

        // 示例数据登记：按标签（market-demo:<installation_id>）一键清空
        if (! Schema::hasTable('market_demo_instances')) {
            Schema::create('market_demo_instances', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('company_id');
                $table->string('tag', 80);
                $table->unsignedBigInteger('system_id');
                $table->unsignedBigInteger('column_id');
                $table->unsignedBigInteger('definition_id');
                $table->string('instance_id', 24);
                $table->string('state', 16)->default('active');   // active / purged
                $table->timestamps();
                $table->index(['company_id', 'tag', 'state'], 'idx_market_demo_tag');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('market_demo_instances');
        Schema::dropIfExists('market_instance_patch_logs');
        Schema::dropIfExists('market_instance_ops');
    }
};
