<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：组织架构部门树。
 *
 * 运行方式：由 {@see \App\Services\Tenant\TenantMysqlMigrationService} 在对应 company_{id} 库执行。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_dept', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->comment('企业 ID（冗余，便于审计）');
            $table->unsignedBigInteger('parent_id')->nullable()->comment('父部门 ID，根节点为 NULL');
            $table->string('name', 128)->comment('部门名称');
            $table->integer('sort_order')->default(0)->comment('同级排序');
            $table->unsignedTinyInteger('status')->default(1)->comment('1=启用 0=停用');
            $table->string('path', 512)->comment('物化路径，如 /1/3/8/');
            $table->unsignedTinyInteger('depth')->default(0)->comment('层级，根为 0');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'parent_id'], 'idx_org_dept_company_parent');
            $table->index(['company_id', 'status'], 'idx_org_dept_company_status');

            $table->comment('组织架构-部门树表');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_dept');
    }
};
