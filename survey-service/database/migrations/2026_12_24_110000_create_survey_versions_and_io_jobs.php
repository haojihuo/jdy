<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 问卷导入导出（契约 product/68 §1）。只加表，不动现有表。
 *   survey_versions   每次发布时的题目留底：旧答卷按提交时的题目翻译，删掉的题也能导出来
 *   survey_io_jobs    题目导入记录：防重复提交（client_token 唯一）、撤销（before_schema）
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('survey_versions')) {
            Schema::create('survey_versions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('survey_id');
                $table->unsignedBigInteger('company_id');
                $table->unsignedInteger('version');
                $table->json('schema');
                $table->unsignedBigInteger('published_by')->nullable();
                $table->timestamp('published_at')->nullable();
                $table->timestamps();
                $table->unique(['survey_id', 'version'], 'uk_survey_versions');
                $table->index('company_id', 'idx_survey_versions_company');
            });
        }
        if (! Schema::hasTable('survey_io_jobs')) {
            Schema::create('survey_io_jobs', function (Blueprint $table): void {
                $table->id();
                $table->char('job_no', 32)->unique('uk_survey_io_job_no');
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('survey_id')->nullable();   // 新建问卷时先占住 client_token，再回填
                $table->string('type', 32)->default('question_import');
                $table->string('mode', 16);                            // new / append / update / replace
                $table->string('client_token', 64);
                $table->char('request_hash', 64);
                $table->string('file_name', 200)->nullable();
                $table->json('counts')->nullable();
                $table->json('before_schema')->nullable();             // 导入前的草稿，撤销用；新建问卷为空
                $table->char('after_rev', 40)->nullable();             // 导入后草稿的版本号，判断导入后有没有再改过
                $table->unsignedBigInteger('created_by');
                $table->string('created_by_name', 100)->nullable();
                $table->timestamp('undone_at')->nullable();
                $table->unsignedBigInteger('undone_by')->nullable();
                $table->timestamps();
                $table->unique(['company_id', 'client_token'], 'uk_survey_io_token');
                $table->index(['survey_id', 'id'], 'idx_survey_io_survey');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('survey_io_jobs');
        Schema::dropIfExists('survey_versions');
    }
};
