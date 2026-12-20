<?php

use Database\Seeders\CatalogSeeder;
use Database\Seeders\PartnerBillingSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 合作伙伴体系的 billing 增量（契约 product/13 §5 H1–H10）。只加不改：
 *   - 已有表只加可空 / 有默认值的列，不改已有列、不删已有索引，已有数据原样保留；
 *   - 每一步先判断是否已存在，重跑安全。
 *
 * 新表：
 *   wallet_types            钱包类型定义（P1 §4.2 的 25 项属性放 rules json，平台可配）
 *   typed_wallets           每企业每类型一个账户（余额缓存，可由 wallet_entries 重算）
 *   typed_wallet_ops        类型化钱包的内部操作（冻结 / 解冻 / 扣罚 / 释放 / 转现金 / 退现金），按幂等键唯一
 *   penalties               违约账单（PENALTY 订单的冻结、扣划、待缴明细）
 *   partner_callbacks       支付结果回调 partner-service 的外发箱（失败重试）
 *   entitlement_grants      权益加成（伙伴身份等来源），键 = 企业 + 来源 + 来源编号 + 计量项
 *   billing_gifts           礼包发放记录（按幂等键唯一，重放返回第一次的结果）
 *   edition_coupons         套餐券（赠企业套餐月数、但当前版本不同时发券）
 *   sandbox_companies       沙箱企业 → 计费归属别名
 * 已有表加列：
 *   orders                  sub_type / title / ext_service / ext_idem_key（唯一）/ ref_type / ref_id / target_wallet_type /
 *                           order_lines / paid_typed_cents / paid_wallet_code / operator_id
 *   wallet_entries          wallet_code（空 = 主钱包；否则是类型化钱包编码）
 *   usage_ledger            origin_company_id / delegation_id（计费归属改记时，记下原企业和委托单）
 *   reservations            origin_company_id / delegation_id
 * 目录：种子补 partner_outreach_weekly 计量项、SANDBOX 版本、PREPAID / DEPOSIT 钱包类型（只补缺，不覆盖平台改过的值）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('wallet_types')) {
            Schema::create('wallet_types', function (Blueprint $t): void {
                $t->id();
                $t->string('code', 32)->unique();
                $t->string('name', 64);
                $t->string('description', 500)->nullable();
                // 会计性质：PREPAID 预收 / DEPOSIT 押金（其他应付）
                $t->string('nature', 16);
                // 其余属性（适用范围、可充值、充值渠道、上下限、提现方式、可消费、可付订单类型、冻结、扣罚、申诉期、
                // 应缴额来源、不足处理、退出处理、退出冻结期、赠送子余额、双人审核项、开票方式……）
                $t->json('rules')->nullable();
                // 1 启用 / 0 停用（有余额不能停用；用过的不能删除，只能停用）
                $t->unsignedTinyInteger('status')->default(1);
                $t->unsignedInteger('version')->default(1);
                $t->integer('sort')->default(0);
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('typed_wallets')) {
            Schema::create('typed_wallets', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('company_id');
                $t->string('wallet_code', 32);
                // 以下余额只是缓存，可以由 wallet_entries（wallet_code = 本类型）重算，billing:reconcile 会对
                $t->bigInteger('available_cents')->default(0);
                $t->bigInteger('gift_cents')->default(0);
                $t->bigInteger('frozen_cents')->default(0);
                // 应缴额（partner-service 推送），保证金「只退超出部分」用
                $t->bigInteger('required_cents')->default(0);
                $t->unsignedBigInteger('required_revision')->default(0); // Y：partner 用毫秒时间戳做 revision（约 1.8e12），int 装不下
                $t->timestamps();
                $t->unique(['company_id', 'wallet_code']);
            });
        }

        if (! Schema::hasTable('typed_wallet_ops')) {
            Schema::create('typed_wallet_ops', function (Blueprint $t): void {
                $t->id();
                $t->string('op_no', 40)->unique();
                $t->string('idempotency_key', 128)->unique();
                $t->unsignedBigInteger('company_id')->index();
                $t->string('wallet_code', 32);
                // freeze / unfreeze / deduct / release / transfer-to-cash / refund-to-cash
                $t->string('op', 24);
                $t->bigInteger('amount_cents');
                $t->string('from_bucket', 16)->nullable();
                $t->unsignedBigInteger('operator_id')->default(0);
                $t->unsignedBigInteger('approver_id')->default(0);
                $t->string('reason', 255)->nullable();
                $t->string('ref_type', 48)->nullable();
                $t->string('ref_id', 64)->nullable();
                $t->string('service', 48)->default('');
                $t->string('txn_no', 40)->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }

        if (! Schema::hasTable('penalties')) {
            Schema::create('penalties', function (Blueprint $t): void {
                $t->id();
                // 违约账单就是一张 type=PENALTY 的订单，单号相同
                $t->string('order_no', 40)->unique();
                $t->unsignedBigInteger('company_id')->index();
                $t->bigInteger('amount_cents');
                $t->bigInteger('frozen_cash_cents')->default(0);
                $t->bigInteger('frozen_typed_cents')->default(0);
                $t->string('typed_wallet_code', 32)->nullable();
                // 建单时冻不够的部分（待缴）；执行后由企业补缴
                $t->bigInteger('arrears_cents')->default(0);
                $t->bigInteger('arrears_paid_cents')->default(0);
                // FROZEN（申诉期，已冻结未划走）/ EXECUTED（已扣，可能还有待缴）/ SETTLED（全部缴清）/ CANCELLED（撤销，已解冻）
                $t->string('status', 16)->default('FROZEN');
                $t->json('deduct_order')->nullable();
                $t->timestamp('appeal_ends_at')->nullable();
                $t->string('reason', 255)->nullable();
                $t->unsignedBigInteger('operator_id')->default(0);
                $t->unsignedBigInteger('approver_id')->default(0);
                $t->unsignedBigInteger('executed_by')->default(0);
                $t->timestamp('executed_at')->nullable();
                $t->unsignedBigInteger('cancelled_by')->default(0);
                $t->timestamp('cancelled_at')->nullable();
                $t->string('cancel_reason', 255)->nullable();
                $t->timestamps();
                $t->index(['status', 'appeal_ends_at']);
            });
        }

        if (! Schema::hasTable('partner_callbacks')) {
            Schema::create('partner_callbacks', function (Blueprint $t): void {
                $t->id();
                // 订单号 + 状态（同一张单同一个状态只回调一次）
                $t->string('event_key', 80)->unique();
                $t->string('order_no', 40)->index();
                $t->json('payload');
                // PENDING / DONE / DEAD（重试次数用完）
                $t->string('status', 16)->default('PENDING');
                $t->unsignedInteger('attempts')->default(0);
                $t->timestamp('next_at')->nullable();
                $t->string('last_error', 500)->nullable();
                $t->timestamp('done_at')->nullable();
                $t->timestamps();
                $t->index(['status', 'next_at']);
            });
        }

        // 伙伴订单退款（A 包：付款后被驳回、平台原因退出按天退、升级取消）。只退平台收入部分，按原付款来源退回
        if (! Schema::hasTable('partner_refunds')) {
            Schema::create('partner_refunds', function (Blueprint $t): void {
                $t->id();
                $t->string('refund_no', 40)->unique();
                $t->string('idempotency_key', 128)->unique();
                $t->string('order_no', 40)->index();
                $t->unsignedBigInteger('company_id')->index();
                $t->bigInteger('amount_cents');
                // CASH = 企业现金；TYPED = 退回原付款的类型化钱包（wallet_code）
                $t->string('to_account', 16)->default('CASH');
                $t->string('wallet_code', 32)->nullable();
                $t->string('reason', 255)->nullable();
                $t->unsignedBigInteger('operator_id')->default(0);
                $t->string('txn_no', 40)->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('entitlement_grants')) {
            Schema::create('entitlement_grants', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('company_id');
                // PARTNER（伙伴身份）等；source_ref = 身份编号
                $t->string('source', 32);
                $t->string('source_ref', 64);
                $t->string('meter_key', 48);
                // ADD / MAX / MIN / OVERRIDE / OR
                $t->string('mode', 16);
                $t->bigInteger('value');
                $t->timestamp('valid_until')->nullable();
                $t->unsignedBigInteger('updated_by')->default(0);
                $t->timestamps();
                $t->unique(['company_id', 'source', 'source_ref', 'meter_key'], 'entitlement_grants_key_unique');
                $t->index(['company_id', 'meter_key']);
            });
        }

        if (! Schema::hasTable('billing_gifts')) {
            Schema::create('billing_gifts', function (Blueprint $t): void {
                $t->id();
                $t->string('idempotency_key', 128)->unique();
                $t->unsignedBigInteger('company_id')->index();
                $t->string('source_ref', 64)->nullable();
                $t->json('items');
                $t->json('result');
                // ACTIVE / REVOKED
                $t->string('status', 16)->default('ACTIVE');
                $t->json('revoke_result')->nullable();
                $t->timestamp('revoked_at')->nullable();
                $t->unsignedBigInteger('operator_id')->default(0);
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('edition_coupons')) {
            Schema::create('edition_coupons', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('company_id')->index();
                $t->string('edition_code', 32);
                $t->unsignedInteger('months');
                $t->string('source_ref', 64)->nullable();
                $t->string('idempotency_key', 128)->nullable()->unique();
                $t->timestamp('expires_at')->nullable();
                // ACTIVE / USED / REVOKED
                $t->string('status', 16)->default('ACTIVE');
                $t->string('used_order_no', 40)->nullable();
                $t->timestamp('used_at')->nullable();
                $t->timestamp('revoked_at')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('sandbox_companies')) {
            Schema::create('sandbox_companies', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('sandbox_company_id')->unique();
                $t->unsignedBigInteger('origin_company_id');
                $t->unsignedBigInteger('payer_company_id');
                $t->string('delegation_id', 64)->nullable();
                // ACTIVE / DELETED（销毁后别名失效，沙箱企业的用量记回它自己）
                $t->string('status', 16)->default('ACTIVE');
                $t->timestamp('deleted_at')->nullable();
                $t->timestamps();
            });
        }

        $this->addColumns('orders', [
            'sub_type' => fn (Blueprint $t) => $t->string('sub_type', 16)->nullable(),
            'title' => fn (Blueprint $t) => $t->string('title', 128)->nullable(),
            'ext_service' => fn (Blueprint $t) => $t->string('ext_service', 48)->nullable(),
            'ext_idem_key' => fn (Blueprint $t) => $t->string('ext_idem_key', 128)->nullable()->unique(),
            'ref_type' => fn (Blueprint $t) => $t->string('ref_type', 48)->nullable(),
            'ref_id' => fn (Blueprint $t) => $t->string('ref_id', 64)->nullable(),
            'target_wallet_type' => fn (Blueprint $t) => $t->string('target_wallet_type', 32)->nullable(),
            'order_lines' => fn (Blueprint $t) => $t->json('order_lines')->nullable(),
            'paid_typed_cents' => fn (Blueprint $t) => $t->bigInteger('paid_typed_cents')->default(0),
            'paid_wallet_code' => fn (Blueprint $t) => $t->string('paid_wallet_code', 32)->nullable(),
            'operator_id' => fn (Blueprint $t) => $t->unsignedBigInteger('operator_id')->default(0),
        ]);
        $this->addColumns('wallet_entries', [
            'wallet_code' => fn (Blueprint $t) => $t->string('wallet_code', 32)->nullable(),
        ]);
        if (! $this->hasIndex('wallet_entries', 'wallet_entries_company_wallet_account_index')) {
            Schema::table('wallet_entries', fn (Blueprint $t) => $t->index(['company_id', 'wallet_code', 'account'], 'wallet_entries_company_wallet_account_index'));
        }
        foreach (['usage_ledger', 'reservations'] as $table) {
            $this->addColumns($table, [
                'origin_company_id' => fn (Blueprint $t) => $t->unsignedBigInteger('origin_company_id')->nullable(),
                'delegation_id' => fn (Blueprint $t) => $t->string('delegation_id', 64)->nullable(),
            ]);
        }
        if (! $this->hasIndex('usage_ledger', 'usage_ledger_delegation_index')) {
            Schema::table('usage_ledger', fn (Blueprint $t) => $t->index(['delegation_id', 'meter_key'], 'usage_ledger_delegation_index'));
        }

        // 目录与钱包类型种子（只补缺）：部署脚本只跑 migrate 时这里也能补上
        if (Schema::hasTable('editions') && Schema::hasTable('meters')) {
            (new CatalogSeeder)->run();
        }
        (new PartnerBillingSeeder)->run();
    }

    /** @param array<string, callable(Blueprint):mixed> $cols */
    private function addColumns(string $table, array $cols): void
    {
        foreach ($cols as $name => $def) {
            if (! Schema::hasColumn($table, $name)) {
                Schema::table($table, function (Blueprint $t) use ($def): void {
                    $def($t);
                });
            }
        }
    }

    private function hasIndex(string $table, string $index): bool
    {
        try {
            foreach (Schema::getIndexes($table) as $i) {
                if (($i['name'] ?? '') === $index) {
                    return true;
                }
            }
        } catch (\Throwable) {
        }

        return false;
    }

    public function down(): void
    {
        foreach (['sandbox_companies', 'edition_coupons', 'billing_gifts', 'entitlement_grants', 'partner_refunds', 'partner_callbacks', 'penalties', 'typed_wallet_ops', 'typed_wallets', 'wallet_types'] as $table) {
            Schema::dropIfExists($table);
        }
        // 已有表上加的列保留（只加不删，回滚时不动已有表，避免丢数据）
    }
};
