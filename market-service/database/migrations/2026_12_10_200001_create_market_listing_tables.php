<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MB · Listing（M2 §1.1、§2.4–2.5，M3 §3.4 G8）。
 *   mkl_seller_whitelist   K1 邀请制白名单（MS2 自助入驻审核通过后经 SellerWhitelist::add 写入）
 *   mkl_builds             打包请求（installer package_export）；一次打包产出一个版本包
 *   mkl_reviews            版本审核单：机审 → 试装 → 升级演练（版本 ≥ 2）→ G8 查重 → 人审 → 签名；open_key 保证同一商品同时只有一张进行中的审核单
 *   mkl_review_logs        审核单每一步留痕（人审页的「阶段报告」）
 *   mkl_fingerprints       每个过审版本的结构指纹（MinHash 签名 + shingle 明细，人审页展示重合字段）
 *   mkl_fingerprint_bands  LSH 桶索引：按桶找候选，不用两两比对全部商品
 *   mkl_quota_holds        商品占用的上架配额（提审时占，驳回且从未上架 / 下架满 30 天 / 归档时还）
 *   mkl_cases              平台处置记录：抄袭裁定、恶意差价 / 虚标原价、强制安全更新
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mkl_seller_whitelist', function (Blueprint $t) {
            $t->unsignedBigInteger('subject_id')->primary();
            $t->string('source', 16)->default('INVITE');     // INVITE / SELF_APPLY / ADMIN
            $t->string('status', 12)->default('ACTIVE');     // ACTIVE / REMOVED
            $t->unsignedBigInteger('operator_id')->default(0);
            $t->string('note', 255)->nullable();
            $t->timestamps();
        });
        Schema::create('mkl_builds', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('version_id')->nullable()->index();
            $t->unsignedBigInteger('owner_partner_id')->default(0);
            $t->unsignedBigInteger('company_id');
            $t->string('source_type', 24);
            $t->string('source_ref', 128)->nullable();
            $t->string('task_id', 64)->nullable()->index();
            $t->string('status', 12)->default('REQUESTED');  // REQUESTED / RUNNING / DONE / BLOCKED（G1–G4 没过）/ FAILED
            $t->string('package_sha256', 64)->nullable()->index(); // 未签名包（签名后版本上换成签名包的 sha，MI §3③）
            $t->string('signed_sha256', 64)->nullable();
            $t->string('content_hash', 64)->nullable();          // 内容哈希：签名不改变它，小 / 大版本判「包没变」用它而不是 sha
            $t->string('installer_build_id', 32)->nullable();    // installer pkg_builds.id（verify 带上，明细 builds/{id}/report）
            $t->longText('fingerprint')->nullable();             // build.done 带回的 G8 指纹
            $t->longText('report')->nullable();
            $t->string('error', 500)->nullable();
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
        });
        Schema::create('mkl_reviews', function (Blueprint $t) {
            $t->id();
            $t->string('review_no', 32)->unique();
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('version_id')->nullable()->index();
            $t->unsignedBigInteger('owner_partner_id')->default(0)->index();
            $t->unsignedBigInteger('owner_company_id')->default(0);
            $t->string('kind', 12)->default('PACKAGE');      // PACKAGE（有包）/ LISTING（组合、服务：只审资料与定价）
            $t->string('level', 12)->default('MAJOR');       // MATERIAL / MINOR / MAJOR
            $t->decimal('diff_score', 6, 4)->nullable();
            $t->string('stage', 20);                         // MACHINE_REVIEW / SMOKE_INSTALL / UPGRADE_DRILL / MANUAL_REVIEW / SIGNING / DONE
            $t->string('status', 16)->index();               // RUNNING / MANUAL / SIGNING / RELEASED / APPROVED / REJECTED / WITHDRAWN / SIGN_FAILED
            $t->string('verify_task_id', 64)->nullable()->index();
            $t->string('smoke_task_id', 64)->nullable()->index();
            $t->string('drill_task_id', 64)->nullable()->index();
            $t->string('sign_task_id', 64)->nullable()->index();
            $t->longText('reports')->nullable();
            $t->decimal('similarity', 5, 4)->nullable();
            $t->unsignedBigInteger('similar_product_id')->nullable();
            $t->text('flags')->nullable();
            $t->string('reason_code', 48)->nullable();
            $t->string('reason', 500)->nullable();
            $t->text('locate')->nullable();
            $t->unsignedBigInteger('submitted_by')->default(0);
            $t->unsignedBigInteger('reviewer_id')->nullable();
            $t->timestamp('sla_due_at')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->unsignedTinyInteger('open_key')->nullable();
            $t->timestamps();
            $t->unique(['product_id', 'open_key']);
        });
        Schema::create('mkl_review_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('review_id')->index();
            $t->string('stage', 20);
            $t->string('event', 32);
            $t->text('data')->nullable();
            $t->unsignedBigInteger('operator_id')->default(0);
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('mkl_fingerprints', function (Blueprint $t) {
            $t->unsignedBigInteger('version_id')->primary();
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('owner_partner_id')->default(0);
            $t->string('algo', 32);
            $t->unsignedInteger('size')->default(0);
            $t->longText('sig');
            $t->longText('shingles')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('mkl_fingerprint_bands', function (Blueprint $t) {
            $t->id();
            $t->string('band', 24)->index();
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('version_id')->index();
        });
        Schema::create('mkl_quota_holds', function (Blueprint $t) {
            $t->unsignedBigInteger('product_id')->primary();
            $t->unsignedBigInteger('subject_id')->index();
            $t->string('quota_key', 32);
            $t->string('idem_key', 128);
            $t->string('status', 12)->default('HELD');       // HELD / RELEASED
            $t->timestamp('held_at')->nullable();
            $t->timestamp('released_at')->nullable();
            $t->timestamps();
        });
        Schema::create('mkl_cases', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 20)->index();                 // PLAGIARISM / PRICE_VIOLATION / SECURITY_UPDATE
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('version_id')->nullable();
            $t->unsignedBigInteger('owner_partner_id')->default(0)->index();
            $t->unsignedBigInteger('related_product_id')->nullable();
            $t->string('level', 12)->nullable();             // GENERAL / SEVERE / CRITICAL
            $t->string('status', 12)->default('CONFIRMED');
            $t->string('note', 500)->nullable();
            $t->unsignedBigInteger('dual_review_id')->nullable();
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['mkl_cases', 'mkl_quota_holds', 'mkl_fingerprint_bands', 'mkl_fingerprints', 'mkl_review_logs', 'mkl_reviews', 'mkl_builds', 'mkl_seller_whitelist'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
