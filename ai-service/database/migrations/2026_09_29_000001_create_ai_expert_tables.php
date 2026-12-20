<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 领域专家与它们的知识包。
 *
 * 生成器现在只知道一个业务域代号（erp / crm / ...），模型拿着它只能编一套
 * 「平均水平的 ERP」。专家这一层补的就是代号背后的东西：这个行业有哪些模块、
 * 每张表单至少该有哪些字段、该追问客户什么、什么叫做「做完了」。
 *
 * 知识刻意不做向量检索，而是**编译**成结构化知识包：投喂的原文由模型转成
 * modules/forms/fields/questions/rules，生成时按阶段取切片拼进提示词。这样
 * 知识是可读、可改、可 diff 的，比一堆相似度命中的片段更可控，也不必为了
 * embedding 再引入一套基础设施。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_experts', function (Blueprint $table): void {
            $table->id();
            // null = 平台内置专家，全租户共享，只有平台公司能改；
            // 非 null = 该租户自己建的私有专家
            $table->unsignedBigInteger('company_id')->nullable()->comment('null 表示平台内置，全租户共享');
            $table->string('code', 64)->comment('稳定编码，如 safety_production');
            $table->string('name', 128);
            $table->string('description', 512)->nullable();
            $table->string('icon', 64)->nullable()->comment('侧栏/卡片图标名');
            $table->string('domain', 64)->nullable()->comment('业务域，沿用 crm / erp / ... 词表');
            // 意图路由靠它判断「这句需求归不归你管」：行业词、典型场景、反例
            $table->json('routing_hints_json')->nullable();
            $table->text('persona')->nullable()->comment('专家人设，拼进各阶段 system prompt');
            $table->string('status', 16)->default('active')->comment('active / disabled');
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            // 平台内置与各租户之间 code 不冲突：company_id 为 null 时 MySQL
            // 不判重复，正好符合「内置只有一份」的语义（由 code 唯一索引兜底）
            $table->unique(['company_id', 'code'], 'uk_aex_company_code');
            $table->index(['company_id', 'status', 'sort_order'], 'idx_aex_company_status_sort');
        });

        Schema::create('ai_expert_knowledge', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('expert_id');
            $table->string('title', 255);
            $table->string('source_type', 16)->default('paste')->comment('paste / file');
            $table->unsignedBigInteger('oss_file_id')->nullable()->comment('原件留档，正文以 raw_text 为准');
            $table->string('file_name', 255)->nullable();
            // 正文一律是纯文本：docx/pdf/xlsx 在浏览器里就解析完了，
            // 服务端不引入任何文档解析包
            $table->longText('raw_text')->nullable();
            $table->string('status', 16)->default('pending')->comment('pending / compiling / ready / failed');
            $table->json('compiled_json')->nullable()->comment('本篇提炼出的知识片段');
            $table->text('compile_error')->nullable();
            $table->json('token_usage')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['expert_id', 'status'], 'idx_aek_expert_status');
        });

        Schema::create('ai_expert_packs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('expert_id');
            $table->unsignedInteger('version')->default(1)->comment('同一专家内递增');
            // 所有知识片段合并后的成品，生成链路只读这一份
            $table->json('pack_json');
            $table->json('stats_json')->nullable()->comment('模块数/表单数/字段数，列表页直接显示');
            $table->boolean('is_current')->default(false)->comment('当前生效版本，每个专家至多一条');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['expert_id', 'version'], 'uk_aep_expert_version');
            $table->index(['expert_id', 'is_current'], 'idx_aep_expert_current');
        });

        Schema::table('ai_gen_sessions', function (Blueprint $table): void {
            $table->unsignedBigInteger('expert_id')->nullable()->after('domain')
                ->comment('接管这次生成的专家；null = 走通用流程');
            // 记版本号而不是只记 expert_id：知识包随时可能被重新编译，
            // 会话必须能说清自己当初是按哪一版生成的
            $table->unsignedInteger('expert_pack_version')->nullable()->after('expert_id');
            $table->json('routing_json')->nullable()->after('expert_pack_version')
                ->comment('意图路由结果：候选专家、置信度、理由、系统细分类型');
            $table->unsignedTinyInteger('clarify_round')->default(0)->after('routing_json')
                ->comment('已经追问到第几轮');
            $table->json('completeness_json')->nullable()->after('clarify_round')
                ->comment('对照知识包基线算出的完整度与缺项');
        });
    }

    public function down(): void
    {
        Schema::table('ai_gen_sessions', function (Blueprint $table): void {
            $table->dropColumn([
                'expert_id',
                'expert_pack_version',
                'routing_json',
                'clarify_round',
                'completeness_json',
            ]);
        });

        Schema::dropIfExists('ai_expert_packs');
        Schema::dropIfExists('ai_expert_knowledge');
        Schema::dropIfExists('ai_experts');
    }
};
