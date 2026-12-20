<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 应用市场 installer 增量表（MI，契约 15 §5.3；M3 §9.1）。由 App\Market\MarketServiceProvider::loadMigrationsFrom 加载，库仍是 jdy2_installer。
 * 任务本身沿用 W1 维护的 installer_tasks（C8），市场专属字段放 ins_task_ext；企业锁直接用 W1 的 installer_company_locks（不另建 ins_company_locks）。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 包仓库：按 zip 字节 sha256 寻址，文件 storage/app/packages/<sha256>.jdpkg（0600）
        Schema::create('pkg_blobs', function (Blueprint $t) {
            $t->string('sha256', 64)->primary();
            $t->unsignedBigInteger('size')->default(0);
            $t->string('kind', 32)->default('system');
            $t->string('stored_path', 255);
            $t->boolean('encrypted')->default(false)->comment('托管包正文 AES-256-GCM');
            $t->boolean('signed')->default(false);
            $t->string('key_id', 64)->nullable();
            $t->string('content_hash', 80)->nullable()->comment('PortablePackage::contentHash（回环比对用）');
            $t->string('product_code', 128)->nullable();
            $t->string('version', 32)->nullable();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('pkg_builds', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('task_id')->unique();
            $t->unsignedBigInteger('source_company_id');
            $t->string('source_kind', 16)->default('own')->comment('own / sandbox_work / platform');
            $t->string('source_ref', 128)->nullable();
            $t->string('product_code', 128)->nullable();
            $t->string('version', 32)->nullable();
            $t->string('kind', 32)->default('system');
            $t->string('blob_sha256', 64)->nullable();
            $t->string('content_hash', 80)->nullable();
            $t->longText('keys_json')->nullable()->comment('业务键 ↔ 来源逻辑键，只留平台侧，下一版沿用');
            $t->longText('report_json')->nullable()->comment('导出报告 + G1–G4');
            $t->text('fingerprint_json')->nullable()->comment('G8 MinHash');
            $t->text('departments_json')->nullable()->comment('部门占位（MI 补，见 DeptPlaceholders）');
            $t->string('status', 16)->default('BUILDING')->comment('BUILDING / OK / BLOCKED / FAILED');
            $t->timestamps();
            $t->index(['product_code', 'id']);
        });

        Schema::create('pkg_signatures', function (Blueprint $t) {
            $t->id();
            $t->string('unsigned_sha256', 64)->index();
            $t->string('blob_sha256', 64)->unique()->comment('签名后的包（新字节、新 sha）');
            $t->string('key_id', 64);
            $t->text('sig');
            $t->string('signed_by_review_id', 64)->nullable();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('ins_task_ext', function (Blueprint $t) {
            $t->unsignedBigInteger('task_id')->primary();
            $t->string('task_type', 32);
            $t->unsignedBigInteger('company_id')->default(0);
            $t->unsignedBigInteger('license_id')->nullable();
            $t->unsignedBigInteger('version_id')->nullable();
            $t->string('package_sha256', 64)->nullable();
            $t->unsignedBigInteger('installation_id')->nullable();
            $t->unsignedBigInteger('parent_task_id')->nullable()->index();
            $t->string('child_key', 128)->nullable();
            $t->text('token_json')->nullable()->comment('建任务时已核过的安装令牌结果（一次性令牌，重试不再核）');
            $t->timestamps();
            $t->index(['company_id', 'task_id']);
            $t->index(['installation_id', 'task_id']);
        });

        Schema::create('ins_task_steps', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('task_id');
            $t->string('step_key', 64);
            $t->string('status', 16)->default('RUNNING');
            $t->text('detail_json')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->unique(['task_id', 'step_key']);
        });

        // installer → market 事件外发箱（event_uid 幂等；market 收不到就重投）
        Schema::create('ins_task_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('task_id')->default(0)->index();
            $t->string('event_uid', 128)->unique();
            $t->string('type', 48);
            $t->longText('payload_json');
            $t->string('status', 12)->default('PENDING');
            $t->unsignedInteger('tries')->default(0);
            $t->timestamp('next_at')->nullable();
            $t->text('last_error')->nullable();
            $t->timestamps();
            $t->index(['status', 'next_at']);
        });

        Schema::create('ins_installations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('product_code', 128)->nullable();
            $t->string('version', 32)->nullable();
            $t->unsignedBigInteger('version_id')->nullable();
            $t->string('package_sha256', 64)->nullable();
            $t->unsignedBigInteger('license_id')->nullable()->index();
            $t->unsignedInteger('instance_no')->default(1);
            $t->string('target_kind', 16)->comment('new_system / into_system / onto_form / tool');
            $t->unsignedBigInteger('system_id')->default(0);
            $t->text('anchor_ids_json')->nullable();
            $t->longText('bindings_json')->nullable();
            $t->text('dept_bindings_json')->nullable();
            $t->longText('field_map_json')->nullable();
            $t->longText('option_overrides_json')->nullable();
            $t->string('mode', 10)->default('COPY');
            $t->string('status', 20)->default('INSTALLING')->comment('INSTALLING / ACTIVE / PARTIAL / FAILED / ROLLED_BACK / SUSPENDED / UNINSTALLED');
            $t->boolean('sandbox')->default(false);
            $t->boolean('demo')->default(false)->comment('MS2 试装');
            $t->boolean('readonly')->default(false)->comment('只读演示：实例只许卸载');
            $t->string('trial_no', 40)->nullable()->comment('MS2 试装标识，回投事件带上');
            $t->longText('journal_json')->nullable()->comment('安装（及其后升级）累积的补偿日志，卸载「立即删」用');
            $t->text('pending_publish_json')->nullable()->comment('灰度挂起的发布范围，全员上线时用');
            $t->longText('todo_json')->nullable()->comment('接下来要做的事（待补部门、稍后补装…）');
            $t->unsignedBigInteger('created_by')->default(0);
            $t->unsignedBigInteger('task_id')->default(0);
            $t->timestamp('uninstalled_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status']);
            $t->index(['company_id', 'system_id']);
        });

        Schema::create('ins_objects', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('installation_id');
            $t->string('kind', 24);
            $t->string('object_key', 191)->comment('业务键');
            $t->string('platform_id', 191)->comment('目标企业逻辑键（col:42、tool:7…）');
            $t->string('base_version', 32)->nullable();
            $t->string('base_hash', 80)->nullable();
            $t->timestamps();
            $t->unique(['installation_id', 'object_key']);
        });

        Schema::create('ins_suspend_log', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('installation_id')->index();
            $t->unsignedBigInteger('company_id');
            $t->string('object', 24)->comment('dataflow / message / docgen / qrcode / ai_tool');
            $t->string('object_id', 64);
            $t->string('action', 16)->default('suspend');
            $t->text('prev_state_json')->nullable()->comment('服务端停用时回的 prev_state，还原时原样带回');
            $t->string('reason', 32)->comment('license / security_hold / uninstall_keep');
            $t->unsignedBigInteger('task_id')->default(0);
            $t->timestamp('restored_at')->nullable();
            $t->timestamps();
            $t->index(['installation_id', 'object', 'object_id']);
        });

        Schema::create('ins_snapshots', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('installation_id')->index();
            $t->string('purpose', 24)->comment('pre_upgrade / pre_uninstall');
            $t->unsignedBigInteger('task_id')->default(0);
            $t->string('path', 255)->nullable()->comment('升级前客户现状逻辑包');
            $t->string('hash', 80)->nullable();
            $t->longText('journal_json')->nullable()->comment('本次升级的补偿日志');
            $t->longText('state_json')->nullable()->comment('升级前的 ins_installations 关键列与 ins_objects');
            $t->string('from_version', 32)->nullable();
            $t->string('to_version', 32)->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('used_at')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('ins_migration_log', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('installation_id')->index();
            $t->unsignedBigInteger('task_id')->default(0);
            $t->string('migration_id', 64);
            $t->unsignedBigInteger('column_id')->default(0);
            $t->string('instance_id', 64);
            $t->string('field', 64);
            $t->longText('before_json')->nullable();
            $t->longText('after_json')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('ins_residuals', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('installation_id')->default(0)->index();
            $t->unsignedBigInteger('task_id')->default(0);
            $t->unsignedBigInteger('company_id')->default(0);
            $t->string('label', 128);
            $t->text('message')->nullable();
            $t->longText('entry_json')->nullable();
            $t->string('status', 12)->default('OPEN')->comment('OPEN / RESOLVED / DISMISSED');
            $t->unsignedInteger('attempts')->default(0);
            $t->text('last_error')->nullable();
            $t->timestamps();
            $t->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['ins_residuals', 'ins_migration_log', 'ins_snapshots', 'ins_suspend_log', 'ins_objects', 'ins_installations', 'ins_task_events', 'ins_task_steps', 'ins_task_ext', 'pkg_signatures', 'pkg_builds', 'pkg_blobs'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
