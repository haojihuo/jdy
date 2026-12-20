<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 推广佣金分成规则改为双审（FD2 遗留 P2-1）：规则修改先记变更单，另一位平台管理员复核通过才生成新版本（commission_rule_sets）。
 * 只新建表，不改已有表；重跑安全。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('commission_rule_changes')) {
            return;
        }
        Schema::create('commission_rule_changes', function (Blueprint $t): void {
            $t->id();
            $t->unsignedInteger('base_version');               // 提交时的当前版本；复核时版本变了就拒绝通过（STALE_VERSION）
            $t->text('rules');                                 // 提交的整套规则 JSON [{revenue_type, tier_code, rate_bp}]
            $t->string('note', 255)->nullable();
            $t->string('status', 12)->default('PENDING');      // PENDING / APPROVED / REJECTED
            $t->unsignedBigInteger('requested_by');
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 255)->nullable();        // 通过备注 / 拒绝原因
            $t->unsignedInteger('result_version')->nullable(); // 通过后生成的版本号
            $t->timestamps();
            $t->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_rule_changes');
    }
};
