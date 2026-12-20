<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MS2 · MarketFulfil：市场服务行 ↔ 合作关系（P8）、↔ 委托单（P9，market_order_line_id 记在这里，不改 W4 的表）、试装沙箱企业。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pmf_cooperation_links', function (Blueprint $t) {
            $t->id();
            $t->string('ref', 64)->unique();                          // market 工单号（幂等）
            $t->unsignedBigInteger('cooperation_id')->index();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('subject_id');
            $t->string('order_no', 32);
            $t->unsignedInteger('line_no');
            $t->boolean('created_new')->default(false);
            $t->timestamps();
        });
        Schema::create('pmf_delegation_links', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('market_order_line_id')->unique();
            $t->string('work_order_no', 32)->index();
            $t->string('order_no', 32);
            $t->unsignedInteger('line_no');
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('delegation_id')->nullable()->unique();
            $t->string('delegation_no', 32)->nullable();
            $t->string('state', 16);                                  // DRAFT（已建草稿）/ MANUAL（范围要客户自己勾，等客户新建委托后自动关联）
            $t->timestamps();
            $t->index(['company_id', 'subject_id', 'state']);
        });
        Schema::create('pmf_trial_sandboxes', function (Blueprint $t) {
            $t->id();
            $t->string('trial_no', 32)->unique();
            $t->unsignedBigInteger('origin_company_id');
            $t->unsignedBigInteger('product_id')->nullable();
            $t->unsignedBigInteger('sandbox_company_id')->nullable();
            $t->string('state', 16);                                  // CREATING / READY / FAILED / DESTROYED
            $t->string('error', 500)->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('destroyed_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['pmf_trial_sandboxes', 'pmf_delegation_links', 'pmf_cooperation_links'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
