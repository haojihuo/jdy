<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** MS2 · Quote：需求单（买家）→ 报价（商品主人：伙伴 / 平台）→ 买家接受即生成一次性专属 SKU（Catalog::createPrivateSku），走正常下单 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mkq_requests', function (Blueprint $t) {
            $t->id();
            $t->string('request_no', 32)->unique();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('owner_partner_id')->index();          // 0 = 平台自营（平台端报价）
            $t->unsignedInteger('qty')->default(1);
            $t->unsignedBigInteger('budget_cents')->nullable();
            $t->text('requirement');
            $t->string('contact', 128)->nullable();
            $t->string('status', 16)->index();                            // OPEN / QUOTED / ACCEPTED / CLOSED / EXPIRED
            $t->timestamp('expires_at')->index();
            $t->timestamps();
        });
        Schema::create('mkq_quotes', function (Blueprint $t) {
            $t->id();
            $t->string('quote_no', 32)->unique();
            $t->unsignedBigInteger('request_id')->index();
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('base_sku_id')->nullable();
            $t->unsignedBigInteger('price_cents');
            $t->unsignedInteger('qty')->default(1);
            $t->text('spec')->nullable();                                 // {name, period_months?, seats?, milestones?}
            $t->text('note')->nullable();
            $t->timestamp('valid_until')->index();
            $t->string('status', 16)->index();                            // SENT / ACCEPTED / DECLINED / WITHDRAWN / EXPIRED
            $t->unsignedBigInteger('private_sku_id')->nullable();
            $t->unsignedBigInteger('created_by');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mkq_quotes');
        Schema::dropIfExists('mkq_requests');
    }
};
