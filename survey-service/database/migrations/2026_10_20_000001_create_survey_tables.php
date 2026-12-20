<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 问卷：schema 是草稿（编辑器随时存），published_schema 是对外填写的快照（发布时拷一份，版本 +1）
        Schema::create('surveys', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('code', 12)->unique();                  // 短链码 /s/{code}
            $table->string('title', 200);
            $table->string('status', 16)->default('draft');        // draft / published / paused / ended
            $table->json('schema');                                 // 题目 / 主题 / 结束语（草稿）
            $table->json('published_schema')->nullable();
            $table->unsignedInteger('published_version')->default(0);
            $table->json('settings');                               // 行为设置：访问方式 / 起止 / 限额 / 限填
            $table->unsignedBigInteger('owner_id');
            $table->string('owner_name', 100)->nullable();
            $table->unsignedInteger('response_count')->default(0);
            $table->timestamp('published_at')->nullable();
            $table->timestamp('last_response_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'owner_id']);
        });

        Schema::create('survey_responses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('survey_id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedInteger('version');                     // 提交时问卷的 published_version
            $table->json('answers');                                // { qid: value }
            $table->json('others')->nullable();                     // { qid: { optionId: text } } 「其他」填写内容
            $table->text('search_text')->nullable();                // 文本类答案拼接，给明细页关键字搜索用
            $table->unsignedBigInteger('user_id')->nullable();      // 需登录问卷才有
            $table->string('user_name', 100)->nullable();
            $table->string('device_id', 64)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('ua', 500)->nullable();
            $table->unsignedInteger('duration_sec')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('submitted_at');
            $table->timestamps();

            $table->index(['survey_id', 'submitted_at']);
            $table->index(['survey_id', 'device_id']);
            $table->index(['survey_id', 'ip']);
            $table->index(['survey_id', 'user_id']);
        });

        // 模板：company_id = 0 为内置模板；企业「另存为模板」的 company_id 为该企业
        Schema::create('survey_templates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->default(0);
            $table->string('key', 60)->nullable()->unique();        // 内置模板标识，用于幂等 seed
            $table->string('name', 200);
            $table->string('category', 40)->default('general');
            $table->string('description', 500)->nullable();
            $table->string('color', 16)->default('#4f6bff');
            $table->json('schema');
            $table->json('settings');
            $table->unsignedInteger('question_count')->default(0);
            $table->unsignedInteger('use_count')->default(0);
            $table->unsignedBigInteger('creator_id')->default(0);
            $table->timestamps();

            $table->index(['company_id', 'category']);
        });

        // 填写端上传的附件（提交前先传，提交时把 file_id 放进答案）
        Schema::create('survey_files', function (Blueprint $table) {
            $table->id();
            $table->string('file_id', 40)->unique();
            $table->unsignedBigInteger('survey_id');
            $table->unsignedBigInteger('company_id');
            $table->string('question_id', 40);
            $table->unsignedBigInteger('response_id')->nullable();  // 提交后回填；为空的 24h 后可清理
            $table->string('path', 255);
            $table->string('name', 255);
            $table->unsignedBigInteger('size')->default(0);
            $table->string('mime', 120)->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();

            $table->index(['survey_id', 'response_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('survey_files');
        Schema::dropIfExists('survey_templates');
        Schema::dropIfExists('survey_responses');
        Schema::dropIfExists('surveys');
    }
};
