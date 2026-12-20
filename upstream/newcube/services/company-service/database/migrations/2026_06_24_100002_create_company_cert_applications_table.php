<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 企业认证：申请单（平台审核四 Tab + 企业端历史）。
     *
     * status:
     * - pending         首次认证待审核
     * - change_pending  变更待审核
     * - approved        已通过（人工审核或营业执照识别直认，靠 source 区分）
     * - rejected        已驳回
     *
     * action: first_cert | update_info
     * source: manual | recognized
     */
    public function up(): void
    {
        Schema::create('company_cert_applications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->comment('企业 ID（companies.id）');
            $table->unsignedBigInteger('applicant_user_id')->comment('提交人（users.id，跨库逻辑关联）');
            $table->string('action', 32)->comment('操作类型：first_cert|update_info');
            $table->string('source', 16)->comment('提交方式：manual|recognized');
            $table->string('status', 32)->comment('申请单状态');
            $table->string('submitted_company_name', 255)->nullable()->comment('提交时企业名称快照');
            $table->string('update_content', 512)->nullable()->comment('更新内容（变更时）');
            $table->string('reject_reason', 512)->nullable()->comment('驳回原因');
            $table->unsignedBigInteger('reviewer_user_id')->nullable()->comment('审核人（平台用户 ID）');
            $table->timestamp('submitted_at')->comment('提交时间');
            $table->timestamp('reviewed_at')->nullable()->comment('审核时间');
            $table->json('before_snapshot')->nullable()->comment('变更前档案快照（update_info 时）');

            $table->string('credit_code', 32)->nullable()->comment('统一社会信用代码');
            $table->unsignedBigInteger('license_file_id')->nullable()->comment('营业执照 OSS 文件 ID');
            $table->string('enterprise_type', 32)->nullable()->comment('企业类型（执照）');
            $table->unsignedInteger('employee_count')->default(0)->comment('企业人数');
            $table->text('business_scope')->nullable()->comment('经营范围');
            $table->date('register_date')->nullable()->comment('注册日期');
            $table->string('industry', 255)->nullable()->comment('所属行业');
            $table->string('register_address', 512)->nullable()->comment('注册地址');
            $table->string('area', 128)->nullable()->comment('所属区域');
            $table->string('detail_address', 255)->nullable()->comment('详细地址');
            $table->string('legal_phone', 32)->nullable()->comment('法人手机号');
            $table->string('coordinate', 64)->nullable()->comment('坐标（lng,lat）');

            $table->timestamps();

            $table->index(['status', 'submitted_at'], 'idx_cca_status_submitted_at');
            $table->index(['company_id', 'submitted_at'], 'idx_cca_company_submitted_at');
            $table->index('credit_code', 'idx_cca_credit_code');
            $table->index('submitted_company_name', 'idx_cca_submitted_company_name');
            $table->index('applicant_user_id', 'idx_cca_applicant_user_id');
        });

        Schema::table('company_cert_applications', function (Blueprint $table) {
            $table->comment('企业认证审核记录');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_cert_applications');
    }
};
