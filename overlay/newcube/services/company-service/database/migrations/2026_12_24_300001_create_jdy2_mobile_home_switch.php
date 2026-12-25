<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** jdy2 overlay 新增文件：手机端产品首页的开关（契约 product/79 第 1 节）。只加不改，可重复执行。 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('jdy2_mobile_home_switch')) {
            return;
        }
        Schema::create('jdy2_mobile_home_switch', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id')->comment('0 = 总开关');
            $table->unsignedBigInteger('system_app_id')->default(0)->comment('0 = 整家企业');
            $table->boolean('enabled')->default(false);
            $table->timestamps();
            $table->unique(['company_id', 'system_app_id'], 'uk_jdy2_mobile_home_switch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jdy2_mobile_home_switch');
    }
};
