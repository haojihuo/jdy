<?php

use App\Billing\Commission\CommissionRules;
use App\Billing\Commission\CommissionWallet;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 服务商体系 V2 · N2 推广佣金（契约 product/20 §1 第 3、4 条，§2 V1–V3）。只新建表 + 补种子，不改已有表；重跑安全。
 *
 *   commission_rule_sets / commission_rules  分成规则（带版本；平台每保存一次生成新版本，旧版本留档）
 *   commission_sources       计提来源：一笔付款（订阅 / 资源包整单，或市场订单的一行）一条，source_key 唯一 → 同一付款只计提一次
 *   commission_items         佣金明细：ACCRUAL（计提）/ CLAWBACK（已结算后退款的追偿，负数）
 *   commission_refunds       退款对佣金的影响记录（冷静期内冲销 IN_PLACE / 已结算追偿 CLAWBACK），(source_key, refund_ref) 唯一
 *   commission_statements    月度账单（平台双审后入伙伴「推广收益」钱包）
 *   commission_debts / commission_debt_applications  追偿抵扣不完的欠款，后续账单先抵
 * 种子：规则 v1（契约 §1 第 3 条）、钱包类型 PROMO_EARNINGS「推广收益」（只补缺，平台改过不覆盖）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('commission_rule_sets')) {
            Schema::create('commission_rule_sets', function (Blueprint $t): void {
                $t->id();
                $t->unsignedInteger('version')->unique();
                $t->string('status', 12)->default('ACTIVE');     // ACTIVE（当前）/ RETIRED（被新版本替换）
                $t->string('note', 255)->nullable();
                $t->unsignedBigInteger('created_by')->default(0);
                $t->timestamp('effective_from');                   // 付款时刻 ≥ 它的按这一版算
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('commission_rules')) {
            Schema::create('commission_rules', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('rule_set_id');
                $t->unsignedInteger('version');
                $t->string('revenue_type', 24);                   // FIRST_PURCHASE / RENEWAL / UPGRADE / AI_POINTS / RESOURCE_PACK / OFFICIAL_APP / THIRD_PARTY_APP
                $t->string('tier_code', 24);                      // BASIC / GROWTH / CORE / STRATEGIC，或 *（所有等级）
                $t->unsignedInteger('rate_bp');                   // 万分比
                $t->timestamps();
                $t->unique(['rule_set_id', 'revenue_type', 'tier_code'], 'uk_commission_rules');
            });
        }
        if (! Schema::hasTable('commission_sources')) {
            Schema::create('commission_sources', function (Blueprint $t): void {
                $t->id();
                $t->string('source_key', 96)->unique();           // order:{订单号} / market:{订单号}:{行号}
                $t->string('order_no', 40)->index();
                $t->unsignedInteger('line_no')->nullable();
                $t->string('order_type', 16);
                $t->unsignedBigInteger('company_id')->index();    // 付款企业
                $t->string('revenue_type', 24);
                $t->bigInteger('paid_cash_cents');                // 这笔（这一行）的实付现金
                $t->unsignedInteger('base_ratio_bp')->default(10000); // 计提基数 = 实付现金 × 本比例（第三方应用 = 平台佣金比例）
                $t->bigInteger('base_cents');                     // 计提基数（分）
                $t->bigInteger('refunded_cash_cents')->default(0); // 处理前就退了的现金（计提时扣掉）
                $t->timestamp('paid_at');
                $t->string('status', 12)->default('PENDING');     // PENDING / ACCRUED / SKIPPED / ERROR
                $t->string('skip_reason', 48)->nullable();
                $t->unsignedInteger('attempts')->default(0);
                $t->timestamp('next_attempt_at')->nullable();
                $t->string('last_error', 255)->nullable();
                $t->unsignedBigInteger('item_id')->nullable();
                $t->timestamps();
                $t->index(['status', 'next_attempt_at']);
            });
        }
        if (! Schema::hasTable('commission_items')) {
            Schema::create('commission_items', function (Blueprint $t): void {
                $t->id();
                $t->string('item_no', 40)->unique();
                $t->string('idempotency_key', 160)->unique();     // 计提 = source_key；追偿 = cb:{source_key}:{refund_ref}
                $t->string('item_type', 12);                      // ACCRUAL / CLAWBACK
                $t->string('source_key', 96)->index();
                $t->unsignedBigInteger('parent_item_id')->nullable();
                $t->unsignedBigInteger('subject_id')->index();    // 伙伴主体
                $t->unsignedBigInteger('partner_company_id')->nullable();
                $t->unsignedBigInteger('binding_id')->nullable();
                $t->unsignedBigInteger('company_id')->index();    // 付款企业
                $t->string('order_no', 40)->index();
                $t->unsignedInteger('line_no')->nullable();
                $t->string('revenue_type', 24);
                $t->string('tier_code', 24);
                $t->string('tier_source', 16)->default('n1');     // n1（PartnerTier::tierAt）/ fallback（N1 未交付时的假实现）
                $t->unsignedInteger('rule_version')->default(0);
                $t->unsignedInteger('rate_bp');
                $t->bigInteger('base_cents');                     // 计提基数（快照）
                $t->bigInteger('amount_cents');                   // 当前佣金（计提为正，追偿为负；冷静期内退款直接调减）
                $t->bigInteger('original_cents');                 // 计提时的佣金
                $t->bigInteger('reversed_cents')->default(0);     // 已被退款冲销 / 追偿的合计（正数）
                $t->string('status', 16);                         // PENDING（冷静期）/ DUE（待出账）/ IN_STATEMENT / SETTLED / VOID
                $t->timestamp('paid_at');
                $t->timestamp('cooling_ends_at');
                $t->unsignedBigInteger('statement_id')->nullable()->index();
                $t->timestamps();
                $t->index(['subject_id', 'status']);
                $t->index(['status', 'cooling_ends_at']);
            });
        }
        if (! Schema::hasTable('commission_refunds')) {
            Schema::create('commission_refunds', function (Blueprint $t): void {
                $t->id();
                $t->string('source_key', 96);
                $t->string('refund_ref', 64);                     // refund:{退款单号} / mrefund:{市场退款单号}
                $t->bigInteger('refund_cash_cents');
                $t->bigInteger('commission_cents')->default(0);   // 这次冲销 / 追偿的佣金
                $t->string('mode', 12);                           // BEFORE_ACCRUAL / IN_PLACE / CLAWBACK / NONE
                $t->unsignedBigInteger('item_id')->nullable();
                $t->unsignedBigInteger('clawback_item_id')->nullable();
                $t->timestamp('created_at')->nullable();
                $t->unique(['source_key', 'refund_ref'], 'uk_commission_refunds');
            });
        }
        if (! Schema::hasTable('commission_statements')) {
            Schema::create('commission_statements', function (Blueprint $t): void {
                $t->id();
                $t->string('statement_no', 40)->unique();
                $t->unsignedBigInteger('subject_id')->index();
                $t->unsignedBigInteger('partner_company_id')->nullable();
                $t->string('period', 7);                          // YYYY-MM（账期 = 上月）
                $t->unsignedTinyInteger('live_key')->nullable();  // 驳回的为 NULL：同一伙伴同一账期只有一张有效账单
                $t->timestamp('cutoff_at');                       // 冷静期截止线：cooling_ends_at ≤ 它的明细进本单
                $t->unsignedInteger('item_count')->default(0);
                $t->bigInteger('accrual_cents')->default(0);      // 计提合计（正）
                $t->bigInteger('clawback_cents')->default(0);     // 追偿合计（正数表示）
                $t->bigInteger('net_cents')->default(0);          // 计提 − 追偿
                $t->bigInteger('debt_offset_cents')->default(0);  // 抵掉的历史欠款
                $t->bigInteger('payable_cents')->default(0);      // 入钱包金额
                $t->bigInteger('new_debt_cents')->default(0);     // 本单不够抵、新记的欠款
                $t->string('status', 16)->default('GENERATED');   // GENERATED / FIRST_APPROVED / CREDITED / REJECTED
                $t->unsignedBigInteger('first_reviewer_id')->nullable();
                $t->timestamp('first_reviewed_at')->nullable();
                $t->unsignedBigInteger('second_reviewer_id')->nullable();
                $t->timestamp('second_reviewed_at')->nullable();
                $t->string('review_note', 255)->nullable();
                $t->string('reject_reason', 255)->nullable();
                $t->string('wallet_code', 32)->nullable();
                $t->string('txn_no', 40)->nullable();
                $t->timestamp('credited_at')->nullable();
                $t->timestamps();
                $t->unique(['subject_id', 'period', 'live_key'], 'uk_commission_statements_live');
            });
        }
        if (! Schema::hasTable('commission_debts')) {
            Schema::create('commission_debts', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('subject_id')->index();
                $t->bigInteger('amount_cents');
                $t->bigInteger('remaining_cents');
                $t->unsignedBigInteger('origin_statement_id')->nullable();
                $t->string('status', 12)->default('OPEN');        // OPEN / CLEARED
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('commission_debt_applications')) {
            Schema::create('commission_debt_applications', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('debt_id')->index();
                $t->unsignedBigInteger('statement_id')->index();
                $t->bigInteger('amount_cents');
                $t->timestamp('created_at')->nullable();
            });
        }

        CommissionRules::seed();
        CommissionWallet::seedWalletType();
    }

    public function down(): void
    {
        foreach (['commission_debt_applications', 'commission_debts', 'commission_statements', 'commission_refunds', 'commission_items',
            'commission_sources', 'commission_rules', 'commission_rule_sets'] as $table) {
            Schema::dropIfExists($table);
        }
        if (Schema::hasTable('wallet_types')) {
            // 只删没人用过的种子钱包类型
            $code = CommissionWallet::CODE;
            if (! DB::table('typed_wallets')->where('wallet_code', $code)->exists()) {
                DB::table('wallet_types')->where('code', $code)->delete();
            }
        }
    }
};
