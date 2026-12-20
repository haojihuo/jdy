<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：企业成员主档（一用户一企业一行）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('iam_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->comment('企业 ID');
            $table->unsignedBigInteger('user_id')->comment('平台 users.id');
            $table->string('employee_no', 32)->nullable()->comment('工号，企业内唯一');
            $table->string('display_name', 64)->comment('展示姓名');
            $table->string('email', 128)->nullable()->comment('邮箱');
            $table->string('permission_level', 16)->default('employee')->comment('super_admin/admin/employee');
            $table->unsignedBigInteger('primary_dept_id')->nullable()->comment('主部门冗余');
            $table->unsignedTinyInteger('employment_status')->default(1)->comment('1=在职 2=离职');
            $table->string('remark', 255)->nullable()->comment('备注');
            $table->unsignedBigInteger('created_by')->nullable()->comment('创建人 platform user_id');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'user_id'], 'uk_iam_user_company_user');
            $table->unique(['company_id', 'employee_no'], 'uk_iam_user_employee_no');
            $table->index(['company_id', 'primary_dept_id'], 'idx_iam_user_primary_dept');
            $table->index(['company_id', 'permission_level'], 'idx_iam_user_permission');

            $table->comment('企业成员主档表（一用户一企业一行）');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iam_user');
    }
};
