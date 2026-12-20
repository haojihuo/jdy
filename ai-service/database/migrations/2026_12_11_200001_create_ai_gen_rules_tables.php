<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 生成规则（契约 17 · A7，AG2）。
 *
 *   ai_gen_rules           平台级（company_id 为 null）与企业级两层规则。mandatory 只对平台规则有意义：
 *                          平台的强制规则企业关不掉，非强制的企业可以在 ai_gen_rule_overrides 里按企业关掉。
 *                          params 是机检参数（按 type 不同而不同，见 App\Domain\Rules\RuleTypes）；没有 params 的规则只进提示词。
 *   ai_gen_rule_overrides  企业对平台非强制规则的开关（一家企业一条规则一行）。
 *
 * 不预置任何规则：规则为空时提示词、机检都与以前一致。界面上有「从模板添加」（RuleTypes::templates）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_gen_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->string('type', 32);
            $table->string('title', 100);
            $table->text('content')->nullable();
            $table->json('params')->nullable();
            // 注入哪些阶段：null = 全部（clarify / outline / fields / artifacts / fit / custom_page）
            $table->json('stages')->nullable();
            $table->boolean('mandatory')->default(false);
            $table->boolean('enabled')->default(true);
            $table->integer('sort')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_gen_rule_overrides', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('rule_id');
            $table->boolean('disabled')->default(true);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'rule_id'], 'uq_ai_gen_rule_override');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_gen_rule_overrides');
        Schema::dropIfExists('ai_gen_rules');
    }
};
