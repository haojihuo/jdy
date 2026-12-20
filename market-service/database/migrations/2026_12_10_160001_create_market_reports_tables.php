<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** MA · Reports（mkr_）：漏斗埋点与日汇总（M1 §7 市场报表） */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mkr_funnel_events', function (Blueprint $t) {
            $t->id();
            $t->string('stage', 16);                              // EXPOSE / DETAIL / ORDER / PAY / INSTALLED / ACTIVE7
            $t->unsignedBigInteger('company_id')->default(0);
            $t->unsignedBigInteger('product_id')->default(0)->index();
            $t->string('day', 10)->index();
            $t->string('dedupe_key', 128)->nullable()->unique();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('mkr_daily_stats', function (Blueprint $t) {
            $t->id();
            $t->string('day', 10);
            $t->string('metric', 48);
            $t->string('dim', 64)->default('');
            $t->bigInteger('value')->default(0);
            $t->timestamps();
            $t->unique(['day', 'metric', 'dim']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mkr_daily_stats');
        Schema::dropIfExists('mkr_funnel_events');
    }
};
