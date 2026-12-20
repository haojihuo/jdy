<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 平台后台第二波 X4（契约 product/23；A4 §2.5 C3）：AI 提示词库的平台管理。
 *
 * ai_prompt_templates 加列（只加不改，hasColumn 保护，重跑安全）：
 *   variant      阶段变体（'' = 阶段默认提示词；expert / module 等对应 PromptLibrary 里的变体）
 *   company_ids  灰度企业名单（JSON 数组）；NULL = 全量
 *   note / created_by / updated_by / activated_at / activated_by
 * 新表 ai_prompt_changes：「设为生效」的双审单（通用双审组件 E2，同 billing commission_rule_changes 的做法）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_prompt_templates', function (Blueprint $table): void {
            if (! Schema::hasColumn('ai_prompt_templates', 'variant')) {
                $table->string('variant', 32)->default('')->after('stage')->comment('阶段变体，空 = 默认');
            }
            if (! Schema::hasColumn('ai_prompt_templates', 'company_ids')) {
                $table->json('company_ids')->nullable()->comment('灰度企业名单；NULL = 全量');
            }
            if (! Schema::hasColumn('ai_prompt_templates', 'note')) {
                $table->string('note', 500)->nullable();
            }
            if (! Schema::hasColumn('ai_prompt_templates', 'created_by')) {
                $table->unsignedBigInteger('created_by')->nullable();
            }
            if (! Schema::hasColumn('ai_prompt_templates', 'updated_by')) {
                $table->unsignedBigInteger('updated_by')->nullable();
            }
            if (! Schema::hasColumn('ai_prompt_templates', 'activated_at')) {
                $table->timestamp('activated_at')->nullable();
            }
            if (! Schema::hasColumn('ai_prompt_templates', 'activated_by')) {
                $table->unsignedBigInteger('activated_by')->nullable();
            }
        });

        if (! Schema::hasTable('ai_prompt_changes')) {
            Schema::create('ai_prompt_changes', function (Blueprint $table): void {
                $table->id();
                $table->string('slot', 48)->comment('stage 或 stage.variant');
                $table->string('action', 16)->default('activate');
                $table->unsignedBigInteger('template_id');
                $table->json('company_ids')->nullable()->comment('通过后的灰度名单；NULL = 全量');
                $table->json('base_state')->nullable()->comment('提交时的生效状态 {full, gray}，复核时比对');
                $table->string('note', 500)->nullable();
                $table->string('status', 16)->default('pending')->comment('pending / approved / rejected / withdrawn');
                $table->unsignedBigInteger('requested_by');
                $table->string('requested_by_name', 64)->nullable();
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->string('reviewed_by_name', 64)->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('review_note', 500)->nullable();
                $table->timestamps();

                $table->index(['slot', 'status'], 'idx_apc_slot_status');
                $table->index(['template_id'], 'idx_apc_template');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_prompt_changes');
        Schema::table('ai_prompt_templates', function (Blueprint $table): void {
            foreach (['variant', 'company_ids', 'note', 'created_by', 'updated_by', 'activated_at', 'activated_by'] as $col) {
                if (Schema::hasColumn('ai_prompt_templates', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
