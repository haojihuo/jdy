<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 契约 v1.2 §4.5 / 方案 v1.3 §5.5 D：TENANT_PLAN 事件 —— 已绑定租户的套餐由普惠智巡统一售卖并推送，津点云只执行。
 * 每个租户一行最新快照（按 snapshotAt 丢旧）；locked 由 status / lowcodeEnabled 推出，网关据此把企业置为只读、SSO 拒绝进入。
 * seats = 成员席位上限，MEMBER / RECONCILE 新增成员时校验（null = 不限，用津点云自己的套餐档兜底）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bridge_tenant_plan', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id')->unique();
            $table->string('yh_tenant', 64)->index()->comment('机构编号 partner_no（与 bridge_tenant.yh_tenant 同）');
            $table->string('partner_no', 64)->nullable();
            $table->string('plan_code', 64)->nullable()->comment('普惠智巡主套餐编码；无套餐为 null');
            $table->string('plan_name', 128)->nullable();
            $table->unsignedSmallInteger('tier_level')->default(0)->comment('档位，越大越高；无套餐 0');
            $table->string('status', 16)->default('NONE')->comment('ACTIVE | EXPIRED | NONE');
            $table->timestamp('start_at')->nullable();
            $table->timestamp('end_at')->nullable()->comment('null = 永不过期');
            $table->unsignedInteger('seats')->nullable()->comment('成员席位上限 = 额度 EXT_LOWCODE_SEATS；null = 未配置，用津点云默认档');
            $table->json('quotas_json')->nullable()->comment('全部额度 编码 → 数量');
            $table->boolean('lowcode_enabled')->default(true)->comment('是否持有「AI 业务系统搭建」能力');
            $table->unsignedBigInteger('entitlement_version')->nullable();
            $table->string('partner_status', 16)->nullable();
            $table->timestamp('snapshot_at')->nullable()->comment('快照时间；比它早的事件直接丢弃');
            $table->boolean('locked')->default(false)->comment('status ≠ ACTIVE 或 lowcode_enabled = 0 → 只读锁定');
            $table->string('lock_reason', 32)->nullable()->comment('PLAN_EXPIRED | PLAN_NONE | LOWCODE_DISABLED | PLAN_<status>');
            $table->json('plan_json')->nullable()->comment('最近一次 TENANT_PLAN 原文');
            $table->string('event_id', 96)->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bridge_tenant_plan');
    }
};
