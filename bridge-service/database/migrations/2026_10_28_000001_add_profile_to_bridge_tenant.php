<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 契约 v1.1：TENANT_PROFILE 事件（机构资料 / 认证状态）与 4b 机构自助开通（match / bind / provision）。
 * 机构资料只存档 + 同步企业名；认证证照字段不写进上游（上游认证走申请审核流程），只在这里留档供排障 / 展示。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bridge_tenant', function (Blueprint $table): void {
            $table->string('partner_name', 128)->nullable()->after('yh_partner_id')->comment('普惠智巡机构名（TENANT_PROFILE / bind / provision 带来）');
            $table->string('certification_status', 16)->nullable()->after('partner_name')->comment('UNSUBMITTED | PENDING | APPROVED | REJECTED');
            $table->string('credit_code', 32)->nullable()->after('certification_status')->comment('已认证的统一社会信用代码（未认证为空）');
            $table->json('profile_json')->nullable()->after('credit_code')->comment('最近一次 TENANT_PROFILE 原文');
            $table->timestamp('profile_updated_at')->nullable()->after('profile_json');
            $table->string('linked_by', 16)->nullable()->after('profile_updated_at')->comment('绑定来源：auto | match | bind | provision | admin | event');
            $table->string('linked_by_phone', 20)->nullable()->after('linked_by')->comment('bind / provision 时的操作者手机号（审计）');
        });
    }

    public function down(): void
    {
        Schema::table('bridge_tenant', function (Blueprint $table): void {
            $table->dropColumn(['partner_name', 'certification_status', 'credit_code', 'profile_json', 'profile_updated_at', 'linked_by', 'linked_by_phone']);
        });
    }
};
