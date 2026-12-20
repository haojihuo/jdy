<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 单据生成：规则、生成任务、任务明细、单据关系。
 * 每张表都有 company_id，所有索引 company_id 在第一列。表之间不建外键（按企业号 + 编号查）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dg_rules', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id');
            $table->string('name', 60);
            $table->string('status', 16)->default('draft');            // draft / enabled / disabled
            $table->unsignedInteger('version')->default(1);            // 每次保存加一；任务里存当时的版本和完整内容
            $table->unsignedBigInteger('source_system_id');
            $table->unsignedBigInteger('source_column_id');
            $table->unsignedBigInteger('source_definition_id');
            $table->unsignedBigInteger('target_system_id');
            $table->unsignedBigInteger('target_column_id');
            $table->unsignedBigInteger('target_definition_id');
            $table->string('split_mode', 16);                          // record 一条一张 / row 子表一行一张 / group 合并（第二期）
            $table->string('source_subform_id', 128)->nullable();      // split_mode = row 时的来源子表字段
            $table->json('config');                                    // 字段对应、触发、以谁的名义、草稿还是提交、一次最多几张、目标只能由程序生成
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('updated_by');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['company_id', 'source_system_id', 'source_column_id', 'status'], 'dg_rules_source_idx');
            $table->index(['company_id', 'target_system_id', 'target_column_id'], 'dg_rules_target_idx');
        });

        Schema::create('dg_jobs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('rule_id');
            $table->unsignedInteger('rule_version');
            $table->json('rule_snapshot');                             // 规则当时的完整内容，规则后来改了不影响这个任务
            $table->string('trigger_type', 16);                        // manual（第二期：submit / node / finish；第三期：schedule）
            $table->unsignedBigInteger('triggered_by');                // 平台用户号
            $table->string('run_token', 64);                           // 防重复：同一次点击只建一个任务
            $table->string('status', 16)->default('queued');           // queued / running / done / partial / failed
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('ok_count')->default(0);
            $table->unsignedInteger('fail_count')->default(0);
            $table->string('error', 500)->nullable();
            $table->timestamp('locked_at')->nullable();                // worker 认领和心跳
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'run_token'], 'dg_jobs_token_unique');
            $table->index(['company_id', 'rule_id'], 'dg_jobs_rule_idx');
            $table->index(['status', 'id'], 'dg_jobs_claim_idx');      // worker 认领：唯一一处跨企业的查询
        });

        Schema::create('dg_job_items', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('job_id');
            $table->unsignedInteger('seq');
            $table->string('link_key', 64);                            // 这张单据的身份：规则 + 来源记录 + 行内容 + 第几次生成
            $table->unsignedInteger('attempt')->default(1);            // 「结果不确定」被人确认后重试时加一，建单的防重复键跟着换
            $table->unsignedBigInteger('actor_user_id');               // 以谁的名义建
            $table->string('source_record_id', 24);
            $table->unsignedInteger('source_row_no')->nullable();
            $table->string('source_row_hash', 40)->nullable();
            $table->unsignedInteger('source_row_occ')->default(0);     // 同一条记录里内容完全相同的行，第几个
            $table->json('payload');                                   // 要写进目标单据的值 + 给人看的摘要
            $table->string('status', 16)->default('pending');          // pending / running / done / failed / uncertain
            $table->unsignedInteger('tries')->default(0);
            $table->string('target_record_id', 24)->nullable();
            $table->json('approval')->nullable();                      // 流程表单启流的结果
            $table->string('error', 500)->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'job_id', 'seq'], 'dg_items_seq_unique');
            $table->index(['company_id', 'link_key'], 'dg_items_link_idx');
        });

        Schema::create('dg_links', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id');
            $table->string('link_key', 64);
            $table->unsignedBigInteger('rule_id');
            $table->unsignedBigInteger('job_id');
            $table->unsignedBigInteger('item_id');
            $table->unsignedBigInteger('src_system_id');
            $table->unsignedBigInteger('src_column_id');
            $table->string('src_record_id', 24);
            $table->string('src_row_key', 64)->nullable();             // 固定行标识（第二期才有，第一期为空）
            $table->unsignedInteger('src_row_no')->nullable();         // 生成那一刻的行号
            $table->string('src_row_hash', 40)->nullable();            // 生成那一刻这一行内容的摘要
            $table->unsignedInteger('src_row_occ')->default(0);
            $table->unsignedBigInteger('dst_system_id');
            $table->unsignedBigInteger('dst_column_id');
            $table->unsignedBigInteger('dst_definition_id');
            $table->string('dst_record_id', 24);
            $table->string('dst_row_key', 64)->nullable();
            $table->decimal('quantity', 20, 6)->nullable();            // 第二期：数量控制
            $table->string('status', 16)->default('active');           // active / void
            $table->unsignedBigInteger('created_by');                  // 以谁的名义生成的
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 200)->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'link_key'], 'dg_links_key_unique');
            $table->index(['company_id', 'src_column_id', 'src_record_id'], 'dg_links_src_idx');
            $table->index(['company_id', 'dst_column_id', 'dst_record_id'], 'dg_links_dst_idx');
            $table->index(['company_id', 'rule_id', 'src_record_id'], 'dg_links_rule_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dg_links');
        Schema::dropIfExists('dg_job_items');
        Schema::dropIfExists('dg_jobs');
        Schema::dropIfExists('dg_rules');
    }
};
