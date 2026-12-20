<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 第 4 批 a：代码生成流水线。
 *   hs_pipeline_runs   一次「已批准原型 → 可部署代码」的运行（状态机 + 心跳 + 预算）
 *   hs_pipeline_steps  运行里的每一步（spec / backend / frontend / assemble / selfcheck / deploy / deliver），可从某一步重跑
 *   hs_versions        自检通过后交付的版本（git commit + 自动变更说明 + 自检报告），hs_systems.current_version_id 指向它
 * 代码在 workspaces/{slug}/src/v{n}/（装配好的 base-kit + 业务代码），表里只存路径与报告。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hs_pipeline_runs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('system_id')->index();
            $t->unsignedBigInteger('session_id')->nullable();
            $t->unsignedBigInteger('plan_id')->nullable();
            $t->unsignedBigInteger('prototype_id')->nullable();
            $t->unsignedBigInteger('version_id')->nullable();      // 交付后指向 hs_versions
            $t->unsignedInteger('version')->default(1);            // 目标版本号 v{n}
            // queued / running / stuck / failed / succeeded / cancelled
            $t->string('status', 16)->default('queued')->index();
            $t->string('step', 16)->nullable();                    // 当前步骤名
            $t->string('from_step', 16)->nullable();               // 从哪一步重跑（null = 全新）
            $t->json('spec')->nullable();                          // CodeSpec（表 / 接口 / 状态机 / 单据号 / 权限）
            $t->json('stats')->nullable();                         // {step_started_at, heartbeat_at, repairs, tokens, ...}
            $t->json('report')->nullable();                        // 自检报告摘要（七项 + 冒烟）
            $t->unsignedInteger('budget')->default(5400);          // 时间预算（秒）
            $t->string('error', 500)->nullable();
            $t->unsignedBigInteger('started_by')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });

        Schema::create('hs_pipeline_steps', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('run_id')->index();
            $t->string('name', 16);
            $t->unsignedTinyInteger('seq')->default(0);
            // pending / running / ok / failed / skipped
            $t->string('status', 12)->default('pending');
            $t->json('input')->nullable();
            $t->json('output')->nullable();
            $t->unsignedInteger('duration_ms')->default(0);
            $t->unsignedInteger('tokens')->default(0);
            $t->unsignedTinyInteger('retries')->default(0);
            $t->string('artifact_path', 255)->nullable();
            $t->string('error', 500)->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
            $t->unique(['run_id', 'name']);
        });

        Schema::create('hs_versions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('system_id')->index();
            $t->unsignedBigInteger('run_id')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->string('commit', 40)->nullable();
            $t->text('changelog')->nullable();
            $t->json('reports')->nullable();                       // 自检 / 冒烟报告
            $t->string('workspace_path', 255)->nullable();         // 相对 workspaces 根：{slug}/src/v{n}
            $t->unsignedInteger('files_count')->default(0);
            $t->unsignedBigInteger('deployment_id')->nullable();
            // built / deployed / retired
            $t->string('status', 12)->default('built')->index();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['system_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hs_versions');
        Schema::dropIfExists('hs_pipeline_steps');
        Schema::dropIfExists('hs_pipeline_runs');
    }
};
