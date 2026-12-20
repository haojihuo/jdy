<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：转岗记录明细行。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_member_transfer_log_item', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('transfer_log_id')->comment('转岗主记录 ID');
            $table->string('action', 16)->comment('add/remove/set_primary/unset_primary/set_head/unset_head');
            $table->unsignedBigInteger('dept_id')->comment('部门 ID');
            $table->string('dept_name', 128)->comment('部门名称快照');
            $table->boolean('is_dept_head')->nullable()->comment('变更后是否负责人');
            $table->boolean('is_primary')->nullable()->comment('变更后是否主部门');
            $table->timestamp('created_at')->useCurrent();

            $table->index('transfer_log_id', 'idx_transfer_item_log');

            $table->comment('转岗记录明细表');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_member_transfer_log_item');
    }
};
