<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** MA · License（lic_）：授权、席位、事件、安装实例视图、安装令牌、市场代理的 installer 任务 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lic_licenses', function (Blueprint $t) {
            $t->id();
            $t->string('license_no', 32)->unique();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('sku_id')->nullable();
            $t->string('type', 16);                               // C1：FREE / PERPETUAL / SUBSCRIPTION / TRIAL / GIFT / BUNDLED
            $t->string('mode', 8);                                // COPY / MANAGED（C4）
            $t->string('state', 16)->index();                     // C2：ACTIVE / GRACE / READONLY / SUSPENDED / TRIAL_FROZEN / EXPIRED / REFUNDED / REVOKED
            $t->string('source', 16);                             // ORDER / BUNDLE / EDITION_GIFT / TRIAL / ADMIN / RENEW
            $t->string('source_ref', 128)->unique();              // 幂等键
            $t->string('source_order_no', 64)->nullable()->index();
            $t->unsignedBigInteger('order_line_id')->nullable();
            $t->unsignedBigInteger('parent_license_id')->nullable()->index();
            $t->unsignedBigInteger('renewed_from_id')->nullable();
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('expires_at')->nullable()->index();
            $t->timestamp('grace_ends_at')->nullable();
            $t->timestamp('readonly_ends_at')->nullable();
            $t->timestamp('retention_ends_at')->nullable();
            $t->timestamp('frozen_ends_at')->nullable();
            $t->timestamp('update_until')->nullable();
            $t->unsignedInteger('seats')->nullable();
            $t->unsignedInteger('max_instances')->default(1);
            $t->text('version_policy')->nullable();
            $t->string('edition', 32)->nullable();
            $t->unsignedInteger('period_months')->nullable();
            $t->boolean('auto_renew')->default(false);
            $t->timestamp('copy_convert_at')->nullable();          // K7：排期转永久副本
            $t->timestamp('converted_at')->nullable();
            $t->timestamp('state_changed_at')->nullable();
            $t->string('end_reason', 255)->nullable();
            $t->longText('meta')->nullable();
            $t->unsignedInteger('cas')->default(0);
            $t->timestamps();
            $t->index(['company_id', 'product_id', 'state']);
        });
        Schema::create('lic_seats', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('license_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('assigned_by')->default(0);
            $t->timestamp('created_at')->nullable();
            $t->unique(['license_id', 'user_id']);
        });
        Schema::create('lic_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('license_id')->index();
            $t->string('type', 32);
            $t->string('from_state', 16)->nullable();
            $t->string('to_state', 16)->nullable();
            $t->string('reason', 255)->nullable();
            $t->unsignedBigInteger('operator_id')->nullable();
            $t->text('data')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('lic_installations', function (Blueprint $t) {
            $t->id();
            $t->string('installation_id', 64)->unique();          // installer 的安装实例 id
            $t->unsignedBigInteger('license_id')->index();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('version_id')->nullable();
            $t->string('task_id', 64)->nullable();
            $t->string('target_kind', 16)->nullable();            // new_system / into_system / onto_form / tool
            $t->text('system_ids')->nullable();
            $t->text('tool_ids')->nullable();
            $t->string('mode', 8)->default('COPY');
            $t->string('state', 16)->index();                     // INSTALLING / ACTIVE / PARTIAL / FAILED / ROLLED_BACK / UNINSTALLED
            $t->timestamp('installed_at')->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('lic_install_tokens', function (Blueprint $t) {
            $t->id();
            $t->string('token_hash', 64)->unique();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('license_id');
            $t->unsignedBigInteger('version_id')->nullable();
            $t->string('package_sha256', 64)->nullable();
            $t->string('mode', 8);
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('lic_tasks', function (Blueprint $t) {
            $t->id();
            $t->string('task_id', 64)->unique();
            $t->string('task_type', 24);
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('license_id')->nullable();
            $t->string('installation_id', 64)->nullable();
            $t->unsignedBigInteger('order_line_id')->nullable();
            $t->string('idempotency_key', 128)->unique();
            $t->string('status', 16)->default('RUNNING');
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['lic_tasks', 'lic_install_tokens', 'lic_installations', 'lic_events', 'lic_seats', 'lic_licenses'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
