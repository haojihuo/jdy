<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 应用市场的 billing 增量（契约 product/15 §5.2 MH1–MH11，M2 §5）。只加不改：
 *   - 已有表只加可空 / 有默认值的列，不改已有列、不删已有索引，已有数据（含已上线的伙伴订单）原样保留；
 *   - 每一步先判断是否已存在，重跑安全；down 只删本迁移加的东西。
 *
 * 新表：
 *   market_order_lines        市场订单行明细（行号、商品、SKU、主人伙伴、分摊、抵扣、折扣与承担方、补贴、税目、定价快照、
 *                             撮合预留字段、结算基数），以及每行的支付构成（现金 / 赠送金 / 类型化钱包）和已退构成 —— 原路退按它拆
 *   market_refunds            市场订单退款（按行、按支付构成原路退；双人：发起人 ≠ 审批人）
 *   market_outbox             外发箱：回调 market（支付 / 关单 / 退款）、投 partner 事件（欠款逾期）、投 market 套餐赠品
 *   partner_settlement_items  结算明细（M2 §5.2 状态机；§5.6 撮合字段现在就建）
 *   partner_statements        结算单（周期、起付额滚存、statement_kind、方向、验票、付款、抵销）
 *   partner_debts             伙伴欠款（退款冲回不够抵 → 四级追偿）
 *   partner_debt_applications 欠款每次被抵 / 扣 / 收回的记录
 *   settlement_ops            结算侧双人操作（付款、扣保证金、调账、收到应付平台款）
 *   settlement_reversals      退款冲回记录（幂等）
 *   settlement_partners       伙伴结算档案（结算周期、起付额滚存）
 * 已有表加列：
 *   orders                    pay_recharge_no（市场订单选对公转账时关联的充值单）
 *   recharges                 for_order_no（这笔对公转账是为哪张市场订单付的，入账后自动付款）
 *   editions                  market_gift_items（套餐赠送的市场应用，K8）
 *   refunds                   gift_deduct_cents（套餐订单退款时扣掉的已安装赠品目录价）
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'pay_recharge_no')) {
            Schema::table('orders', function (Blueprint $t): void {
                $t->string('pay_recharge_no', 40)->nullable();
            });
        }
        if (! Schema::hasColumn('recharges', 'for_order_no')) {
            Schema::table('recharges', function (Blueprint $t): void {
                $t->string('for_order_no', 40)->nullable()->index();
            });
        }
        if (! Schema::hasColumn('editions', 'market_gift_items')) {
            Schema::table('editions', function (Blueprint $t): void {
                $t->json('market_gift_items')->nullable();
            });
        }
        if (! Schema::hasColumn('refunds', 'gift_deduct_cents')) {
            Schema::table('refunds', function (Blueprint $t): void {
                $t->bigInteger('gift_deduct_cents')->default(0);
            });
        }

        if (! Schema::hasTable('market_order_lines')) {
            Schema::create('market_order_lines', function (Blueprint $t): void {
                $t->id();
                $t->string('order_no', 40);
                $t->unsignedInteger('line_no');
                $t->unsignedBigInteger('company_id')->index();
                $t->unsignedBigInteger('product_id')->default(0);
                $t->string('product_code', 64)->nullable();
                $t->unsignedBigInteger('sku_id')->nullable();
                $t->string('title', 128)->default('');
                $t->unsignedInteger('qty')->default(1);
                // 标价、本行实付分摊（各行合计 = 订单金额）、凑单抵扣、折扣、补贴（全部是分）
                $t->bigInteger('list_cents')->default(0);
                $t->bigInteger('alloc_cents')->default(0);
                $t->bigInteger('owned_deduct_cents')->default(0);
                $t->bigInteger('discount_cents')->default(0);
                $t->string('discount_bearer', 16)->nullable(); // PLATFORM | PARTNER
                $t->bigInteger('subsidy_cents')->default(0);
                $t->string('tax_code', 32)->nullable();
                // 同单多票的口子（一期线下开）：同一 invoice_group 的行开一张票
                $t->string('invoice_group', 16)->nullable();
                $t->string('pricing_snapshot_id', 64)->nullable();
                // 主人：owner_type 显式区分自营（PLATFORM）与伙伴（PARTNER），不靠 id 魔数（伙伴主体 id 从 1 自增，会和「自营 = 1」撞）
                $t->string('owner_type', 12)->default('PLATFORM');
                $t->unsignedBigInteger('owner_partner_id')->nullable();
                $t->unsignedBigInteger('partner_company_id')->nullable();
                // 撮合预留（M2 §5.6）：一期经销制固定 卖方 / 收款方 / 开票方 = 平台（*_type = PLATFORM，对应 id 为空）
                $t->string('settle_mode', 16)->default('RESALE');
                $t->string('seller_type', 12)->default('PLATFORM');
                $t->unsignedBigInteger('seller_partner_id')->nullable();
                $t->string('payee_id', 32)->default('PLATFORM');
                $t->string('invoice_issuer_type', 12)->default('PLATFORM');
                $t->unsignedBigInteger('invoice_issuer_id')->nullable();
                $t->string('bundle_group', 32)->nullable();
                $t->unsignedBigInteger('bundle_id')->nullable();
                $t->string('fulfill_type', 16)->nullable();
                $t->unsignedInteger('depends_on_line_no')->nullable();
                $t->integer('commission_bp')->nullable();
                // 伙伴结算基数（market 算好给：实付分摊 + 平台承担的折扣 + 平台补贴；自营行为 0）。对账恒等式用
                $t->bigInteger('settle_basis_cents')->default(0);
                // 这一行最后一条结算明细已推送（market 标 line_final），对账按等式核
                $t->timestamp('settle_final_at')->nullable();
                // 支付构成（付款时按 alloc_cents 比例拆，尾差归最后一行）与已退构成
                $t->bigInteger('paid_cash_cents')->default(0);
                $t->bigInteger('paid_gift_cents')->default(0);
                $t->bigInteger('paid_typed_cents')->default(0);
                $t->bigInteger('refunded_cash_cents')->default(0);
                $t->bigInteger('refunded_gift_cents')->default(0);
                $t->bigInteger('refunded_typed_cents')->default(0);
                $t->json('extra')->nullable();
                $t->timestamps();
                $t->unique(['order_no', 'line_no']);
                $t->index(['owner_type', 'owner_partner_id']);
            });
        }

        if (! Schema::hasTable('market_refunds')) {
            Schema::create('market_refunds', function (Blueprint $t): void {
                $t->id();
                $t->string('refund_no', 40)->unique();
                $t->string('idempotency_key', 128)->unique();
                $t->string('order_no', 40)->index();
                $t->string('market_order_no', 64)->nullable();
                $t->unsignedBigInteger('company_id')->index();
                $t->bigInteger('amount_cents');
                // 按支付构成拆好的金额（审批时按这个记账）
                $t->bigInteger('cash_cents')->default(0);
                $t->bigInteger('gift_cents')->default(0);
                $t->bigInteger('typed_cents')->default(0);
                $t->string('wallet_code', 32)->nullable();
                // [{line_no, amount_cents, cash_cents, gift_cents, typed_cents}]
                $t->json('lines');
                $t->string('reason', 255)->default('');
                // 退款原因分类（QUALITY / NO_REASON / PLATFORM / INSTALL_FAILED / SERVICE / AUTO …），只记录，结算冲回由 market 决定
                $t->string('reason_kind', 32)->nullable();
                $t->string('after_sale_no', 64)->nullable();
                // PENDING（待审批）/ REFUNDED（已原路退回）/ REJECTED
                $t->string('status', 16)->default('PENDING');
                $t->unsignedBigInteger('requested_by')->default(0);
                $t->unsignedBigInteger('reviewed_by')->default(0);
                $t->timestamp('reviewed_at')->nullable();
                $t->string('review_note', 255)->nullable();
                $t->string('txn_no', 40)->nullable();
                $t->timestamps();
                $t->index(['status', 'created_at']);
            });
        }

        if (! Schema::hasTable('market_outbox')) {
            Schema::create('market_outbox', function (Blueprint $t): void {
                $t->id();
                $t->string('event_key', 120)->unique();
                // MARKET_CALLBACK（订单状态 → market）/ PARTNER_EVENT（→ partner events）/ EDITION_GIFT（→ market edition-gifts）
                $t->string('kind', 24);
                $t->string('ref_no', 64)->nullable()->index();
                $t->json('payload');
                $t->string('status', 16)->default('PENDING');
                $t->unsignedInteger('attempts')->default(0);
                $t->timestamp('next_at')->nullable();
                $t->text('last_error')->nullable();
                $t->timestamp('done_at')->nullable();
                $t->timestamps();
                $t->index(['status', 'next_at']);
            });
        }

        if (! Schema::hasTable('partner_settlement_items')) {
            Schema::create('partner_settlement_items', function (Blueprint $t): void {
                $t->id();
                $t->string('item_no', 40)->unique();
                // 幂等键 = order_no:line_no:partner_id:milestone_no:type（M2 §5.7），调整 / 冲回行由 billing 自己生成
                $t->string('idempotency_key', 191)->unique();
                $t->unsignedBigInteger('partner_subject_id');
                $t->unsignedBigInteger('partner_company_id')->nullable();
                $t->unsignedBigInteger('membership_id')->nullable();
                $t->string('order_no', 40)->nullable();
                $t->string('market_order_no', 64)->nullable();
                $t->unsignedInteger('line_no')->nullable();
                $t->unsignedBigInteger('product_id')->nullable();
                // SALE / RETENTION / ADJUST / REFUND_REVERSAL / GIFT_PURCHASE
                $t->string('item_type', 24)->default('SALE');
                $t->unsignedBigInteger('bundle_id')->nullable();
                $t->unsignedInteger('milestone_no')->nullable();
                $t->integer('share_bp')->nullable();
                $t->boolean('retention_flag')->default(false);
                $t->string('discount_bearer', 16)->nullable();
                // 结算基数 = 伙伴到手 + 平台佣金；冲回行为负数
                $t->bigInteger('basis_cents');
                $t->integer('commission_bp')->default(0);
                $t->bigInteger('commission_cents')->default(0);
                $t->bigInteger('amount_cents');
                // PENDING / ON_HOLD / DUE / IN_STATEMENT / SETTLED / DISPUTED / VOID
                $t->string('status', 16)->default('PENDING');
                $t->timestamp('settle_due_at')->nullable();
                $t->string('hold_ref', 64)->nullable();
                $t->string('hold_prev_status', 16)->nullable();
                $t->unsignedBigInteger('statement_id')->nullable()->index();
                $t->unsignedBigInteger('parent_item_id')->nullable();
                $t->string('reversal_no', 40)->nullable();
                // 撮合预留（M2 §5.6）
                $t->string('settle_mode', 16)->default('RESALE');
                $t->string('split_instruction_no', 64)->nullable();
                $t->string('split_status', 16)->nullable();
                $t->string('psp_sub_merchant_id', 64)->nullable();
                $t->timestamp('split_at')->nullable();
                $t->string('note', 255)->nullable();
                $t->string('dispute_reason', 255)->nullable();
                $t->timestamp('settled_at')->nullable();
                $t->timestamps();
                $t->index(['partner_subject_id', 'status']);
                $t->index(['status', 'settle_due_at']);
                $t->index(['order_no', 'line_no']);
            });
        }

        if (! Schema::hasTable('partner_statements')) {
            Schema::create('partner_statements', function (Blueprint $t): void {
                $t->id();
                $t->string('statement_no', 40)->unique();
                $t->unsignedBigInteger('partner_subject_id');
                $t->unsignedBigInteger('partner_company_id')->nullable();
                // M202612 / S20261205 / W2026-50 / R{欠款号}
                $t->string('cycle_code', 40);
                // PURCHASE_PAYABLE（经销货款）/ COMMISSION_INVOICE（撮合佣金）/ RECEIVABLE（应付平台款，反向结算单）
                $t->string('statement_kind', 24)->default('PURCHASE_PAYABLE');
                $t->string('direction', 16)->default('PAYABLE');
                $t->string('status', 24)->default('GENERATED');
                $t->bigInteger('items_cents')->default(0);
                $t->bigInteger('commission_cents')->default(0);
                $t->bigInteger('debt_offset_cents')->default(0);
                $t->bigInteger('payable_cents')->default(0);
                $t->bigInteger('wallet_offset_cents')->default(0);
                $t->bigInteger('paid_cents')->default(0);
                $t->bigInteger('min_payout_carried_cents')->default(0);
                $t->timestamp('confirm_due_at')->nullable();
                $t->timestamp('confirmed_at')->nullable();
                $t->unsignedBigInteger('confirmed_by')->default(0);
                $t->boolean('auto_confirmed')->default(false);
                $t->unsignedBigInteger('reviewed_by')->default(0);
                $t->timestamp('reviewed_at')->nullable();
                $t->json('invoice')->nullable();
                $t->timestamp('invoice_submitted_at')->nullable();
                $t->unsignedBigInteger('invoice_verified_by')->default(0);
                $t->timestamp('invoice_verified_at')->nullable();
                $t->string('invoice_reject_note', 255)->nullable();
                $t->string('pay_op_no', 40)->nullable();
                $t->string('bank_serial_no', 64)->nullable();
                $t->timestamp('paid_at')->nullable();
                $t->timestamp('closed_at')->nullable();
                // 反向结算单的付款期限（宽限 15 天）
                $t->timestamp('due_at')->nullable();
                $t->unsignedBigInteger('debt_id')->nullable();
                $t->timestamps();
                $t->unique(['partner_subject_id', 'cycle_code', 'statement_kind'], 'pst_subject_cycle_kind_unique');
                $t->index(['status', 'confirm_due_at']);
            });
        }

        if (! Schema::hasTable('partner_debts')) {
            Schema::create('partner_debts', function (Blueprint $t): void {
                $t->id();
                $t->string('debt_no', 40)->unique();
                $t->unsignedBigInteger('partner_subject_id')->index();
                $t->unsignedBigInteger('partner_company_id')->nullable();
                // REFUND（退款冲回）/ COMPENSATION（K5 先行赔付追偿）/ PENALTY / OTHER
                $t->string('source', 16)->default('REFUND');
                // 先行赔付追偿的幂等键与市场赔付单号（K5）
                $t->string('idempotency_key', 128)->nullable()->unique();
                $t->string('ref_no', 64)->nullable();
                // ⑤ 转违约账单（K5 最后一级）：partner 违约账单号
                $t->string('penalty_no', 40)->nullable();
                $t->bigInteger('amount_cents');
                $t->bigInteger('recovered_cents')->default(0);
                // 四级追偿（M2 §5.5）：NETTING（抵后续各期）→ DEPOSIT_DUE（可扣保证金）→ RECEIVABLE_ISSUED（反向结算单）→ OVERDUE → CLEARED
                $t->string('stage', 24)->default('NETTING');
                $t->unsignedInteger('netting_cycles')->default(0);
                $t->string('last_cycle_code', 40)->nullable();
                $t->boolean('deposit_attempted')->default(false);
                $t->bigInteger('deposit_deducted_cents')->default(0);
                $t->unsignedBigInteger('origin_statement_id')->nullable();
                $t->unsignedBigInteger('receivable_statement_id')->nullable();
                $t->timestamp('due_at')->nullable();
                $t->timestamp('overdue_at')->nullable();
                $t->timestamp('cleared_at')->nullable();
                $t->string('note', 255)->nullable();
                $t->timestamps();
                $t->index(['stage', 'created_at']);
            });
        }

        if (! Schema::hasTable('partner_debt_applications')) {
            Schema::create('partner_debt_applications', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('debt_id')->index();
                // NETTING（下期货款抵减）/ DEPOSIT（扣保证金）/ RECEIVABLE（伙伴对公付款）
                $t->string('kind', 16);
                $t->bigInteger('amount_cents');
                $t->unsignedBigInteger('statement_id')->nullable();
                $t->string('op_no', 40)->nullable();
                $t->string('txn_no', 40)->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }

        if (! Schema::hasTable('settlement_ops')) {
            Schema::create('settlement_ops', function (Blueprint $t): void {
                $t->id();
                $t->string('op_no', 40)->unique();
                // PAY（结算单付款）/ DEPOSIT_DEDUCT（欠款扣保证金）/ ADJUST（调账明细）/ RECEIVABLE_RECEIVED（收到应付平台款）
                $t->string('kind', 24);
                $t->string('target_type', 24);
                $t->unsignedBigInteger('target_id');
                $t->bigInteger('amount_cents')->default(0);
                $t->json('payload')->nullable();
                $t->string('status', 16)->default('PENDING');
                $t->unsignedBigInteger('requested_by')->default(0);
                $t->unsignedBigInteger('reviewed_by')->default(0);
                $t->timestamp('reviewed_at')->nullable();
                $t->string('note', 255)->nullable();
                $t->string('review_note', 255)->nullable();
                $t->string('txn_no', 40)->nullable();
                $t->timestamps();
                $t->index(['kind', 'status']);
            });
        }

        if (! Schema::hasTable('settlement_reversals')) {
            Schema::create('settlement_reversals', function (Blueprint $t): void {
                $t->id();
                $t->string('reversal_no', 40)->unique();
                $t->string('idempotency_key', 128)->unique();
                $t->string('order_no', 40)->nullable();
                $t->unsignedInteger('line_no')->nullable();
                $t->string('refund_no', 40)->nullable();
                $t->bigInteger('basis_cents');
                $t->json('detail')->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }

        if (! Schema::hasTable('settlement_partners')) {
            Schema::create('settlement_partners', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('partner_subject_id')->unique();
                $t->unsignedBigInteger('partner_company_id')->nullable();
                // MONTHLY / SEMI_MONTHLY / WEEKLY（伙伴权益 p_settlement_cycle；BILLING_SETTLEMENT_CYCLE_MODE=MONTHLY_ONLY 时一律月结）
                $t->string('settlement_cycle', 16)->default('MONTHLY');
                // 起付额不够、滚入下期的金额
                $t->bigInteger('carried_cents')->default(0);
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        foreach (['settlement_partners', 'settlement_reversals', 'settlement_ops', 'partner_debt_applications', 'partner_debts',
            'partner_statements', 'partner_settlement_items', 'market_outbox', 'market_refunds', 'market_order_lines'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach ([['refunds', 'gift_deduct_cents'], ['editions', 'market_gift_items'], ['orders', 'pay_recharge_no']] as [$table, $col]) {
            if (Schema::hasColumn($table, $col)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($col));
            }
        }
        if (Schema::hasColumn('recharges', 'for_order_no')) {
            Schema::table('recharges', function (Blueprint $t): void {
                $t->dropIndex(['for_order_no']);
                $t->dropColumn('for_order_no');
            });
        }
    }
};
