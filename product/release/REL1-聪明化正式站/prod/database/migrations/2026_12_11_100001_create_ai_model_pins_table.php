<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 模型主备的手动切换（契约 17 · A1，AG1）。一个用途一行；endpoint 为空 = 自动（按配置顺序 + 熔断）。
 * 只有平台企业超管能改（Domain\Context\Http\ModelsController）。熔断计数在缓存里，不落表。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_model_pins', function (Blueprint $table) {
            $table->string('purpose', 16)->primary();
            $table->string('endpoint', 120)->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_model_pins');
    }
};
