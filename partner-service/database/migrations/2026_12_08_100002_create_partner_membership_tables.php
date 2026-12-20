<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A 包（Core）运行类表：主体、身份（状态机 Z14）、计期、变更单、时间线、礼包发放、p_* 计数、退出义务与资金结算步骤、续费尝试、团队分工。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 主体（Z3：企业 / 个体户挂 company_id；自然人挂 user_id、company_id 为空）
        Schema::create('pt_subjects', function (Blueprint $t) {
            $t->id();
            $t->string('subject_type', 24);                     // ENTERPRISE / INDIVIDUAL_BUSINESS / NATURAL_PERSON
            $t->unsignedBigInteger('company_id')->nullable()->unique();
            $t->unsignedBigInteger('user_id')->nullable()->unique(); // 只有自然人主体填
            $t->string('credit_code', 32)->nullable()->unique();
            $t->string('display_name', 128)->default('');
            $t->string('status', 12)->default('NORMAL');        // NORMAL / INACTIVE / BLACKLISTED
            $t->timestamp('first_joined_at')->nullable();
            $t->timestamp('blacklisted_at')->nullable();
            $t->timestamps();
        });

        // 身份（membership）
        Schema::create('pt_memberships', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('company_id')->nullable();   // 冗余，自然人为空
            $t->unsignedBigInteger('role_type_id');
            $t->string('role_type_code', 32);
            $t->unsignedInteger('role_type_version');
            $t->unsignedBigInteger('plan_id');                  // 指向具体版本的 pt_plans 行
            $t->string('plan_code', 32);
            $t->string('status', 12);                           // Z14
            $t->string('status_reason', 255)->nullable();
            $t->json('hold_flags')->nullable();                 // 限制标记 Z14，["PLATFORM_FROZEN", ...]
            $t->unsignedSmallInteger('period_months')->default(12);
            $t->timestamp('applied_at')->nullable();
            $t->timestamp('activated_at')->nullable();          // 首次生效
            $t->timestamp('period_start')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('grace_ends_at')->nullable();
            $t->timestamp('suspend_ends_at')->nullable();
            $t->timestamp('deactivated_at')->nullable();
            $t->timestamp('exit_started_at')->nullable();
            $t->timestamp('exited_at')->nullable();
            $t->string('exit_reason_type', 16)->nullable();     // VOLUNTARY / AUTO / PLATFORM / EXPEL
            $t->boolean('auto_renew')->default(true);
            $t->json('renew_sources')->nullable();
            $t->string('current_flow_instance_id', 64)->nullable(); // B 的流程实例
            $t->unsignedInteger('revision')->default(1);        // 每次变更 +1（grants 下发、乐观校验用）
            $t->unsignedTinyInteger('live_key')->nullable();    // 终态（REJECTED/WITHDRAWN/EXITED）为 NULL，否则 1
            $t->timestamps();
            $t->unique(['subject_id', 'role_type_id', 'live_key'], 'uk_pt_memberships_live'); // 同一角色同时只有一个未终结的身份
            $t->index(['status', 'expires_at']);
            $t->index(['status', 'grace_ends_at']);
            $t->index('company_id');
        });

        Schema::create('pt_membership_periods', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('membership_id');
            $t->string('order_no', 64)->unique();               // billing 订单号
            $t->string('kind', 12);                             // NEW / RENEW / UPGRADE
            $t->unsignedBigInteger('plan_id');
            $t->unsignedSmallInteger('months')->default(12);
            $t->timestamp('starts_at')->nullable();             // NEW：生效时才定（计期从生效开始，P1 §5）
            $t->timestamp('ends_at')->nullable();
            $t->unsignedBigInteger('paid_cents')->default(0);    // 年费部分（billing 为准，这里只是镜像）
            $t->timestamp('paid_at')->nullable();
            $t->timestamp('voided_at')->nullable();
            $t->timestamps();
            $t->index('membership_id');
        });

        // 变更单：一个身份同时只有一张未完成的（open_key）
        Schema::create('pt_plan_changes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('membership_id');
            $t->string('type', 16);                             // UPGRADE / DOWNGRADE / RENEW_SWITCH
            $t->unsignedBigInteger('from_plan_id');
            $t->unsignedBigInteger('to_plan_id');
            $t->string('to_plan_code', 32);
            $t->string('status', 16);                           // FLOW / PENDING_PAY / PENDING_DEPOSIT / SCHEDULED / APPLIED / CANCELLED
            $t->bigInteger('amount_cents')->default(0);         // 补差价
            $t->string('order_no', 64)->nullable();
            $t->string('flow_instance_id', 64)->nullable();
            $t->timestamp('effective_at')->nullable();
            $t->timestamp('deadline_at')->nullable();           // PENDING_DEPOSIT 最晚补足时间
            $t->unsignedTinyInteger('open_key')->nullable();    // 完成 / 取消后为 NULL
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['membership_id', 'open_key'], 'uk_pt_plan_changes_open');
        });

        // 时间线（不可删除）
        Schema::create('pt_membership_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('membership_id');
            $t->string('action', 32);
            $t->string('from_status', 12)->nullable();
            $t->string('to_status', 12)->nullable();
            $t->string('from_plan', 32)->nullable();
            $t->string('to_plan', 32)->nullable();
            $t->string('operator_type', 12);                    // USER / PLATFORM / SYSTEM / FLOW
            $t->unsignedBigInteger('operator_id')->nullable();
            $t->string('reason', 500)->nullable();
            $t->json('payload')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['membership_id', 'created_at']);
        });

        // 礼包发放：同一主体同一角色类型同一项终身只发一次
        Schema::create('pt_gift_grants', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('role_type_id');
            $t->unsignedBigInteger('membership_id');
            $t->string('item_code', 32);
            $t->string('item_type', 24);
            $t->bigInteger('amount')->default(0);
            $t->json('item')->nullable();                       // 发放时的礼包项快照
            $t->string('billing_ref', 64)->nullable();
            $t->string('status', 16)->default('PENDING');       // PENDING / GRANTED / CLAWED_BACK / VOID / FAILED
            $t->timestamp('release_at')->nullable();
            $t->timestamp('granted_at')->nullable();
            $t->timestamp('clawed_back_at')->nullable();
            $t->string('error', 255)->nullable();
            $t->timestamps();
            $t->unique(['subject_id', 'role_type_id', 'item_code'], 'uk_pt_gift_once');
        });

        // p_* 计数（契约 §4 PartnerEntitlements 以主体为单位）
        Schema::create('pt_entitlement_counters', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id');
            $t->string('key', 48);
            $t->string('period', 12);                           // D20261207 / M202612 / STOCK
            $t->bigInteger('used')->default(0);
            $t->timestamps();
            $t->unique(['subject_id', 'key', 'period'], 'uk_pt_counters');
        });

        Schema::create('pt_entitlement_slots', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id');
            $t->string('key', 48);
            $t->string('slot_key', 128);                        // 调用方幂等键（委托单号等）
            $t->string('period', 12);
            $t->unsignedInteger('qty')->default(1);
            $t->timestamp('acquired_at')->nullable();
            $t->timestamp('released_at')->nullable();
            $t->unique(['subject_id', 'key', 'slot_key'], 'uk_pt_slots');
        });

        // 退出义务清单：各模块监听 membership.exit_requested 后登记，结清后回报
        Schema::create('pt_exit_obligations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('membership_id');
            $t->string('kind', 16);                             // DELEGATION / COLLAB / MARKET / COMPLAINT / DEBT / DEPENDENT / OTHER
            $t->string('ref', 64);
            $t->string('owner', 24);                            // 模块名：Delegation / Coop / Score / billing ...
            $t->string('title', 255)->nullable();
            $t->string('status', 12)->default('OPEN');          // OPEN / RESOLVED / WAIVED
            $t->timestamp('deadline_at')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->string('note', 255)->nullable();
            $t->timestamps();
            $t->unique(['membership_id', 'kind', 'ref'], 'uk_pt_obligations');
        });

        // 退出资金结算步骤（编排 + 幂等 + 失败重试）。顺序见 ExitSettlement
        Schema::create('pt_exit_settlements', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('membership_id');
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('step', 24);                             // END_GRANTS / CLAWBACK_GIFTS / FREEZE_DEPOSIT / PREPAID_TO_CASH / FEE_REFUND / DEPOSIT_REFUND
            $t->unsignedSmallInteger('seq');
            $t->bigInteger('amount_cents')->default(0);
            $t->string('status', 12)->default('PENDING');       // PENDING / DONE / SKIPPED / FAILED
            $t->timestamp('due_at')->nullable();
            $t->unsignedSmallInteger('tries')->default(0);
            $t->string('idempotency_key', 96)->unique();
            $t->json('result')->nullable();
            $t->string('error', 500)->nullable();
            $t->timestamp('done_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'due_at']);
        });

        Schema::create('pt_renewal_attempts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('membership_id');
            $t->timestamp('target_expires_at')->nullable();
            $t->date('attempted_on');
            $t->string('order_no', 64)->nullable();
            $t->string('result', 16);                           // PAID / PENDING / FAILED
            $t->string('error', 255)->nullable();
            $t->timestamps();
            $t->unique(['membership_id', 'attempted_on'], 'uk_pt_renew_attempt');
        });

        // 团队分工（PARTNER_ADMIN / COOP_MANAGER / DELEGATE_STAFF / FINANCE）；超管默认全部，不落表
        Schema::create('pt_company_staff', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->string('role', 24);
            $t->string('display_name', 64)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'user_id', 'role'], 'uk_pt_staff');
            $t->index(['company_id', 'role']);
        });

        // 我方建的 billing 订单（回调幂等、5 分钟兜底查单）
        Schema::create('pt_billing_orders', function (Blueprint $t) {
            $t->id();
            $t->string('request_no', 64)->unique();             // 我方单号 = billing 幂等键
            $t->string('order_no', 64)->nullable()->unique();   // billing 单号
            $t->unsignedBigInteger('company_id');
            $t->string('type', 16);                             // PARTNER_FEE / WALLET_TOPUP
            $t->string('sub_type', 16)->nullable();             // NEW / RENEW / UPGRADE
            $t->string('ref_type', 24);                         // PT_MEMBERSHIP / PT_PLAN_CHANGE / PT_WALLET_TOPUP
            $t->string('ref_id', 64);
            $t->bigInteger('amount_cents');
            $t->json('lines')->nullable();
            $t->string('status', 12)->default('PENDING');       // PENDING / PAID / CLOSED / REFUNDED
            $t->timestamp('paid_at')->nullable();
            $t->timestamp('handled_at')->nullable();            // 我方履约完成
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['pt_billing_orders', 'pt_company_staff', 'pt_renewal_attempts', 'pt_exit_settlements', 'pt_exit_obligations', 'pt_entitlement_slots', 'pt_entitlement_counters', 'pt_gift_grants', 'pt_membership_events', 'pt_plan_changes', 'pt_membership_periods', 'pt_memberships', 'pt_subjects'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
