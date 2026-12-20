<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 第 1 批「地基」表：部署、服务账号 / scope / 角色映射、网关审计、系统会话。
 * hs_systems 补：可见性、入口菜单、当前部署。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hs_systems', function (Blueprint $t): void {
            // {all:bool, levels:[super_admin|admin|employee], dept_ids:[], user_ids:[]}
            $t->json('visibility')->nullable()->after('settings');
            $t->string('menu_icon', 64)->nullable()->after('visibility');
            $t->unsignedBigInteger('current_deployment_id')->nullable()->after('menu_icon');
            // 系统声明（hardsys.json）：permissions / routes / resources…
            $t->json('manifest')->nullable()->after('current_deployment_id');
        });

        Schema::create('hs_deployments', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('system_id')->index();
            $t->string('label', 64);                       // v1 / 2026-10-18-1 …
            $t->string('source_path', 255);                // 工作区目录（宿主）
            $t->string('image', 255);
            $t->decimal('cpus', 5, 2);
            $t->unsignedInteger('memory_mb');
            $t->unsignedInteger('pids_limit');
            $t->unsignedTinyInteger('instances')->default(1);
            $t->unsignedSmallInteger('concurrency')->default(100);
            $t->unsignedBigInteger('sandbox_id')->nullable();
            $t->string('db_name', 64)->nullable();
            $t->string('db_user', 64)->nullable();
            // pending / deploying / running / failed / stopped / rolled_back
            $t->string('status', 16)->default('pending')->index();
            $t->text('log')->nullable();
            $t->string('last_error', 500)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('deployed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('hs_service_accounts', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('system_id')->unique();
            $t->string('account', 80)->unique();           // hs_{slug}
            $t->string('token_hash', 64);                  // sha256(token)
            $t->string('token_prefix', 12);                // 便于排错
            $t->text('identity_secret');                   // encrypted：签身份头的 HMAC 密钥
            $t->boolean('enabled')->default(true);
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
        });

        Schema::create('hs_scopes', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('system_id')->index();
            $t->string('scope', 64);                       // platform.users.read / platform.org.read / platform.perms.read / platform.forms.read …
            $t->boolean('enabled')->default(true);
            $t->timestamps();
            $t->unique(['system_id', 'scope']);
        });

        Schema::create('hs_role_mappings', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('system_id')->index();
            $t->string('permission', 96);                  // 系统声明的权限点，如 hazard.report
            // level:super_admin|admin|employee / dept:<id> / user:<id> / all
            $t->string('subject_type', 16);
            $t->string('subject_id', 32)->default('');
            // self / dept / all
            $t->string('data_scope', 8)->default('self');
            $t->timestamps();
            $t->unique(['system_id', 'permission', 'subject_type', 'subject_id'], 'hs_role_mappings_uq');
        });

        Schema::create('hs_sessions', function (Blueprint $t): void {
            $t->string('id', 64)->primary();               // 随机 token（hash 后存）
            $t->unsignedBigInteger('system_id')->index();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->string('user_name', 128)->nullable();
            $t->string('level', 16)->default('employee');
            $t->json('dept_ids')->nullable();
            $t->unsignedBigInteger('primary_dept_id')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('expires_at')->index();
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('hs_audit', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('system_id')->nullable()->index();
            $t->unsignedBigInteger('company_id')->nullable()->index();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('actor', 16);                       // user / service / admin / system
            $t->string('action', 64)->index();             // sdk.users.search / gw.enter / admin.deploy …
            $t->string('resource', 191)->nullable();
            $t->string('result', 16)->default('ok');       // ok / denied / error
            $t->json('detail')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hs_audit');
        Schema::dropIfExists('hs_sessions');
        Schema::dropIfExists('hs_role_mappings');
        Schema::dropIfExists('hs_scopes');
        Schema::dropIfExists('hs_service_accounts');
        Schema::dropIfExists('hs_deployments');
        Schema::table('hs_systems', function (Blueprint $t): void {
            $t->dropColumn(['visibility', 'menu_icon', 'current_deployment_id', 'manifest']);
        });
    }
};
