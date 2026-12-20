<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 数据工厂操作审计：删除数据流等敏感操作落库，便于合规追溯。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('df_data_factory_audit_logs')) {
            Schema::create('df_data_factory_audit_logs', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID')->index();
                $table->unsignedBigInteger('app_id')->comment('应用ID')->index();
                $table->string('action', 64)->comment('动作编码，如 flow.delete')->index();
                $table->string('entity_type', 32)->comment('实体类型，如 flow')->index();
                $table->unsignedBigInteger('entity_id')->comment('实体主键（删除前快照中的业务 ID）')->index();
                $table->unsignedBigInteger('operator_id')->nullable()->comment('操作人用户 ID')->index();
                $table->string('request_ip', 45)->nullable()->comment('请求 IP');
                $table->json('detail_json')->nullable()->comment('详情 JSON：名称、编码、物理表列表等');
                $table->dateTime('created_at')->useCurrent()->comment('记录时间')->index();
                $table->comment('数据工厂-操作审计日志');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('df_data_factory_audit_logs');
    }
};
