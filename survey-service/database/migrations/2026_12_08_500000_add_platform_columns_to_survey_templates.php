<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 平台后台 X5（契约 product/23 X5；方案 admin-plan/A4 C10）：问卷平台模板。
 * 平台企业在问卷里「另存为模板」得到一条本企业模板（company_id = 平台企业），平台管理员在后台把它「发布为平台模板」：
 * is_platform = true 后，所有企业的模板列表里都能看到、能用它建问卷（和内置模板一样只读）；下架 = is_platform 改回 false。
 * 内置模板（company_id = 0，TemplateSeeder）不受影响。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('survey_templates', function (Blueprint $table) {
            $table->boolean('is_platform')->default(false)->after('company_id');
            $table->unsignedBigInteger('published_by')->nullable()->after('creator_id');
            $table->timestamp('published_at')->nullable()->after('published_by');
            $table->index('is_platform', 'idx_survey_templates_platform');
        });
    }

    public function down(): void
    {
        Schema::table('survey_templates', function (Blueprint $table) {
            $table->dropIndex('idx_survey_templates_platform');
            $table->dropColumn(['is_platform', 'published_by', 'published_at']);
        });
    }
};
