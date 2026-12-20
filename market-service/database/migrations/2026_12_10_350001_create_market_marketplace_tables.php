<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MS2 · Marketplace（撮合制，MZ3）：伙伴进件状态、商品 sale_mode 切换申请（平台双人审核）。
 * 本轮不接真实分账通道（SplitGateway 只有 Null 实现），开关 MARKET_MARKETPLACE_ENABLED 默认关。不存银行账号。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mkx_onboardings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id')->unique();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('entity_name', 128);
            $t->string('credit_code', 32);                       // 统一社会信用代码（企业主体，开票用）
            $t->string('invoice_kind', 16);                      // VAT_SPECIAL / VAT_NORMAL / NONE
            $t->string('contact_name', 64);
            $t->string('contact_phone', 32);
            $t->string('channel_ref', 128)->nullable();          // 分账通道进件号（接通道后由平台回填）
            $t->string('status', 16)->index();                   // SUBMITTED / APPROVED / REJECTED
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->timestamps();
        });
        Schema::create('mkx_switch_requests', function (Blueprint $t) {
            $t->id();
            $t->string('request_no', 32)->unique();
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('subject_id')->index();
            $t->string('from_mode', 16);
            $t->string('to_mode', 16);
            $t->string('reason', 500);
            $t->string('status', 16)->index();                   // SUBMITTED / IN_REVIEW（双人审核中）/ APPROVED / REJECTED / WITHDRAWN
            $t->unsignedBigInteger('dual_review_id')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mkx_switch_requests');
        Schema::dropIfExists('mkx_onboardings');
    }
};
