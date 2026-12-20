<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 自动生成（流程办结后生成下一张单）：
 *   dg_rules.auto_since   规则的自动生成从什么时候起算（启用、打开自动生成、改了触发时机时写成当时的时间）；
 *                         在这之前结束的流程不补生成。为空 = 没开自动生成。
 *   dg_triggers           触发记账：「哪条规则 + 哪个审批实例」只记一次，记上了就不会再触发第二次。
 *                         一行就是规则列表里「最近的自动生成」的一条。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dg_rules', function (Blueprint $table) {
            $table->timestamp('auto_since')->nullable()->after('config');
        });

        Schema::create('dg_triggers', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('rule_id');
            $table->unsignedBigInteger('source_system_id');
            $table->unsignedBigInteger('source_column_id');
            $table->unsignedBigInteger('instance_id');                 // 审批实例号（审批服务按系统分表，所以和系统号一起才唯一）
            $table->string('source_record_id', 24);                    // 来源单据（表单记录号）
            $table->string('record_title', 60)->nullable();            // 给人认的一句话，处理时填
            $table->string('flow_status', 16);                         // approved / rejected
            $table->timestamp('ended_at')->nullable();                 // 流程结束的时间
            $table->unsignedBigInteger('initiator_id')->default(0);
            $table->string('status', 16)->default('pending');          // pending 等处理 / queued 已排生成任务 / done 生成完 / skipped 不用生成 / failed 没成
            $table->string('reason', 500)->nullable();                 // skipped、failed 时给人看的原因
            $table->unsignedBigInteger('job_id')->nullable();          // 排出来的生成任务
            $table->unsignedInteger('retry_no')->default(0);           // 人点了几次重试（生成任务的防重复凭证跟着换）
            $table->unsignedInteger('tries')->default(0);              // 暂时问不到平台时试了几次
            $table->timestamp('locked_at')->nullable();                // worker 认领；也当「过一会儿再试」的起点
            $table->timestamps();
            $table->unique(['company_id', 'rule_id', 'source_system_id', 'instance_id'], 'dg_triggers_instance_unique');
            $table->index(['company_id', 'rule_id', 'id'], 'dg_triggers_rule_idx');
            $table->index(['company_id', 'job_id'], 'dg_triggers_job_idx');
            $table->index(['status', 'id'], 'dg_triggers_claim_idx');  // worker 认领：跨企业
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dg_triggers');
        Schema::table('dg_rules', function (Blueprint $table) {
            $table->dropColumn('auto_since');
        });
    }
};
