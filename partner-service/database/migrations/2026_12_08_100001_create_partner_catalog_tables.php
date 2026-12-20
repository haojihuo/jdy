<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A 包（Core）配置类表：能力字典、权益字典、角色类型（含版本化能力集、关系）、伙伴套餐（价格 Z2、权益、礼包）。
 * 契约 §4：A 的迁移时间戳段 2026_12_08_1*，表前缀 pt_。
 * 规则：被引用过的角色类型 / 套餐 / 能力只停用不删除（P1 §6.5），所以这里没有级联删除。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 能力字典（P1 §2.2，24 项，系统固定，种子只读）
        Schema::create('pt_capabilities', function (Blueprint $t) {
            $t->id();
            $t->string('code', 48)->unique();
            $t->string('name', 64);
            $t->string('group', 24);
            $t->string('risk_level', 8);                       // LOW / MID / HIGH
            $t->json('params_schema')->nullable();
            $t->json('system_requires')->nullable();          // 前置条件说明：{any_of:[caps], wallet:'DEPOSIT', certified_company:true}
            $t->string('executor', 32)->nullable();
            $t->string('phase', 24)->default('P1');
            $t->boolean('natural_person_allowed')->default(false); // Z3：自然人只能有 CAP_CONSOLE、CAP_REFERRAL
            $t->boolean('enabled')->default(true);            // 例如 CAP_INVOICE_ISSUE 在接入持牌分账前不可选
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
        });

        // 权益字典 B 类（p_*，P1 §3.3；Z12 用 p_pool_monthly_claims 替换 p_pool_daily_claims）
        Schema::create('pt_entitlement_keys', function (Blueprint $t) {
            $t->id();
            $t->string('key', 48)->unique();
            $t->string('name', 64);
            $t->string('type', 12);                           // BOOL / NUM / DAILY / MONTHLY / STOCK / ENUM
            $t->string('unit', 16)->nullable();
            $t->json('required_caps')->nullable();            // 满足其一即可
            $t->string('executor', 32)->nullable();
            $t->json('enum_options')->nullable();
            $t->string('default_value', 64)->nullable();
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
        });

        Schema::create('pt_role_types', function (Blueprint $t) {
            $t->id();
            $t->string('code', 32)->unique();                 // 创建后不可改
            $t->string('name', 64);
            $t->string('icon', 64)->nullable();
            $t->string('description', 1000)->nullable();
            $t->json('subject_types');                        // 入驻资质：允许的主体类型 ENTERPRISE / INDIVIDUAL_BUSINESS / NATURAL_PERSON
            $t->json('qualifications')->nullable();           // 入驻资质：各主体类型所需资质 {ENTERPRISE:['BUSINESS_LICENSE'], ...}
            $t->boolean('self_apply')->default(true);         // false = 只能平台邀请 / 指派
            $t->string('status', 12)->default('DRAFT');       // DRAFT / PUBLISHED / OFFLINE
            $t->unsignedInteger('version')->default(1);       // 当前（最新已发布或草稿）能力集版本
            $t->unsignedInteger('published_version')->default(0);
            // 默认门槛 / 流程（引用 B 包的 code；套餐上为空时用这里的）
            $t->string('default_threshold_code', 48)->nullable();
            $t->string('default_onboarding_flow_code', 48)->nullable();
            $t->string('default_renew_flow_code', 48)->nullable();
            $t->string('default_upgrade_flow_code', 48)->nullable();
            $t->string('default_exit_flow_code', 48)->nullable();
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
        });

        // 角色类型能力集（按版本）。身份锁定 role_type_version；增加能力立即对存量生效、减少能力续费时生效（P1 §6.5）
        Schema::create('pt_role_type_capabilities', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('role_type_id');
            $t->unsignedInteger('version');
            $t->string('capability_code', 48);
            $t->json('params')->nullable();
            $t->unique(['role_type_id', 'version', 'capability_code'], 'uk_pt_rtc');
        });

        Schema::create('pt_role_type_relations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('role_type_id');
            $t->unsignedBigInteger('other_role_type_id');
            $t->string('relation', 16);                       // EXCLUSIVE / REQUIRES / UPGRADE_FROM
            $t->timestamps();
            $t->unique(['role_type_id', 'other_role_type_id', 'relation'], 'uk_pt_rtr');
        });

        // 伙伴套餐（按版本一行）。Z2：价格在本服务（pt_plan_prices），建 PARTNER_FEE 订单时把金额给 billing
        Schema::create('pt_plans', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('role_type_id');
            $t->string('code', 32);
            $t->string('name', 64);
            $t->unsignedSmallInteger('tier_rank')->default(1);
            $t->unsignedInteger('version')->default(1);
            $t->boolean('is_latest')->default(true);           // 同 code 只有一行为 true；续费切到它（P1 §3.1）
            $t->boolean('visible')->default(true);
            $t->boolean('applicable')->default(true);
            $t->unsignedSmallInteger('period_months')->default(12); // 标准周期（价格表里的第一档）
            $t->unsignedSmallInteger('grace_days')->default(15);
            $t->unsignedSmallInteger('suspend_days')->default(90);
            $t->unsignedSmallInteger('deactivated_hold_days')->default(30);
            $t->string('deposit_wallet_code', 24)->default('DEPOSIT');
            $t->unsignedBigInteger('deposit_required_cents')->default(0);
            $t->unsignedBigInteger('prepay_required_cents')->default(0);
            // 门槛与流程：引用 B 包的种子 code（SW_STD_JOIN、TH_SW_STD 等），为空 = 用角色类型默认
            $t->string('threshold_code', 48)->nullable();
            // 按主体类型覆盖门槛：{"NATURAL_PERSON": null, "ENTERPRISE": "TH_CHANNEL"}；键存在且值为空 = 该主体类型不挂门槛；键不存在 = 用 threshold_code
            $t->json('threshold_by_subject')->nullable();
            $t->string('onboarding_flow_code', 48)->nullable();
            $t->string('renew_flow_code', 48)->nullable();
            $t->string('upgrade_flow_code', 48)->nullable();
            $t->string('exit_flow_code', 48)->nullable();
            $t->unsignedBigInteger('gift_bundle_id')->nullable();
            $t->string('exit_fee_refund', 12)->default('NONE'); // 自愿退出：NONE / PRORATA（Z4 默认不退）
            $t->boolean('auto_renew_default')->default(true);
            $t->string('successor_plan_code', 32)->nullable();  // 下线后续费用的继任档
            $t->string('status', 12)->default('DRAFT');          // DRAFT / PUBLISHED / OFFLINE
            $t->string('description', 1000)->nullable();
            $t->timestamps();
            $t->unique(['role_type_id', 'code', 'version'], 'uk_pt_plans');
            $t->index(['code', 'is_latest']);
        });

        Schema::create('pt_plan_prices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('plan_id');
            $t->unsignedSmallInteger('months');
            $t->unsignedBigInteger('price_cents');
            $t->unsignedBigInteger('first_price_cents')->nullable(); // 首期价，只用于首次开通
            $t->unique(['plan_id', 'months'], 'uk_pt_plan_prices');
        });

        // 套餐权益：source=BILLING（A 类，计量项 key，经 billing grants 下发）/ PARTNER（B 类 p_*，本服务计数）
        Schema::create('pt_plan_entitlements', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('plan_id');
            $t->string('key', 48);
            $t->string('source', 8);                             // BILLING / PARTNER
            $t->bigInteger('value')->default(0);                 // -1 = 不限；BOOL 用 0/1
            $t->string('value_str', 64)->nullable();             // ENUM 值
            $t->string('combine_mode', 12)->nullable();          // 仅 BILLING：ADD / MAX / MIN / OVERRIDE / OR
            $t->unique(['plan_id', 'key'], 'uk_pt_plan_ent');
        });

        Schema::create('pt_gift_bundles', function (Blueprint $t) {
            $t->id();
            $t->string('code', 32)->unique();
            $t->string('name', 64);
            $t->timestamps();
        });

        Schema::create('pt_gift_bundle_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('bundle_id');
            $t->string('item_code', 32);
            $t->string('item_type', 24);                         // METER_PACK / GIFT_CASH / TYPED_WALLET_GIFT / EDITION_MONTHS
            $t->string('meter_key', 48)->nullable();
            $t->string('edition_code', 24)->nullable();
            $t->string('wallet_code', 24)->nullable();
            $t->bigInteger('amount')->default(0);                // 计量项数量 / 分 / 月数
            $t->unsignedSmallInteger('validity_days')->nullable();
            $t->string('release_timing', 16)->default('ON_ACTIVATE'); // ON_ACTIVATE / AFTER_DAYS / ON_FIRST_RENEW
            $t->unsignedSmallInteger('release_after_days')->nullable();
            $t->string('clawback', 8)->default('UNUSED');        // UNUSED / NONE
            $t->unique(['bundle_id', 'item_code'], 'uk_pt_gbi');
        });
    }

    public function down(): void
    {
        foreach (['pt_gift_bundle_items', 'pt_gift_bundles', 'pt_plan_entitlements', 'pt_plan_prices', 'pt_plans', 'pt_role_type_relations', 'pt_role_type_capabilities', 'pt_role_types', 'pt_entitlement_keys', 'pt_capabilities'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
