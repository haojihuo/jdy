<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * G 包（沙箱）表，前缀 sbx_（契约 §9）。委托单本身、提交、状态机在 F 的 dlg_*；这里只存沙箱编排与差异 / 发布记录。
 *  - sbx_sandboxes：一张搭建类委托一个沙箱；基线逻辑包（installer 本机文件）的路径与哈希；
 *  - sbx_reviews：每次提交的差异（diff_id = 本表 id）、lint、预检配额需求、提交包；企业在审核页选的发布选项也暂存在这里；
 *  - sbx_publishes：发布 / 回滚记录（对应 installer 的 delegation_publish / delegation_rollback 任务）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sbx_sandboxes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('delegation_id')->unique();
            $t->unsignedBigInteger('customer_company_id')->index();
            $t->unsignedBigInteger('sandbox_company_id')->nullable()->index();
            $t->json('system_ids');
            $t->json('reference_only_system_ids')->nullable();
            $t->boolean('with_sample_data')->default(false);
            // CREATING | READY | FAILED | PUBLISHING | PUBLISHED | ROLLED_BACK | DESTROYED（契约 §7 status）
            $t->string('state', 16)->index();
            $t->unsignedTinyInteger('progress')->default(0);
            $t->string('error', 500)->nullable();
            $t->unsignedInteger('attempt')->default(0)->comment('建沙箱尝试次数（失败重试用新的幂等键）');
            $t->unsignedBigInteger('clone_task_id')->nullable();
            $t->json('base_package')->nullable()->comment('{path, hash, objects}');
            $t->string('base_fingerprint', 80)->nullable();
            $t->timestamp('locked_at')->nullable();
            $t->timestamp('billing_alias_at')->nullable();
            $t->timestamp('ready_at')->nullable();
            $t->timestamp('destroyed_at')->nullable();
            $t->unsignedInteger('version')->default(0);
            $t->timestamps();
        });

        Schema::create('sbx_reviews', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('delegation_id');
            $t->unsignedBigInteger('submission_id');
            $t->unsignedBigInteger('task_id')->nullable();
            $t->unsignedInteger('attempt')->default(0);
            $t->string('status', 12)->default('PENDING'); // PENDING | READY | FAILED
            $t->string('error', 500)->nullable();
            $t->json('summary_json')->nullable();
            $t->longText('tree_json')->nullable();
            $t->longText('lint_json')->nullable();
            $t->json('quota_json')->nullable();
            $t->json('submission_package')->nullable();
            $t->json('publish_options_json')->nullable()->comment('企业在审核页选的发布选项，F 的 publish 调过来时合并');
            $t->unsignedBigInteger('publish_requested_by')->nullable();
            $t->timestamp('generated_at')->nullable();
            $t->timestamps();
            $t->unique(['delegation_id', 'submission_id'], 'uk_sbx_review');
        });

        Schema::create('sbx_publishes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('delegation_id')->index();
            $t->unsignedBigInteger('submission_id');
            $t->unsignedBigInteger('task_id')->nullable();
            $t->unsignedBigInteger('rollback_task_id')->nullable();
            // PUBLISHING | PUBLISHED | PUBLISH_FAILED | ROLLING_BACK | ROLLED_BACK | ROLLBACK_INCOMPLETE
            $t->string('status', 24);
            $t->json('options_json')->nullable();
            $t->json('report_json')->nullable();
            $t->unsignedBigInteger('published_by')->nullable();
            $t->unsignedBigInteger('rollback_by')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamp('rollback_until')->nullable();
            $t->timestamp('rolled_back_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sbx_publishes');
        Schema::dropIfExists('sbx_reviews');
        Schema::dropIfExists('sbx_sandboxes');
    }
};
