<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 订阅、企业设置、资源包实例、用量账本（按月汇总 + 逐笔）、预留、并发槽、存量上报。
 * 幂等：逐笔用量和预留都按 (company_id, idempotency_key) 唯一。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $t): void {
            $t->id();
            // 每家企业只有一行「当前订阅」，历史在 subscription_logs
            $t->unsignedBigInteger('company_id')->unique();
            $t->string('edition_code', 32);
            $t->unsignedInteger('edition_version')->default(1);
            $t->string('cycle', 16)->nullable();
            // ACTIVE / GRACE（到期后 7 天宽限）
            $t->string('status', 16)->default('ACTIVE');
            $t->boolean('is_trial')->default(false);
            $t->timestamp('started_at')->nullable();
            // null = 永不过期（FREE、INTERNAL）
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('grace_ends_at')->nullable();
            // 降级：本期到期后生效
            $t->string('pending_edition_code', 32)->nullable();
            $t->string('pending_cycle', 16)->nullable();
            $t->unsignedInteger('pending_months')->default(0);
            $t->string('pending_order_no', 40)->nullable();
            $t->string('source', 32)->default('AUTO_FREE');
            $t->string('last_order_no', 40)->nullable();
            // 每变一次 +1；报价时记下，付款时对不上就要求重新报价（升级折算依赖它）
            $t->unsignedInteger('revision')->default(1);
            $t->unsignedBigInteger('upstream_plan_id')->nullable();
            // OK / PENDING / FAILED / SKIPPED
            $t->string('upstream_sync_status', 16)->default('PENDING');
            $t->string('upstream_sync_error', 500)->nullable();
            $t->timestamp('upstream_synced_at')->nullable();
            $t->timestamps();
            $t->index(['expires_at']);
        });

        Schema::create('subscription_logs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('action', 32);
            $t->string('from_edition', 32)->nullable();
            $t->string('to_edition', 32)->nullable();
            $t->timestamp('from_expires_at')->nullable();
            $t->timestamp('to_expires_at')->nullable();
            $t->string('order_no', 40)->nullable();
            $t->unsignedBigInteger('operator_user_id')->default(0);
            $t->string('remark', 255)->nullable();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('company_settings', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id')->unique();
            $t->boolean('is_platform')->default(false);
            $t->boolean('is_bridge')->default(false);
            // STOP（默认，D2）/ BALANCE（余额续用，只有带 f_overage 的版本能选）
            $t->string('overage_mode', 16)->default('STOP');
            // 余额扣到 0 时自动停续用（§5.2），充值后恢复
            $t->boolean('overage_suspended')->default(false);
            $t->json('alert_thresholds')->nullable();
            $t->bigInteger('low_balance_cents')->nullable();
            $t->json('finance_admin_ids')->nullable();
            // 对账不平时冻结自动扣费（§6）
            $t->boolean('auto_deduct_frozen')->default(false);
            $t->string('frozen_reason', 255)->nullable();
            $t->timestamp('trial_used_at')->nullable();
            $t->timestamps();
        });

        Schema::create('pack_instances', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('pack_code', 48)->nullable();
            $t->string('meter_key', 48);
            $t->bigInteger('total');
            $t->bigInteger('used')->default(0);
            // ORDER（买的）/ GRANT（平台赠送）
            $t->string('source', 16);
            $t->string('order_no', 40)->nullable();
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->string('remark', 255)->nullable();
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
            $t->index(['company_id', 'meter_key', 'expires_at']);
        });

        Schema::create('usage_monthly', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('meter_key', 48);
            $t->char('month', 6);
            // used = 本月记下的总量；plan_used = 从套餐额度里扣的（含不能续用时的超出部分）
            $t->bigInteger('used')->default(0);
            $t->bigInteger('plan_used')->default(0);
            $t->bigInteger('pack_used')->default(0);
            $t->bigInteger('overage_qty')->default(0);
            $t->bigInteger('reserved')->default(0);
            $t->bigInteger('overage_micros')->default(0);
            // 小数用量（如 ai_points 0.0123）的零头，单位万分之一（0..9999）；凑满 1 就记进上面的整数账
            $t->unsignedInteger('frac_units')->default(0);
            $t->timestamps();
            $t->unique(['company_id', 'meter_key', 'month']);
        });

        Schema::create('usage_ledger', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('meter_key', 48);
            $t->char('month', 6);
            // qty = 本次计入整数账的量；qty_input = 调用方报的原值（最多 4 位小数）
            $t->bigInteger('qty');
            $t->decimal('qty_input', 20, 4)->default(0);
            $t->bigInteger('plan_qty')->default(0);
            $t->bigInteger('pack_qty')->default(0);
            $t->bigInteger('overage_qty')->default(0);
            // 不能续用时，预留之后实际用超的部分照记，算在套餐额度上（用量已经发生了）
            $t->bigInteger('overflow_qty')->default(0);
            $t->bigInteger('overage_micros')->default(0);
            $t->unsignedBigInteger('reservation_id')->nullable();
            $t->string('idempotency_key', 128);
            $t->unsignedBigInteger('user_id')->default(0);
            $t->string('service', 48)->default('');
            $t->string('ref_type', 48)->nullable();
            $t->string('ref_id', 128)->nullable();
            $t->json('detail')->nullable();
            $t->json('pack_allocations')->nullable();
            $t->boolean('exempt')->default(false);
            $t->timestamp('created_at')->nullable();
            $t->unique(['company_id', 'idempotency_key']);
            $t->index(['company_id', 'meter_key', 'month']);
        });

        Schema::create('reservations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('meter_key', 48);
            $t->char('month', 6);
            $t->bigInteger('qty');
            // ACTIVE / COMMITTED / RELEASED / EXPIRED
            $t->string('status', 16)->default('ACTIVE');
            $t->string('idempotency_key', 128);
            $t->string('service', 48)->default('');
            $t->timestamp('expires_at');
            $t->timestamps();
            $t->unique(['company_id', 'idempotency_key']);
            $t->index(['status', 'expires_at']);
        });

        Schema::create('concurrency_slots', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('meter_key', 48);
            $t->string('slot_key', 128);
            $t->timestamp('expires_at');
            $t->timestamps();
            $t->unique(['company_id', 'meter_key', 'slot_key']);
        });

        Schema::create('stock_reports', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('meter_key', 48);
            $t->bigInteger('value');
            $t->string('service', 48)->default('');
            $t->timestamp('reported_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'meter_key']);
        });
    }

    public function down(): void
    {
        foreach (['stock_reports', 'concurrency_slots', 'reservations', 'usage_ledger', 'usage_monthly', 'pack_instances', 'company_settings', 'subscription_logs', 'subscriptions'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
