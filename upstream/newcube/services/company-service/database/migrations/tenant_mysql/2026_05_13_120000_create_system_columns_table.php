<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库业务表：系统应用栏目（分组 + 真实栏目）。
 *
 * - 统一存储分组(group)与真实栏目(form/dashboard/aggregate/...)，前端不再用 local-*；
 * - parent_id + sort_no 维护树关系；sort_no 使用 decimal 便于「相对位置」中点插入；
 * - 软删除，状态机 draft -> active；
 * - client_node_id 用于幂等防重复创建；version 用作乐观锁。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_columns', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('system_app_id')->comment('关联 system_apps.id');
            $table->unsignedBigInteger('parent_id')->nullable()->comment('父节点 ID，根为 NULL');
            $table->string('node_type', 32)->comment('group/form/dashboard/aggregate/flow_form');
            $table->string('name', 100)->comment('节点名称');
            $table->decimal('sort_no', 20, 10)->default(0)->comment('同级排序，中点法');
            $table->string('code', 64)->nullable()->comment('业务编码，服务端生成 col_{id}');
            $table->string('status', 16)->default('draft')->comment('draft/active');
            $table->string('client_node_id', 64)->nullable()->comment('幂等键：前端临时 ID');
            $table->unsignedBigInteger('created_by_user_id')->comment('创建人 users.id');
            $table->unsignedBigInteger('updated_by_user_id')->comment('最近修改人 users.id');
            $table->unsignedInteger('version')->default(1)->comment('行级乐观锁');
            $table->timestamp('deleted_at')->nullable()->comment('软删除');
            $table->timestamps();

            $table->index(['system_app_id', 'parent_id', 'sort_no'], 'idx_app_parent_sort');
            $table->index(['system_app_id', 'node_type'], 'idx_app_type');
            $table->unique('code', 'uniq_code');
            $table->unique(['system_app_id', 'client_node_id'], 'uniq_app_client_node');
            $table->index('deleted_at', 'idx_deleted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_columns');
    }
};
