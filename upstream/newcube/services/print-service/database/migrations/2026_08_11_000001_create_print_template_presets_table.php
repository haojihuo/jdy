<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 平台共享预置打印模板；不按企业或应用隔离。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_template_presets', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64)->unique()->comment('稳定模板编码');
            $table->string('name', 128)->comment('模板名称');
            $table->string('category', 32)->default('general')->index()->comment('模板分类');
            $table->string('description', 512)->nullable()->comment('模板说明');
            $table->string('cover_color', 16)->default('#2563eb')->comment('封面颜色');
            $table->json('data')->comment('完整模板 JSON');
            $table->boolean('is_active')->default(true)->index()->comment('是否启用');
            $table->unsignedInteger('sort_order')->default(0)->index()->comment('展示排序');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_template_presets');
    }
};
