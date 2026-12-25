<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 高德地图配置（overlay 新增文件）：全平台一行，网关主库。安全密钥用 APP_KEY 加密，不存原文。 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('jdy2_amap_settings')) {
            return;
        }
        Schema::create('jdy2_amap_settings', function (Blueprint $t) {
            $t->unsignedTinyInteger('id')->primary();
            $t->string('web_key', 64)->nullable()->comment('高德 Web端(JS API) Key，网页里本来就看得到');
            $t->text('security_code')->nullable()->comment('安全密钥，加密后的内容');
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jdy2_amap_settings');
    }
};
