<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 第 0 批基础表：系统、模型调用台账、评测结果、沙箱。
 * 其余（会话 / 需求清单 / 计划书 / 原型 / 版本 / 部署 / 服务账号 / 审计）随后续批次加。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hs_systems', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('slug', 64)->unique();
            $t->string('name', 128);
            $t->text('description')->nullable();
            // draft / planning / prototyping / generating / testing / delivered / deployed / disabled
            $t->string('status', 32)->default('draft')->index();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('current_version_id')->nullable();
            $t->json('settings')->nullable();
            $t->timestamps();
        });

        Schema::create('hs_model_calls', function (Blueprint $t): void {
            $t->id();
            $t->string('stage', 48)->index();
            $t->string('role', 16)->default('primary');
            $t->string('provider', 32);
            $t->string('model', 64)->index();
            $t->string('purpose', 16)->default('pipeline');
            $t->unsignedTinyInteger('candidate_index')->default(1);
            $t->unsignedBigInteger('system_id')->nullable()->index();
            $t->unsignedBigInteger('run_id')->nullable()->index();
            $t->string('step', 48)->nullable();
            $t->string('status', 16); // ok / error
            $t->unsignedSmallInteger('http_status')->nullable();
            $t->unsignedInteger('prompt_tokens')->default(0);
            $t->unsignedInteger('completion_tokens')->default(0);
            $t->unsignedInteger('reasoning_tokens')->default(0);
            $t->unsignedInteger('cached_tokens')->default(0);
            $t->unsignedInteger('duration_ms')->default(0);
            $t->unsignedTinyInteger('attempts')->default(1);
            $t->string('finish_reason', 32)->nullable();
            $t->string('error', 500)->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('hs_model_evals', function (Blueprint $t): void {
            $t->id();
            $t->string('suite', 48)->index();
            $t->string('case_id', 64);
            $t->string('stage', 48)->nullable();
            $t->string('model', 64)->index();
            $t->decimal('score', 6, 3)->nullable();
            $t->boolean('passed')->default(false);
            $t->json('metrics')->nullable();
            $t->text('output')->nullable();
            $t->string('error', 500)->nullable();
            $t->unsignedInteger('duration_ms')->default(0);
            $t->string('batch', 32)->index(); // 一次 hs:eval 运行的批次号
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('hs_sandboxes', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('system_id')->nullable()->index();
            $t->string('name', 64)->unique();
            $t->string('image', 255);
            $t->decimal('cpus', 5, 2);
            $t->unsignedInteger('memory_mb');
            $t->unsignedInteger('pids_limit');
            $t->unsignedSmallInteger('host_port')->nullable()->unique();
            $t->unsignedSmallInteger('container_port')->nullable();
            $t->string('network', 32)->default('none');
            // requested / running / stopped / failed / removed
            $t->string('status', 16)->default('requested')->index();
            $t->string('container_id', 80)->nullable();
            $t->string('runner_node', 64)->default('local');
            $t->json('spec')->nullable();
            $t->json('last_stats')->nullable();
            $t->string('last_error', 500)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hs_sandboxes');
        Schema::dropIfExists('hs_model_evals');
        Schema::dropIfExists('hs_model_calls');
        Schema::dropIfExists('hs_systems');
    }
};
