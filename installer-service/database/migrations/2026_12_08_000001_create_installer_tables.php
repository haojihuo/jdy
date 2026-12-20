<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 安装器任务表、进度日志表。
 * 一期 4 种任务：sandbox_clone / delegation_snapshot / delegation_publish / delegation_rollback（契约 §7）。
 * journal_json 在发布过程中**每写一步就落库**：worker 被杀时，下一轮能按已落库的补偿记录自动回滚，生产不会停在半合并状态。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installer_tasks', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 32);
            // PENDING → RUNNING → SUCCEEDED | FAILED | COMPENSATED（发布失败已自动回滚）| COMPENSATE_INCOMPLETE | CANCELLED
            $t->string('status', 24)->default('PENDING');
            $t->string('idempotency_key', 128)->unique();
            $t->unsignedBigInteger('company_id')->default(0)->comment('客户（生产）企业');
            $t->unsignedBigInteger('sandbox_company_id')->default(0);
            $t->unsignedBigInteger('delegation_id')->default(0);
            $t->json('payload');
            $t->json('result')->nullable();
            $t->longText('journal_json')->nullable()->comment('发布的补偿记录，逐步落库');
            $t->unsignedTinyInteger('progress')->default(0);
            $t->text('error')->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->unsignedInteger('next_seq')->default(1);
            $t->string('requested_by', 64)->nullable()->comment('调用方服务名');
            $t->timestamp('heartbeat_at')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'id']);
            $t->index(['delegation_id', 'id']);
        });

        Schema::create('installer_task_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('task_id');
            $t->unsignedInteger('seq');
            $t->string('level', 10)->default('info');
            $t->string('step', 40)->nullable();
            $t->text('msg');
            $t->timestamp('created_at')->nullable();
            $t->unique(['task_id', 'seq']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('installer_task_logs');
        Schema::dropIfExists('installer_tasks');
    }
};
