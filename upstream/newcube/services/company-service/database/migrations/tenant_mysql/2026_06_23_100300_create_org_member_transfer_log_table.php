<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：成员转岗/部门变更主记录。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_member_transfer_log', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->comment('企业 ID');
            $table->unsignedBigInteger('iam_user_id')->comment('企业成员 ID');
            $table->unsignedBigInteger('user_id')->comment('平台 user_id 冗余');
            $table->string('transfer_type', 16)->comment('add_dept/remove_dept/change_primary/set_head/batch_adjust');
            $table->string('reason', 255)->nullable()->comment('转岗原因');
            $table->string('remark', 500)->nullable()->comment('备注');
            $table->unsignedBigInteger('operated_by_user_id')->comment('操作人 platform user_id');
            $table->timestamp('effective_at')->comment('生效时间');
            $table->json('snapshot_before')->nullable()->comment('变更前快照');
            $table->json('snapshot_after')->nullable()->comment('变更后快照');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['company_id', 'iam_user_id', 'created_at'], 'idx_transfer_log_user');
            $table->index(['company_id', 'effective_at'], 'idx_transfer_log_effective');

            $table->comment('成员转岗/部门变更主记录表');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_member_transfer_log');
    }
};
