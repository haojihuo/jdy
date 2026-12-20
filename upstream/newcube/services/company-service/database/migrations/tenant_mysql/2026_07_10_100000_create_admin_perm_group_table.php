<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：管理员权限分组（按 domain：cloud / basic）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_perm_group', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->comment('企业 ID');
            $table->string('domain', 32)->comment('权限域：cloud / basic');
            $table->string('name', 64)->comment('分组名');
            $table->integer('sort_order')->default(0)->comment('排序');
            $table->unsignedTinyInteger('status')->default(1)->comment('1=启用 0=停用');
            $table->unsignedBigInteger('created_by')->nullable()->comment('创建人 platform user_id');
            $table->timestamps();

            $table->index(['company_id', 'domain'], 'idx_admin_perm_group_domain');
            $table->comment('管理员权限分组');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_perm_group');
    }
};
