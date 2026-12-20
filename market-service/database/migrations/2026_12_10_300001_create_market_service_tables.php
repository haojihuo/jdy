<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MS2 · Service：服务商品履约工单（M1 §3.7）、里程碑（M2 §5.4）、日志；K7 用的「伙伴退出与售后义务期末」登记。
 * 金额两套口径：pay_cents（买家实付，退款按它）、basis_cents（伙伴结算基数 = 实付 + 平台承担，推结算明细按它）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mkv_work_orders', function (Blueprint $t) {
            $t->id();
            $t->string('wo_no', 32)->unique();
            $t->unsignedBigInteger('order_line_id')->unique();          // 一行一张工单（幂等）
            $t->string('order_no', 32)->index();
            $t->unsignedInteger('line_no');
            $t->unsignedBigInteger('company_id')->index();              // 买家
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('sku_id');
            $t->unsignedBigInteger('owner_partner_id')->index();        // 服务方伙伴主体（0 = 平台自营服务）
            $t->unsignedBigInteger('owner_company_id')->default(0)->index();
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->string('title', 128);
            $t->string('pricing_mode', 16);
            $t->boolean('solution')->default(false);                    // 软服一体的服务子项
            $t->unsignedBigInteger('bundle_product_id')->nullable();
            $t->unsignedBigInteger('pay_cents')->default(0);
            $t->unsignedBigInteger('basis_cents')->default(0);
            $t->unsignedInteger('commission_bp')->default(0);
            $t->unsignedInteger('after_sale_days')->default(3);
            $t->unsignedInteger('manday_qty')->nullable();              // 人天类：购买人天
            $t->decimal('manday_used', 8, 1)->default(0);
            $t->string('status', 24)->index();                          // 见 WorkOrders::TRANSITIONS
            $t->string('prev_status', 24)->nullable();                  // 终止协商 / 平台介入前的状态（裁定继续时回去）
            $t->boolean('needs_delegation')->default(false);
            $t->text('delegation_types')->nullable();                   // ["data","modify","build_new"]
            $t->string('delegation_state', 16)->default('NONE');        // NONE / REQUESTED / DRAFT / DISABLED（委托开关关：待开通）/ SKIPPED / ACTIVE / ENDED / FAILED
            $t->unsignedBigInteger('delegation_id')->nullable();
            $t->string('delegation_no', 32)->nullable();
            $t->unsignedBigInteger('cooperation_id')->nullable();
            $t->timestamp('accept_due_at')->nullable()->index();
            $t->timestamp('scheduled_start_at')->nullable();
            $t->timestamp('accepted_at')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->string('terminate_side', 16)->nullable();               // buyer / partner
            $t->unsignedInteger('terminate_ratio_bp')->nullable();      // 进行中里程碑伙伴保留比例
            $t->text('terminate_reason')->nullable();
            $t->unsignedBigInteger('refund_planned_cents')->default(0);
            $t->timestamp('settle_finalized_at')->nullable();
            $t->longText('meta')->nullable();
            $t->unsignedInteger('cas')->default(0);
            $t->timestamps();
        });
        Schema::create('mkv_milestones', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('work_order_id')->index();
            $t->unsignedInteger('no');
            $t->string('name', 64);
            $t->unsignedInteger('pct_bp');
            $t->unsignedBigInteger('pay_cents');
            $t->unsignedBigInteger('basis_cents');
            $t->string('status', 16)->default('PENDING');               // PENDING / IN_PROGRESS / SUBMITTED / ACCEPTED / REFUNDED / SETTLED_PART
            $t->unsignedInteger('reject_count')->default(0);
            $t->longText('deliverable')->nullable();
            $t->decimal('mandays', 8, 1)->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('auto_accept_at')->nullable()->index();
            $t->timestamp('accepted_at')->nullable();
            $t->string('accepted_by', 16)->nullable();                  // buyer / auto / platform
            $t->unsignedBigInteger('kept_basis_cents')->default(0);     // 伙伴最终保留（推结算明细的基数）
            $t->unsignedBigInteger('refund_cents')->default(0);         // 退给买家
            $t->timestamp('settle_pushed_at')->nullable();
            $t->timestamps();
            $t->unique(['work_order_id', 'no']);
        });
        Schema::create('mkv_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('work_order_id')->index();
            $t->unsignedInteger('milestone_no')->nullable();
            $t->string('action', 32);
            $t->string('from', 24)->nullable();
            $t->string('to', 24)->nullable();
            $t->string('side', 16);                                     // buyer / partner / platform / system
            $t->unsignedBigInteger('user_id')->nullable();
            $t->text('note')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        // K7：伙伴退出 / 清退后记下售后义务期末（partner.membership.exited|cleared 的 obligation_end_at）；恢复时删除
        Schema::create('mkv_seller_exits', function (Blueprint $t) {
            $t->unsignedBigInteger('subject_id')->primary();
            $t->string('action', 16);
            $t->timestamp('obligation_end_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['mkv_seller_exits', 'mkv_logs', 'mkv_milestones', 'mkv_work_orders'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
