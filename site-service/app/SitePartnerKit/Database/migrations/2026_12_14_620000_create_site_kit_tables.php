<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Q2 服务商素材工具（契约 product/29 Q2；格式 product/site-handoff/Q2-包格式.md）。
 * 时间戳段 2026_12_14_6xxxxx（S1-接口 §6 没有给 Q 包分段，Q2 自取，表名前缀 site_kit_*，不碰 S1–S5 的表）。
 * 由 SitePartnerKitServiceProvider::loadMigrationsFrom 加载（不放 database/migrations，白名单）。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 服务商在工作台里的草稿（一包 = 一个主题或一个区块；文件表存 JSON：文本原样、图片 base64: 前缀）
        Schema::create('site_kit_packages', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('partner_id');
            $t->unsignedBigInteger('company_id');
            $t->string('kind', 16);                       // section / theme
            $t->string('key', 32);
            $t->string('name', 64);
            $t->longText('files');
            $t->unsignedInteger('revision')->default(1);   // 乐观锁
            $t->string('status', 16)->default('draft');    // 最近一个版本的状态摘要：draft submitted review listed rejected offline
            $t->unsignedBigInteger('latest_version_id')->nullable();
            $t->json('last_check')->nullable();             // 最近一次校验结果摘要 {ok, errors, warnings, at}
            $t->unsignedBigInteger('created_by')->default(0);
            $t->unsignedBigInteger('updated_by')->default(0);
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['partner_id', 'kind', 'key'], 'site_kit_pkg_partner_key');
            $t->index('company_id');
        });

        // 提交过的版本（冻结：zip 存 storage，库里只放元数据）
        Schema::create('site_kit_versions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('package_id');
            $t->unsignedBigInteger('partner_id');
            $t->unsignedBigInteger('company_id');
            $t->string('kind', 16);
            $t->string('key', 32);
            $t->unsignedInteger('seq');                    // 包内序号 1,2,3…（决定 installed_key）
            $t->string('version', 20);                     // x.y.z
            $t->string('installed_key', 64)->unique();     // pk<partner>_<key>_<seq> / pk<partner>-<key>-<seq>
            $t->char('sha256', 64);
            $t->unsignedInteger('bytes');
            $t->json('manifest');
            $t->json('meta');
            $t->string('status', 16)->default('submitted'); // submitted review listed rejected offline withdrawn
            $t->string('reason', 500)->nullable();
            $t->string('note', 500)->nullable();
            $t->string('price_mode', 8)->nullable();
            $t->unsignedBigInteger('market_product_id')->nullable();
            $t->unsignedBigInteger('market_version_id')->nullable();
            $t->json('market')->nullable();   // Q1 提交回包 / kit-status 快照：{status, product_code, review_id, blocked, checked_at}
            $t->unsignedBigInteger('submitted_by')->default(0);
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamp('installed_at')->nullable();
            $t->timestamps();
            $t->unique(['package_id', 'seq']);
            $t->unique(['package_id', 'version']);
            $t->index(['partner_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_kit_versions');
        Schema::dropIfExists('site_kit_packages');
    }
};
