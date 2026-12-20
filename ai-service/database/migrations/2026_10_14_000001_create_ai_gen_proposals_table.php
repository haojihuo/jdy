<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 「先出方案再动手」的那一层。
 *
 * 用户在对话里说的往往不是一条可以直接执行的指令，而是一句业务话：「我们企业还会有
 * 过程控制人」。这种话 AI 得先分析、给出要加哪些表单字段审批、把拿不准的地方列成问题，
 * 用户点「同意」才真的改蓝图。方案本身要留痕：改进几轮、回答了什么、最后落成了哪一版。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_gen_proposals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('session_id');
            $table->unsignedInteger('version')->default(1)->comment('同一会话内的方案序号，改进一次加一');
            $table->string('status', 16)->default('pending')
                ->comment('pending 待用户决定 / accepted 已执行 / superseded 被新版本替代 / rejected 用户放弃');
            $table->text('instruction')->comment('触发这份方案的用户原话（改进时是最初那句）');
            $table->json('selection_json')->nullable()->comment('用户说这话时圈的范围');
            $table->json('analysis_json')->nullable()->comment('{analysis, assumptions[]}');
            $table->json('plan_json')->nullable()->comment('{summary, items[{title, detail}]}');
            $table->json('ops_json')->nullable()->comment('同意后要应用的操作集（ModifyOps 词汇）');
            $table->json('questions_json')->nullable()->comment('[{id, text, options[], recommended}]');
            $table->json('answers_json')->nullable()->comment('{questionId: answer} 用户已回答的部分');
            $table->unsignedBigInteger('applied_blueprint_id')->nullable()->comment('accepted 时产出的蓝图版本');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['session_id', 'status'], 'idx_agp_session_status');
        });

        Schema::table('ai_gen_messages', function (Blueprint $table): void {
            $table->unsignedBigInteger('proposal_id')->nullable()->after('ops_json')
                ->comment('这条消息对应的方案卡片');
        });
    }

    public function down(): void
    {
        Schema::table('ai_gen_messages', function (Blueprint $table): void {
            $table->dropColumn('proposal_id');
        });

        Schema::dropIfExists('ai_gen_proposals');
    }
};
