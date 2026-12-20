<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MB · MarketListing（应用市场上架侧，契约 §5.1 P1–P5）。
 *   pml_category_whitelists    伙伴主营类目白名单：平台在 market 后台维护；为空 = 不限（白名单邀请本身已是门槛）
 *   pml_subject_states         按主体汇总的「市场状态」上次发给 market 的值；只有变化才发，version 做 CAS 防并发重复发
 *   pml_work_consent_requests  作品上架前向原委托客户要同意的请求；同一作品同一包哈希只要一次（换包要重新同意）
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pml_category_whitelists', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('category_id');
            $t->string('status', 12)->default('ACTIVE');
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['subject_id', 'category_id'], 'uk_pml_cat');
        });
        Schema::create('pml_subject_states', function (Blueprint $t) {
            $t->unsignedBigInteger('subject_id')->primary();
            $t->string('state', 12);
            $t->unsignedInteger('version')->default(0);
            $t->timestamps();
        });
        Schema::create('pml_work_consent_requests', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('work_id');
            $t->char('package_hash', 64);
            $t->unsignedBigInteger('customer_company_id')->index();
            $t->string('status', 16)->default('PENDING'); // PENDING / AGREED / REJECTED / SUPERSEDED
            $t->timestamp('requested_at')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->unique(['work_id', 'package_hash'], 'uk_pml_consent_req');
        });
    }

    public function down(): void
    {
        foreach (['pml_work_consent_requests', 'pml_subject_states', 'pml_category_whitelists'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
