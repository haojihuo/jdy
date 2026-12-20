<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 企业级的生成上下文开关（契约 17 · A4「企业可关闭联网」，AG1）。一家企业一行；没有行 = 默认（联网开）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_context_settings', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->primary();
            $table->boolean('web_search_enabled')->default(true);
            $table->boolean('attachments_enabled')->default(true);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_context_settings');
    }
};
