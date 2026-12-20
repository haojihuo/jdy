<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Q1 · 官网素材商品（契约 29 J1–J4）：每个 site_theme / site_section 版本一行包元数据。
 * 包本体按 sha 存在盘上（PackageStore），这里记位置、manifest 摘要（适配主题、区块类型、变体、截图）、自动检查结果与预览缓存。
 * 版本状态仍以 mkt_product_versions.review_status 为准（只由 ProductStateMachine 改）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mks_site_packages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('version_id')->unique();
            $t->unsignedBigInteger('owner_partner_id')->default(0)->index();
            $t->string('kind', 8);                                // theme / section
            $t->string('item_key', 40);                           // manifest.key
            $t->string('site_key', 64)->index();                  // site-service 里用的键（服务商加 p<id> 前缀，见 SiteTypes::siteKey）
            $t->string('section_type', 40)->nullable();
            $t->text('variants')->nullable();                     // JSON
            $t->text('themes')->nullable();                       // JSON：适配的主题键，["*"] = 全部
            $t->text('screenshots')->nullable();                  // JSON：包内路径
            $t->string('builtin', 1)->default('0');               // 1 = 平台内置（S2 Blade，没有包文件）
            $t->string('disk', 32)->nullable();
            $t->string('path', 255)->nullable();
            $t->string('sha256', 64)->nullable()->index();
            $t->unsignedInteger('bytes')->default(0);
            $t->longText('manifest')->nullable();
            $t->string('check_status', 12)->default('PASSED');   // PASSED / FAILED / STUB（Q2 未上线，只过了本地规则）
            $t->longText('check_report')->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mks_site_packages');
    }
};
