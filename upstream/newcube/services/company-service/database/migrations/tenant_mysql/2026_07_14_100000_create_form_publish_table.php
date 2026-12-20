<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：栏目表单发布主记录（一个栏目一份当前发布配置）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('form_publish', function (Blueprint $table) {
            $table->id()->comment('主键');
            $table->unsignedBigInteger('company_id')->comment('企业ID');
            $table->unsignedBigInteger('system_app_id')->comment('业务系统ID，对应 system_apps.id（如 OA）');
            $table->unsignedBigInteger('column_id')->comment('栏目ID（表单节点，如招聘需求提报表单）');
            $table->unsignedBigInteger('definition_id')->nullable()->comment('表单设计定义ID，对应 form_designer_definitions.id，可空');
            $table->string('form_key', 64)->nullable()->comment('表单业务键，可空，便于跨库关联');
            $table->unsignedTinyInteger('status')->default(1)->comment('发布状态：1=已发布 0=已下线');
            $table->unsignedInteger('version')->default(1)->comment('发布版本号，每次成功发布自增1');
            $table->unsignedBigInteger('published_by')->nullable()->comment('发布人（iam_user.id 或平台用户ID）');
            $table->timestamp('published_at')->nullable()->comment('最近一次发布时间');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');

            $table->unique(['company_id', 'system_app_id', 'column_id'], 'uk_form_publish');
            $table->index(['company_id', 'system_app_id', 'status'], 'idx_form_publish_app');
            $table->index(['company_id', 'column_id'], 'idx_form_publish_column');

            $table->comment('栏目表单发布主记录（一个栏目一份当前发布配置）');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form_publish');
    }
};
