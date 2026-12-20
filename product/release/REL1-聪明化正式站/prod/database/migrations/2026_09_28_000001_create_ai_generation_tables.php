<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI 系统生成器的平台库表（库名默认 newcube_ai）。
 *
 * 这些表只存「生成过程」：会话、蓝图版本、对话、导入运行记录、提示词与模式库。
 * 生成结果最终落在企业租户库（company_{id}），由网关调用既有接口写入。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_gen_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id')->comment('归属企业，来自网关 X-Company-Id');
            $table->unsignedBigInteger('user_id')->comment('发起人 users.id');
            $table->string('stage', 32)->default('intent')->comment('当前阶段，见 Stage 枚举');
            $table->string('status', 32)->default('active')->comment('见 SessionStatus 枚举');
            $table->string('title', 128)->nullable()->comment('会话标题，默认取意图前若干字');
            $table->text('intent_text')->comment('用户最初的一句话需求');
            $table->string('domain', 64)->nullable()->comment('识别出的业务域：crm / erp / oa ...');
            $table->string('model', 64)->nullable()->comment('本会话主用模型');
            $table->json('token_usage')->nullable()->comment('累计用量，含 DeepSeek 缓存命中拆分');
            $table->text('last_error')->nullable()->comment('最近一次失败原因，供前端提示与重试');
            $table->timestamp('confirmed_stage_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'user_id', 'status'], 'idx_ags_company_user_status');
            $table->index(['company_id', 'created_at'], 'idx_ags_company_created');
        });

        Schema::create('ai_gen_blueprints', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('session_id');
            $table->string('stage', 32)->comment('该快照所属阶段');
            $table->unsignedInteger('version')->default(1)->comment('同一会话内递增，可回退');
            $table->string('source', 16)->default('ai')->comment('ai = 模型产出，human = 人工编辑');
            $table->json('blueprint_json')->comment('该阶段完整蓝图快照');
            $table->json('diff_json')->nullable()->comment('相对上一版本的差异摘要，供前端高亮');
            $table->boolean('confirmed')->default(false)->comment('是否已被人工确认');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['session_id', 'version'], 'uk_agb_session_version');
            $table->index(['session_id', 'stage', 'version'], 'idx_agb_session_stage_ver');
        });

        Schema::create('ai_gen_messages', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('session_id');
            $table->string('stage', 32)->nullable()->comment('产生该消息时所处阶段');
            $table->string('role', 16)->comment('system / user / assistant');
            $table->longText('content');
            $table->longText('reasoning_content')->nullable()->comment('reasoner 思维链，仅排查用，不回传前端');
            $table->json('token_usage')->nullable();
            $table->string('model', 64)->nullable();
            // 校验失败回灌修正时，修正消息挂在原消息下，便于复盘模型为何出错
            $table->unsignedBigInteger('repair_of_id')->nullable();
            $table->unsignedTinyInteger('repair_round')->default(0);
            $table->timestamps();

            $table->index(['session_id', 'id'], 'idx_agm_session_id');
        });

        Schema::create('ai_gen_import_runs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('session_id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('blueprint_id')->comment('导入所依据的蓝图版本，保证可复现');
            $table->string('status', 32)->default('pending')->comment('见 ImportRunStatus 枚举');
            $table->unsignedBigInteger('target_system_app_id')->nullable()->comment('建成的 system_apps.id');
            $table->json('progress_json')->nullable()->comment('分步进度：总数/已完成/当前步骤');
            // client_node_id -> column_id 等映射；续传时靠它跳过已创建对象，避免重复建
            $table->json('id_map_json')->nullable();
            $table->json('error_json')->nullable()->comment('失败步骤与原因明细');
            $table->unsignedInteger('attempt')->default(0)->comment('第几次尝试（含续传）');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['session_id', 'id'], 'idx_agir_session');
            $table->index(['company_id', 'status'], 'idx_agir_company_status');
        });

        Schema::create('ai_prompt_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64)->comment('稳定编码，如 outline.v1');
            $table->string('stage', 32)->comment('适用阶段');
            $table->unsignedInteger('version')->default(1);
            $table->string('name', 128);
            $table->longText('system_prompt');
            $table->longText('user_prompt_tpl')->nullable()->comment('支持 {{placeholder}} 占位');
            $table->json('json_schema')->nullable()->comment('该阶段输出契约，用于强校验');
            $table->string('model', 64)->nullable()->comment('覆盖默认模型；留空用配置默认值');
            $table->boolean('use_reasoner')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['code', 'version'], 'uk_apt_code_version');
            $table->index(['stage', 'is_active'], 'idx_apt_stage_active');
        });

        Schema::create('ai_pattern_library', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 32)->comment('approval_flow / print_template');
            $table->string('code', 64)->unique()->comment('稳定编码');
            $table->string('name', 128);
            $table->string('category', 64)->default('general');
            $table->string('description', 512)->nullable();
            // 骨架 + 参数契约：AI 只选骨架并填参，不自由生成整份 JSON
            $table->json('skeleton_json');
            $table->json('param_schema')->nullable();
            $table->json('keywords')->nullable()->comment('供模型选型的关键词');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['kind', 'is_active', 'sort_order'], 'idx_apl_kind_active_sort');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_pattern_library');
        Schema::dropIfExists('ai_prompt_templates');
        Schema::dropIfExists('ai_gen_import_runs');
        Schema::dropIfExists('ai_gen_messages');
        Schema::dropIfExists('ai_gen_blueprints');
        Schema::dropIfExists('ai_gen_sessions');
    }
};
