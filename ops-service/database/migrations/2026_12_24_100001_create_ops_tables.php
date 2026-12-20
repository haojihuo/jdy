<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 平台员工与权限（平台后台第三波 Y1；契约 product/24 F1–F4，发布稿 product/admin-handoff/Y1-权限点.md §3 / §5 / §7）。
 *
 *  ops_permissions        权限点字典（App\Rbac\Catalog 同步，ops:sync-permissions）
 *  ops_roles              角色（builtin = 内置种子；super_admin 的权限点是动态「全部」，不落 ops_role_permissions）
 *  ops_role_permissions   角色 → 权限点
 *  ops_staff              员工（linked_user_id = 平台企业里的用户；TOTP 密钥加密存）
 *  ops_staff_roles        员工 → 角色（多角色取并集）
 *  ops_data_scopes        数据范围（员工 × 模块，all / companies / partners）
 *  ops_role_changes       角色变更双审单（X4 同形：新建 / 修改 / 删除角色、给员工授角色）
 *  ops_sod_rules          职责分离规则
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ops_permissions', function (Blueprint $t) {
            $t->id();
            $t->string('perm_key', 120)->unique();
            $t->string('name', 120);
            $t->unsignedTinyInteger('level')->default(1);
            $t->string('menu', 120)->nullable();
            $t->string('group_key', 40);
            $t->unsignedInteger('sort')->default(0);
            $t->timestamp('deprecated_at')->nullable();
            $t->timestamps();
        });

        Schema::create('ops_roles', function (Blueprint $t) {
            $t->id();
            $t->string('code', 64)->nullable()->unique();
            $t->string('name', 64);
            $t->string('description', 500)->nullable();
            $t->boolean('builtin')->default(false);
            $t->unsignedInteger('version')->default(1);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('ops_role_permissions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('role_id');
            $t->string('perm_key', 120);
            $t->unique(['role_id', 'perm_key']);
            $t->index('perm_key');
        });

        Schema::create('ops_staff', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('linked_user_id')->unique();
            $t->string('name', 64);
            $t->string('status', 16)->default('active'); // active | disabled | left
            $t->timestamp('expires_at')->nullable();
            $t->string('note', 500)->nullable();
            $t->unsignedInteger('roles_version')->default(1);
            $t->text('totp_secret')->nullable();          // Crypt 加密
            $t->text('totp_pending_secret')->nullable();  // setup 之后、enable 之前
            $t->timestamp('totp_enabled_at')->nullable();
            $t->unsignedBigInteger('totp_last_step')->nullable();
            $t->unsignedInteger('totp_fail_count')->default(0);
            $t->timestamp('totp_locked_until')->nullable();
            $t->string('enrolled_via', 16)->default('manual'); // manual | seed | auto
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index('status');
        });

        Schema::create('ops_staff_roles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('staff_id');
            $t->unsignedBigInteger('role_id');
            $t->unsignedBigInteger('granted_by')->nullable();
            $t->unsignedBigInteger('change_id')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->unique(['staff_id', 'role_id']);
            $t->index('role_id');
        });

        Schema::create('ops_data_scopes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('staff_id');
            $t->string('module', 32);       // customer | partner | *
            $t->string('scope_type', 16);   // all | companies | partners
            $t->json('ids')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['staff_id', 'module']);
        });

        Schema::create('ops_role_changes', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 24);          // role.create | role.update | role.delete | staff.roles
            $t->string('subject_type', 16);  // role | staff
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_key', 64);   // role:<id> | role:new:<code/name> | staff:<id>（同一对象同时只能一张 pending）
            $t->json('payload');
            $t->unsignedInteger('base_version')->nullable();
            $t->string('status', 16)->default('pending'); // pending | approved | rejected | withdrawn
            $t->string('title', 200);
            $t->string('note', 500)->nullable();
            $t->unsignedBigInteger('requested_by');            // user_id
            $t->unsignedBigInteger('requested_by_staff_id')->nullable();
            $t->string('requested_by_name', 64)->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->unsignedBigInteger('reviewed_by_staff_id')->nullable();
            $t->string('reviewed_by_name', 64)->nullable();
            $t->string('review_note', 500)->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'id']);
            $t->index(['subject_key', 'status']);
        });

        Schema::create('ops_sod_rules', function (Blueprint $t) {
            $t->id();
            $t->string('code', 64)->unique();
            $t->string('name', 120);
            $t->string('level', 8); // block | warn
            $t->json('left');       // 权限点模式（* 通配）
            $t->json('right');
            $t->boolean('enabled')->default(true);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['ops_sod_rules', 'ops_role_changes', 'ops_data_scopes', 'ops_staff_roles', 'ops_staff', 'ops_role_permissions', 'ops_roles', 'ops_permissions'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
