<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 库 jdy2_bridge 的 6 张表（方案 §5.4）。独立库，不碰 jdy2_newcube_* / jdy2_company_*。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 普惠智巡机构（绑定里的 external_tenant_id，= company_id 字符串）↔ 津点云企业
        Schema::create('bridge_tenant', function (Blueprint $table): void {
            $table->id();
            $table->string('yh_tenant', 64)->unique();
            $table->unsignedBigInteger('company_id')->unique();
            $table->string('yh_partner_id', 64)->nullable()->comment('普惠智巡 partner.id（报文里带就记）');
            $table->json('role_map_json')->nullable()->comment('绑定下发的 roleMap 缓存');
            $table->unsignedBigInteger('operator_user_id')->nullable()->comment('调 company-service 时用的 X-Operator-Id（企业超管）');
            $table->unsignedBigInteger('root_dept_id')->nullable()->comment('企业根部门 id 缓存');
            $table->string('status', 16)->default('active');
            $table->timestamp('last_event_at')->nullable();
            $table->timestamps();
        });

        Schema::create('bridge_dept_map', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('yh_dept_id', 64);
            $table->unsignedBigInteger('jdy_dept_id');
            $table->string('name', 128)->nullable();
            $table->string('yh_parent_id', 64)->nullable();
            $table->string('status', 16)->default('active')->comment('active | orphan（普惠智巡已删但津点云里还有成员）');
            $table->timestamps();
            $table->unique(['company_id', 'yh_dept_id']);
            $table->index(['company_id', 'jdy_dept_id']);
        });

        Schema::create('bridge_member_map', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('yh_staff_id', 64);
            $table->string('yh_user_id', 64)->nullable();
            $table->string('phone', 20)->nullable();
            $table->unsignedBigInteger('jdy_user_id')->nullable()->comment('津点云平台 users.id');
            $table->unsignedBigInteger('jdy_iam_id')->nullable()->comment('企业库 iam_users.id（/org/members/{id}）');
            $table->string('identity', 16)->nullable()->comment('super_admin | admin | employee');
            $table->boolean('pin_identity')->default(false)->comment('1 = 钉住身份，桥不再覆盖');
            $table->string('status', 16)->default('active')->comment('active | removed | frozen | skipped');
            $table->string('yh_level', 16)->nullable();
            $table->string('display_name', 64)->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'yh_staff_id']);
            $table->index(['company_id', 'phone']);
            $table->index(['company_id', 'jdy_user_id']);
        });

        Schema::create('bridge_event', function (Blueprint $table): void {
            $table->id();
            $table->string('event_id', 96)->unique();
            $table->string('event_type', 64)->nullable();
            $table->string('kind', 32)->nullable();
            $table->string('tenant', 64)->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->timestamp('received_at');
            $table->string('result', 16)->default('pending')->comment('pending | ok | partial | error');
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('error')->nullable();
            $table->json('response_json')->nullable()->comment('幂等：重复投递原样返回');
            $table->unsignedInteger('member_count')->default(0);
            $table->unsignedInteger('dept_count')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamps();
            $table->index(['company_id', 'received_at']);
        });

        Schema::create('bridge_jti', function (Blueprint $table): void {
            $table->id();
            $table->string('jti', 128)->unique();
            $table->string('iss', 64)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('created_at')->nullable();
            $table->index('expires_at');
        });

        Schema::create('bridge_ticket', function (Blueprint $table): void {
            $table->id();
            $table->string('ticket', 96)->unique();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('company_id');
            $table->text('token_plain_enc')->nullable()->comment('Crypt 加密的 Sanctum 明文 token；兑换后清空');
            $table->string('yh_staff_id', 64)->nullable();
            $table->string('client_ip', 45)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bridge_ticket');
        Schema::dropIfExists('bridge_jti');
        Schema::dropIfExists('bridge_event');
        Schema::dropIfExists('bridge_member_map');
        Schema::dropIfExists('bridge_dept_map');
        Schema::dropIfExists('bridge_tenant');
    }
};
