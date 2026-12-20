<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Q3 代建站与授权（契约 product/29 J5）。表名前缀 site_delegate_*，时间戳段 2026_12_10_730000–739999（S1-接口 §6 没分给 Q 包，自取并在交接单登记）。
 * 迁移放在模块目录、由 SiteDelegateServiceProvider::loadMigrationsFrom 加载（database/migrations 归 S1）。不改 S1 的表。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 客户给服务商的「只操作官网」授权（≤ 30 天可续、随时撤销）
        Schema::create('site_delegate_grants', function (Blueprint $t): void {
            $t->id();
            $t->string('grant_no', 32)->unique();
            $t->unsignedBigInteger('company_id')->index();             // 客户企业（授权方）
            $t->string('company_name', 100)->nullable();               // 快照，伙伴中心列表用
            $t->unsignedBigInteger('partner_subject_id')->index();     // 服务商伙伴主体
            $t->unsignedBigInteger('partner_company_id')->index();     // 服务商自己的企业（登录上下文）
            $t->string('partner_name', 100)->nullable();
            $t->string('work_order_no', 32)->nullable()->index();      // 市场「官网建设」服务单
            $t->string('work_order_title', 128)->nullable();
            $t->string('scope', 32)->default('website:*');             // 固定，留作以后细分
            $t->string('status', 16)->default('active');               // active / revoked（过期按 expires_at 算，见 Grant::effectiveStatus）
            $t->boolean('allow_direct_publish')->default(false);
            $t->json('assignee_user_ids')->nullable();                 // 服务商企业里除管理员外还能进的员工
            $t->string('note', 200)->nullable();
            $t->timestamp('starts_at');
            $t->timestamp('expires_at')->index();
            $t->unsignedInteger('renew_count')->default(0);
            $t->unsignedBigInteger('granted_by')->default(0);
            $t->timestamp('revoked_at')->nullable();
            $t->unsignedBigInteger('revoked_by')->nullable();
            $t->string('revoke_reason', 200)->nullable();
            $t->string('revoked_side', 16)->nullable();                // tenant / partner（服务商主动退出）
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'partner_subject_id', 'status']);
        });

        // 代建发起的「确认发布」（客户端待办）
        Schema::create('site_delegate_publish_requests', function (Blueprint $t): void {
            $t->id();
            $t->string('request_no', 32)->unique();
            $t->unsignedBigInteger('grant_id')->index();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('partner_subject_id');
            $t->unsignedBigInteger('requested_by');                    // 服务商员工 user_id
            $t->unsignedInteger('site_revision')->default(0);          // 申请时的草稿 revision（批准时比对）
            $t->string('note', 200)->nullable();
            $t->string('status', 16)->default('pending');              // pending / approved / rejected / cancelled / expired / failed
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('reason', 200)->nullable();
            $t->unsignedInteger('result_version')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status']);
        });

        // 访问记录（客户在授权管理里看；只记方法、路径、结果，不记请求体）
        Schema::create('site_delegate_access_logs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('grant_id')->index();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('partner_subject_id');
            $t->unsignedBigInteger('user_id');
            $t->string('method', 8);
            $t->string('path', 200);
            $t->unsignedSmallInteger('status');
            $t->string('result', 32)->nullable();                      // 被拦时的错误码
            $t->string('ip', 64)->nullable();
            $t->string('request_id', 64)->nullable();
            $t->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_delegate_access_logs');
        Schema::dropIfExists('site_delegate_publish_requests');
        Schema::dropIfExists('site_delegate_grants');
    }
};
