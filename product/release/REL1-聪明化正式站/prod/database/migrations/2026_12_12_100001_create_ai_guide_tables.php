<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 平台教程问答（product/guide/01-方案.md）。
 *   ai_guide_entries    资料库条目。key 来自 resources/guide/kb/*.json；后台新增的以 custom. 开头。
 *                       edited=1 表示后台改过：重建时不覆盖，代码里的新版本放进 pending 让管理员选。
 *   ai_guide_revisions  每次人工改动前的内容（可还原）
 *   ai_guide_images     配图（存库，多机部署时各机都能取到）
 *   ai_guide_builds     每次重建的结果
 *   ai_guide_sessions / ai_guide_turns   会话与轮次（按用户隔离）
 *   ai_guide_gaps       没答好的问题
 *   ai_guide_evals      评测报告
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_guide_entries', function (Blueprint $t) {
            $t->id();
            $t->string('key', 100)->unique();
            $t->string('module', 40)->index();
            $t->string('module_label', 60);
            $t->string('title', 120);
            $t->string('support', 10)->index();
            $t->string('audience', 10)->default('tenant');
            $t->json('payload');
            $t->string('source_hash', 64)->nullable();
            $t->boolean('edited')->default(false);
            $t->json('pending')->nullable();
            $t->string('status', 10)->default('active')->index();
            $t->unsignedInteger('hits')->default(0);
            $t->mediumText('vectors')->nullable();
            $t->string('embed_hash', 64)->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('ai_guide_revisions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('entry_id')->index();
            $t->json('payload');
            $t->string('status', 10);
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('actor_name', 64)->nullable();
            $t->string('reason', 300)->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('ai_guide_images', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120)->unique();
            $t->string('mime', 40);
            $t->string('sha256', 64);
            $t->unsignedInteger('bytes');
            $t->binary('data');
            $t->timestamps();
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE ai_guide_images MODIFY data MEDIUMBLOB NOT NULL');
        }
        Schema::create('ai_guide_builds', function (Blueprint $t) {
            $t->id();
            $t->json('stats');
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->timestamps();
        });
        Schema::create('ai_guide_sessions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->string('title', 120)->nullable();
            $t->unsignedInteger('turn_count')->default(0);
            $t->timestamp('last_active_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'user_id', 'last_active_at']);
        });
        Schema::create('ai_guide_turns', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('session_id')->index();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->text('question');
            $t->string('status', 12)->default('running');
            $t->string('support', 10)->nullable();
            $t->json('verdict')->nullable();
            $t->longText('answer_md')->nullable();
            $t->json('steps')->nullable();
            $t->json('check')->nullable();
            $t->json('token_usage')->nullable();
            $t->string('model', 60)->nullable();
            $t->unsignedInteger('duration_ms')->default(0);
            $t->string('feedback', 6)->nullable();
            $t->string('error', 300)->nullable();
            $t->timestamps();
            $t->index(['user_id', 'created_at']);
        });
        Schema::create('ai_guide_gaps', function (Blueprint $t) {
            $t->id();
            $t->string('hash', 64)->unique();
            $t->text('question');
            $t->string('reason', 20);
            $t->text('note')->nullable();
            $t->unsignedBigInteger('turn_id')->nullable();
            $t->unsignedInteger('times')->default(1);
            $t->string('status', 10)->default('open')->index();
            $t->string('entry_key', 100)->nullable();
            $t->unsignedBigInteger('handled_by')->nullable();
            $t->timestamps();
        });
        Schema::create('ai_guide_evals', function (Blueprint $t) {
            $t->id();
            $t->json('summary');
            $t->longText('results');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['evals', 'gaps', 'turns', 'sessions', 'builds', 'images', 'revisions', 'entries'] as $n) {
            Schema::dropIfExists('ai_guide_'.$n);
        }
    }
};
