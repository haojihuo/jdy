<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 开票（H5 2026-12-20，product/06 §2 MVP「人工开票」）：全部是新表（invoice_ 前缀），不改任何已有表。
 *   invoice_settings           平台开票配置（一行，values 是 JSON；改动留审计 audit_logs action=invoice.settings.save）
 *   invoice_titles             企业的发票抬头（多个、默认抬头；软删）
 *   invoice_applications       开票申请（企业发起 → 平台审核 → 人工开票上传 → 交付 → 红冲）
 *   invoice_application_items  申请用到的「可开票来源」（订单 / 充值单）及金额；申请驳回、撤回、红冲后 active=0，额度回滚
 *   invoices                   实际开出的票（蓝票 / 红票），文件存本服务私有目录，只能经本服务按企业鉴权下载
 * 金额一律 bigint 分；税率万分比（600 = 6%）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_settings', function (Blueprint $t): void {
            $t->id();
            $t->json('values');
            $t->unsignedInteger('version')->default(0);
            $t->unsignedBigInteger('updated_by')->default(0);
            $t->string('updated_by_name', 64)->nullable();
            $t->timestamps();
        });

        Schema::create('invoice_titles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('title_type', 16)->default('enterprise'); // enterprise 企业 / personal 个人或非企业
            $t->string('name', 128);
            $t->string('tax_no', 32)->nullable();
            $t->string('address', 200)->nullable();
            $t->string('phone', 40)->nullable();
            $t->string('bank_name', 100)->nullable();
            $t->string('bank_account', 40)->nullable();
            $t->string('email', 120)->nullable();
            $t->boolean('is_default')->default(false);
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamp('deleted_at')->nullable();
            $t->timestamps();
        });

        Schema::create('invoice_applications', function (Blueprint $t): void {
            $t->id();
            $t->string('application_no', 40)->unique();
            $t->unsignedBigInteger('company_id');
            $t->string('basis', 16)->default('CONSUME');           // CONSUME 按消费 / RECHARGE 按充值
            $t->string('invoice_type', 24);                        // digital_normal / digital_special
            $t->unsignedBigInteger('title_id')->nullable();
            $t->json('title_snapshot');
            $t->string('buyer_name', 128);
            $t->string('buyer_tax_no', 32)->nullable();
            $t->bigInteger('amount_cents');                        // 价税合计
            $t->bigInteger('tax_cents')->default(0);
            $t->string('email', 120)->nullable();
            $t->string('remark', 200)->nullable();
            // SUBMITTED 待审核 / APPROVED 待开票 / ISSUED 已开票 / REJECTED 已驳回 / WITHDRAWN 已撤回 / RED 已红冲
            $t->string('status', 16)->default('SUBMITTED');
            $t->string('source', 16)->default('ENTERPRISE');       // ENTERPRISE 费用中心 / MARKET 应用市场代申请
            $t->string('issue_mode', 16)->default('MANUAL');       // 实际走的开票方式
            $t->string('issue_note', 255)->nullable();             // 例：选了自动开票但没接入，已转人工
            $t->string('cert_status', 16)->nullable();             // 申请时查到的企业认证：certified / uncertified / unknown
            $t->string('reject_reason', 255)->nullable();
            $t->string('delivery_note', 255)->nullable();          // 交付情况（站内信 / 邮件通道）
            $t->unsignedBigInteger('applicant_user_id')->default(0);
            $t->unsignedBigInteger('auditor_user_id')->default(0);
            $t->timestamp('audited_at')->nullable();
            $t->timestamp('issued_at')->nullable();
            $t->timestamp('red_at')->nullable();
            $t->string('idempotency_key', 128)->nullable()->unique();
            $t->timestamps();
            $t->index(['company_id', 'status']);
            $t->index(['status', 'created_at']);
        });

        Schema::create('invoice_application_items', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('application_id')->index();
            $t->unsignedBigInteger('company_id');
            $t->string('source_type', 16);                         // ORDER 订单 / RECHARGE 充值单
            $t->string('source_no', 40);
            $t->string('category', 16);                            // plan / pack / market / other / recharge
            $t->string('item_name', 100);
            $t->unsignedInteger('tax_rate_bp')->default(0);
            $t->bigInteger('amount_cents');
            $t->bigInteger('tax_cents')->default(0);
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->index(['source_type', 'source_no', 'active']);
            $t->index(['company_id', 'active']);
        });

        Schema::create('invoices', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('application_id')->index();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('direction', 8)->default('BLUE');           // BLUE 蓝票 / RED 红票
            $t->unsignedBigInteger('original_invoice_id')->nullable();
            $t->string('invoice_no', 32)->unique();
            $t->string('invoice_type', 24);
            $t->date('issue_date')->nullable();
            $t->bigInteger('total_cents');
            $t->bigInteger('tax_cents')->default(0);
            $t->string('buyer_name', 128)->nullable();
            $t->string('buyer_tax_no', 32)->nullable();
            $t->string('seller_tax_no', 32)->nullable();
            $t->string('pdf_path', 255)->nullable();
            $t->char('pdf_sha256', 64)->nullable();
            $t->string('xml_path', 255)->nullable();
            $t->char('xml_sha256', 64)->nullable();
            $t->json('verify')->nullable();                        // XML 核对结果
            $t->string('status', 16)->default('ISSUED');           // ISSUED 正常 / RED_FULL 已全额红冲
            $t->string('red_confirm_no', 64)->nullable();          // 红字确认单编号（红票）
            $t->string('red_reason', 255)->nullable();
            $t->unsignedBigInteger('uploaded_by')->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['invoices', 'invoice_application_items', 'invoice_applications', 'invoice_titles', 'invoice_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
