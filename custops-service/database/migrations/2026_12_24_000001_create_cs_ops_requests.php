<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Y2 客户运维动作（契约 product/24 Y2、admin-plan/A2 §3.4 C7）：运维单 发起 → 复核 → 执行 → 结果。
 * 提交人 / 复核人按 staff_id 判（F2，兼容 user_id：任一相同即视为同一人）。参数在发起时冻结（params），执行只用它。
 * 执行结果 result / error_*；通知客户 notify_*（站内信，失败由 custops:ops-notify 每分钟重试）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cs_ops_requests', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('action', 32);
            $t->string('level', 4);                       // L2 / L3（按动作与参数定，发起时冻结）
            $t->string('perm', 96);                       // F2 权限点（发起时冻结）
            $t->json('params');                           // 冻结的执行参数
            $t->json('before')->nullable();               // 发起时的现状（来自快照 / 下游），给复核人看 diff
            $t->string('reason', 500);
            // pending → approved（executing）→ succeeded | failed；或 rejected / withdrawn / expired
            $t->string('status', 16)->default('pending');
            $t->unsignedBigInteger('submitted_by_user');
            $t->unsignedBigInteger('submitted_by_staff')->nullable();
            $t->boolean('submit_2fa')->default(false);
            $t->timestamp('submitted_at')->nullable();
            $t->unsignedBigInteger('reviewed_by_user')->nullable();
            $t->unsignedBigInteger('reviewed_by_staff')->nullable();
            $t->boolean('review_2fa')->default(false);
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->timestamp('expires_at')->nullable();      // 待审有效期
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('executed_at')->nullable();
            $t->json('result')->nullable();
            $t->string('error_code', 64)->nullable();
            $t->string('error_message', 500)->nullable();
            $t->boolean('outcome_unknown')->default(false); // 下游超时 / 5xx：结果未知，可由复核人「重试执行」（幂等键相同）
            $t->boolean('notify')->default(false);
            $t->string('notify_status', 16)->default('none'); // none / pending / sent / failed / skipped
            $t->unsignedSmallInteger('notify_attempts')->default(0);
            $t->timestamp('notify_next_at')->nullable();
            $t->string('notify_error', 200)->nullable();
            $t->timestamps();

            $t->index(['company_id', 'status']);
            $t->index(['status', 'id']);
            $t->index(['notify_status', 'notify_next_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cs_ops_requests');
    }
};
