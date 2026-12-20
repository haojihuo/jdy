<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 回写（目标单据生成出来 / 流程通过 / 被拒绝时，把结果写到上游单据的只读字段上）：
 *   dg_rules.writeback_since   规则里「流程通过 / 被拒绝时」的回写从什么时候起算（启用、加上这类回写时写成当时的时间）；
 *                              在这之前结束的流程不补。为空 = 规则没有这类回写。
 *   dg_writebacks              一行 = 一次要做的回写：「哪条规则的哪一条回写 + 哪张目标单据 + 哪个事件」只记一次。
 *                              一行就是规则列表里「最近的回写」的一条。
 *   dg_writeback_marks         上游单据的每个字段最后一次是被哪个事件写的：晚到的旧事件见到更新的记号就不写。
 *
 * 不建外键（和别的表一样，靠企业号 + 编号相连）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('dg_rules', 'writeback_since')) {
            Schema::table('dg_rules', function (Blueprint $table) {
                $table->timestamp('writeback_since')->nullable()->after('auto_since');
            });
        }

        if (! Schema::hasTable('dg_writebacks')) {
            Schema::create('dg_writebacks', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('rule_id');
                $table->string('wb_key', 16);                              // 规则里这一条回写的标识（config.writebacks[].key）
                $table->string('event', 16);                               // generated / approved / rejected
                $table->unsignedBigInteger('dst_system_id');               // 触发它的目标单据
                $table->unsignedBigInteger('dst_column_id');
                $table->string('dst_record_id', 24);
                $table->unsignedBigInteger('instance_id')->default(0);     // 审批实例号（generated 是 0）
                $table->timestamp('event_at')->nullable();                 // 事件发生的时间：单据生成出来 / 流程结束
                $table->string('record_title', 60)->nullable();            // 目标单据给人认的一句话，执行时填
                $table->string('status', 16)->default('pending');          // pending 等处理 / done 写了 / skipped 不用写 / failed 没成
                $table->string('reason', 500)->nullable();                 // skipped、failed 时给人看的原因
                $table->json('result')->nullable();                        // 写了哪几张上游单据的哪些字段
                $table->unsignedInteger('tries')->default(0);              // 暂时问不到平台时试了几次
                $table->timestamp('locked_at')->nullable();                // worker 认领；也当「过一会儿再试」的起点
                $table->timestamps();
                $table->unique(['company_id', 'rule_id', 'wb_key', 'event', 'dst_record_id'], 'dg_writebacks_event_unique');
                $table->index(['company_id', 'rule_id', 'id'], 'dg_writebacks_rule_idx');
                $table->index(['status', 'id'], 'dg_writebacks_claim_idx');   // worker 认领：跨企业
            });
        }

        if (! Schema::hasTable('dg_writeback_marks')) {
            Schema::create('dg_writeback_marks', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('system_id');                   // 被写的上游单据
                $table->unsignedBigInteger('column_id');
                $table->string('record_id', 24);
                $table->string('field_code', 64);
                $table->unsignedBigInteger('event_ts')->default(0);        // 最后一次写它的事件发生在哪一秒
                $table->unsignedTinyInteger('event_rank')->default(0);     // 同一秒里的先后：生成出来 0，流程结束 1
                $table->unsignedBigInteger('writeback_id')->default(0);    // 是哪一次回写
                $table->timestamps();
                $table->unique(['company_id', 'system_id', 'column_id', 'record_id', 'field_code'], 'dg_writeback_marks_field_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dg_writeback_marks');
        Schema::dropIfExists('dg_writebacks');
        if (Schema::hasColumn('dg_rules', 'writeback_since')) {
            Schema::table('dg_rules', function (Blueprint $table) {
                $table->dropColumn('writeback_since');
            });
        }
    }
};
