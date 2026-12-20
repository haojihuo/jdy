<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 委托第二批 W1（G §5 ①⑥）：沙箱发布 / 回滚的「残留清理队列」。
 * 来源：发布失败自动回滚不完整（COMPENSATE_INCOMPLETE）、企业回滚不完整（ROLLBACK_INCOMPLETE）里撤不掉的每一条。
 *   entry_json 有值 = 带着 installer 的补偿记录，可以「重试」（双人确认后建 installer residual_cleanup 任务逐条重做）；
 *   entry_json 为空 = 只有文字说明（与快照不一致的对象、G 第一批留下的老记录），只能人工处理后「标记已处理」（同样双人确认）。
 * status：OPEN → EXECUTING（重试任务在跑）→ RESOLVED；或 OPEN → DISMISSED（人工处理完，双人确认后关闭）。重试失败回到 OPEN（attempts+1，last_error）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sbx_residuals', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('delegation_id')->index();
            $t->unsignedBigInteger('publish_id')->nullable()->index();
            $t->unsignedBigInteger('origin_company_id');
            $t->string('source', 24)->comment('publish_compensate | rollback | legacy');
            $t->string('op', 32)->nullable()->comment('补偿记录类型（entry_json.op），人工项为空');
            $t->string('label', 255);
            $t->text('message');
            $t->json('entry_json')->nullable();
            $t->string('status', 16)->default('OPEN');
            $t->unsignedBigInteger('review_id')->nullable()->comment('最近一张双人审核单 pt_admin_requests.id');
            $t->unsignedBigInteger('task_id')->nullable()->comment('最近一次 residual_cleanup 任务');
            $t->unsignedInteger('attempts')->default(0);
            $t->string('last_error', 500)->nullable();
            $t->string('resolution', 500)->nullable();
            $t->unsignedBigInteger('resolved_by')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->string('uid', 64)->unique()->comment('幂等：同一来源同一条只建一次');
            $t->timestamps();
            $t->index(['status', 'id'], 'idx_sbx_residuals_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sbx_residuals');
    }
};
