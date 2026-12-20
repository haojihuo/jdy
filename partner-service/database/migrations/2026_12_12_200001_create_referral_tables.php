<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PR 包（服务商推广：邀请码 → 落地页 → 推荐票据 → 绑定，product/18 §3、product/19）。
 *   pr_codes            邀请码（每主体同时只有一个「当前码」current_key=1；换码后旧码 RETIRED）
 *   pr_clicks           点击明细（ip / ua 只存哈希，保留 90 天）
 *   pr_click_daily      点击按天汇总（明细清理后统计仍可查）
 *   pr_tickets          推荐票据（库里只存 sha256(票据)）
 *   pr_bindings         推荐归属（company_id 唯一，只有平台双审能改）
 *   pr_binding_changes  改绑 / 解绑 / 企业申请更换 / 系统转孤儿 的申请与双审记录
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pr_codes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id');
            $t->string('code', 16)->unique();
            $t->string('status', 12)->default('ACTIVE');           // ACTIVE / SUSPENDED（主体不在有效期，恢复后自动启用）/ RETIRED（换码作废）
            $t->unsignedTinyInteger('current_key')->nullable();      // 当前码 = 1，RETIRED = NULL；(subject_id, current_key) 唯一 → 并发惰性生成只会成功一个
            $t->string('disabled_reason', 32)->nullable();
            $t->timestamp('disabled_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['subject_id', 'current_key'], 'uk_pr_codes_current');
            $t->index('subject_id');
        });

        Schema::create('pr_clicks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('code_id');
            $t->unsignedBigInteger('subject_id');
            $t->string('s', 16)->nullable();                         // 素材短号（PV 生成），只按字符串记录
            $t->char('ip_hash', 64)->nullable();
            $t->char('ua_hash', 64)->nullable();
            $t->string('ua_kind', 12)->nullable();                   // wechat / mobile / pc / bot / other
            $t->boolean('issued')->default(false);                    // 是否签发了票据（限流 / 无效时为 false）
            $t->timestamp('created_at')->nullable();
            $t->index(['subject_id', 'created_at']);
            $t->index('created_at');
        });

        Schema::create('pr_click_daily', function (Blueprint $t) {
            $t->id();
            $t->date('day');
            $t->unsignedBigInteger('code_id');
            $t->unsignedBigInteger('subject_id');
            $t->string('s', 16)->default('');
            $t->unsignedInteger('clicks')->default(0);
            $t->unsignedInteger('uniq_ips')->default(0);
            $t->timestamps();
            $t->unique(['day', 'code_id', 's'], 'uk_pr_click_daily');
            $t->index(['subject_id', 'day']);
        });

        Schema::create('pr_tickets', function (Blueprint $t) {
            $t->id();
            $t->char('token_hash', 64)->unique();
            $t->unsignedBigInteger('code_id');
            $t->unsignedBigInteger('subject_id');
            $t->string('s', 16)->nullable();
            $t->unsignedBigInteger('click_id')->nullable();
            $t->string('status', 12)->default('NEW');               // NEW / ATTACHED / BOUND / REJECTED / EXPIRED
            $t->string('reject_reason', 32)->nullable();
            $t->timestamp('issued_at');
            $t->timestamp('expires_at');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->timestamp('attached_at')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->timestamp('consumed_at')->nullable();
            $t->char('ip_hash', 64)->nullable();                     // 签发时（扫码）
            $t->char('ua_hash', 64)->nullable();
            $t->char('reg_ip_hash', 64)->nullable();                 // 注册时（网关 attach-user 带来的话）
            $t->char('reg_ua_hash', 64)->nullable();
            $t->timestamps();
            $t->index(['status', 'expires_at']);
            $t->index(['user_id', 'status']);
            $t->index(['subject_id', 'issued_at']);
            $t->index('company_id');
        });

        Schema::create('pr_bindings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->unique();          // 一家公司只有一个推荐归属：并发 bind 靠它兜底
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->unsignedBigInteger('code_id')->nullable();
            $t->unsignedBigInteger('ticket_id')->nullable();
            $t->string('s', 16)->nullable();
            $t->unsignedBigInteger('user_id')->nullable();            // 创建人（新注册用户）
            $t->string('status', 12)->default('ACTIVE');            // ACTIVE / ORPHAN（服务商退出 / 清退）/ UNBOUND（平台解绑）
            $t->string('source', 16)->default('notify');             // notify（网关通知）/ reconcile（对账补绑）/ platform（平台改绑）
            $t->timestamp('bound_at');
            $t->timestamp('effective_at')->nullable();               // 成为「有效客户」的时间（本期只计数，不发钱）
            $t->string('effective_basis', 12)->nullable();           // active / paid
            $t->unsignedBigInteger('cooperation_id')->nullable();    // 自动建的 pd_cooperations（origin=referral）
            $t->string('changed_reason', 500)->nullable();
            $t->unsignedBigInteger('first_reviewer_id')->nullable();
            $t->unsignedBigInteger('second_reviewer_id')->nullable();
            $t->char('reg_ip_hash', 64)->nullable();                 // 异常看板：同 IP / 同设备 / 手机号段集中
            $t->char('reg_ua_hash', 64)->nullable();
            $t->string('mobile_prefix', 8)->nullable();              // 创建人手机号前 7 位（号段），不存完整号码
            $t->timestamps();
            $t->index(['subject_id', 'status']);
            $t->index('bound_at');
        });

        Schema::create('pr_binding_changes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('binding_id')->nullable();
            $t->string('action', 16);                                 // REBIND / UNBIND / COMPANY_REQUEST（企业申请更换，初审时定为 REBIND / UNBIND）/ ORPHAN / RESTORE（系统）
            $t->unsignedBigInteger('from_subject_id')->nullable();
            $t->unsignedBigInteger('to_subject_id')->nullable();
            $t->string('reason', 500);
            $t->string('source', 12);                                 // platform / company / system
            $t->string('status', 12)->default('PENDING');            // PENDING / EXECUTED / REJECTED
            $t->unsignedBigInteger('requested_by')->default(0);
            $t->unsignedBigInteger('requested_company_id')->default(0);
            $t->unsignedBigInteger('first_reviewer_id')->nullable(); // 平台发起 = 发起人；企业申请 = 初审人
            $t->timestamp('first_reviewed_at')->nullable();
            $t->unsignedBigInteger('second_reviewer_id')->nullable();
            $t->timestamp('second_reviewed_at')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->json('result')->nullable();
            $t->unsignedTinyInteger('open_key')->nullable();          // 同一企业同时只有一张待审单
            $t->timestamps();
            $t->unique(['company_id', 'open_key'], 'uk_pr_change_open');
            $t->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['pr_binding_changes', 'pr_bindings', 'pr_tickets', 'pr_click_daily', 'pr_clicks', 'pr_codes'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
