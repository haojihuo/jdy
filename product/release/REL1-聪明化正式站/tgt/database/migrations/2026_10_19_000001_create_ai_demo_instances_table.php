<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 演示数据账本：ai-service 往租户表单里写过的每一条演示数据都记一行。
 *
 * 这是「清除演示数据」唯一的依据 —— 清除时只按账本逐条软删，绝不按任何条件去
 * 租户库里「查出来删」。forms-service 不打演示标记（上游代码不动），所以除了
 * 这张表没有别的办法区分演示数据和真实数据。
 *
 * 行只增不删：删成功标 deleted_at，留痕可查；delete_reason 记是人工清除、
 * 系统回滚还是上游已不存在。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_demo_instances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('session_id');
            $table->unsignedBigInteger('system_id');
            $table->unsignedBigInteger('definition_id');
            $table->unsignedBigInteger('column_id')->default(0);
            $table->string('form_key', 120)->default('');
            $table->char('mongo_instance_id', 24);
            $table->unsignedBigInteger('index_id')->default(0);
            $table->unsignedBigInteger('created_by')->default(0);
            $table->unsignedBigInteger('approval_instance_id')->nullable();
            // null = 不走审批；running / approved / rejected / revoked / stuck
            $table->string('approval_status', 16)->nullable();
            $table->uuid('batch');
            $table->timestamp('deleted_at')->nullable();
            // cleared（人工清除）/ gone（上游已不存在）/ system_rolled_back（整套系统回滚）
            $table->string('delete_reason', 32)->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'system_id', 'mongo_instance_id'], 'ai_demo_instances_identity');
            $table->index(['session_id', 'deleted_at']);
            $table->index(['company_id', 'system_id', 'deleted_at'], 'ai_demo_instances_live');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_demo_instances');
    }
};
