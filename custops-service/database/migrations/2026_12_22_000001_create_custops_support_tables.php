<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Y3（契约 product/24 Y3、A2 C8、07 §2.7）：只读代查看。
 *   cs_support_grants    企业超管生成的「授权平台协助」：限时（≤ 4 小时）、只读、可撤销
 *   cs_support_requests  平台员工发起的代查看申请（员工 2FA + 另一位员工复核，X4 双审同形）
 *   cs_support_sessions  复核通过后签发的只读会话（token 只存 sha256；一次性进入码只存 sha256、60 秒有效）
 * 每个请求的访问记录不在这里：网关逐请求写 log-service（side=support），企业授权页经网关回查。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cs_support_grants', function (Blueprint $t): void {
            $t->id();
            $t->string('grant_no', 32)->unique();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('granted_by');                 // 企业超管 user_id（代查看会话以他的身份只读）
            $t->string('granted_by_name', 64)->nullable();
            $t->string('scope', 16)->default('readonly');         // 本期只有 readonly
            $t->unsignedSmallInteger('minutes');
            $t->string('ticket_no', 64)->nullable();
            $t->string('note', 200)->nullable();
            $t->string('status', 16)->default('active');          // active / revoked（过期按 expires_at 算）
            $t->dateTime('expires_at');
            $t->dateTime('revoked_at')->nullable();
            $t->unsignedBigInteger('revoked_by')->nullable();
            $t->string('revoke_reason', 200)->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status']);
        });

        Schema::create('cs_support_requests', function (Blueprint $t): void {
            $t->id();
            $t->string('request_no', 32)->unique();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('grant_id');
            $t->unsignedBigInteger('requested_by');
            $t->unsignedBigInteger('requested_by_staff_id')->nullable();  // ops-service 员工 id（网关 X-Ops-Staff-Id；F2 职责分离按员工判）
            $t->string('requested_by_name', 64)->nullable();
            $t->string('reason', 500);
            $t->unsignedSmallInteger('minutes');
            $t->string('status', 16)->default('pending');         // pending / approved / rejected / withdrawn / cancelled
            $t->dateTime('requested_at');
            $t->dateTime('requested_2fa_at')->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->unsignedBigInteger('reviewed_by_staff_id')->nullable();
            $t->string('reviewed_by_name', 64)->nullable();
            $t->dateTime('reviewed_at')->nullable();
            $t->dateTime('review_2fa_at')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->timestamps();
            $t->index(['status', 'id']);
            $t->index(['grant_id', 'status']);
        });

        Schema::create('cs_support_sessions', function (Blueprint $t): void {
            $t->id();
            $t->string('session_no', 32)->unique();
            $t->unsignedBigInteger('request_id')->unique();       // 一张申请只签一个会话
            $t->unsignedBigInteger('grant_id');
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('staff_user_id');
            $t->string('staff_name', 64)->nullable();
            $t->unsignedBigInteger('acting_user_id');
            $t->char('token_hash', 64)->nullable()->unique();
            $t->char('enter_code_hash', 64)->nullable()->index();
            $t->dateTime('enter_code_expires_at')->nullable();
            $t->unsignedInteger('token_generation')->default(0);  // 换过几次 token（刷新恢复 = 轮换，旧 token 立即失效）
            $t->dateTime('issued_at');
            $t->dateTime('expires_at');
            $t->dateTime('ended_at')->nullable();
            $t->string('end_reason', 32)->nullable();             // exit / ended_by_staff / revoked_by_customer / replaced / expired
            $t->string('ip', 64)->nullable();
            $t->timestamps();
            $t->index(['staff_user_id', 'ended_at']);
            $t->index(['company_id', 'ended_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cs_support_sessions');
        Schema::dropIfExists('cs_support_requests');
        Schema::dropIfExists('cs_support_grants');
    }
};
