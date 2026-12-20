<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PV · 服务商推广视频（契约 product/19；方案 product/18 §3 的 pv_* 表）。
 *   pv_templates         平台模板（帧印模板 + 变量映射 + 上下架）
 *   pv_asset_cache       文件哈希 → 帧印素材 id（Logo 上传缓存）
 *   pv_renders           服务商成片（同一服务商同一输入一行；过期重生成复用本行）
 *   pv_partner_settings  服务商推广设置（对外电话、联系人、服务地区）
 *   pv_daily_usage       每日实际渲染计数（限额；复用不计）
 *   pv_webhook_events    帧印回调去重（X-Zhenyin-Delivery）
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pv_templates', function (Blueprint $t) {
            $t->id();
            $t->string('zy_template_id', 64)->unique();
            $t->string('title', 80);
            $t->string('category', 32)->default('general');
            $t->string('aspect', 8);                                  // 9:16 / 16:9 / 1:1
            $t->decimal('duration', 8, 2)->nullable();                // 底片时长（秒）
            $t->string('base_asset_id', 64)->nullable();              // 底片：帧印视频素材
            $t->string('base_video_url', 1024)->nullable();           // 或：底片公网地址（二选一）
            $t->string('cover_key', 255)->nullable();                 // 封面（预览成片存储键，或上传的图片）
            $t->json('roles_json')->nullable();                       // 适用角色（pt_role_types.code）；空 = 全部
            $t->unsignedInteger('synced_version')->nullable();        // 最近一次同步的帧印版本
            $t->json('var_schema_json')->nullable();                  // 该版本的变量清单（帧印 variables）
            $t->json('var_map_json')->nullable();                     // {key: {source, value?}}
            $t->string('status', 12)->default('DRAFT');               // DRAFT / PREVIEWED / LISTED / UNLISTED
            $t->unsignedInteger('listed_version')->nullable();        // 上架锁定的版本
            $t->json('listed_map_json')->nullable();                  // 上架时锁定的映射（之后改映射不影响线上）
            $t->json('listed_schema_json')->nullable();               // 上架时锁定的变量清单（之后同步新版本不影响线上）
            $t->string('preview_render_id', 64)->nullable();
            $t->unsignedInteger('preview_version')->nullable();
            $t->string('preview_status', 12)->nullable();             // queued / running / succeeded / failed
            $t->string('preview_key', 255)->nullable();               // 预览成片存储键
            $t->string('preview_error', 255)->nullable();
            $t->string('preview_hash', 64)->nullable();               // 预览时的 版本 + 映射 指纹（改了映射要重新预览）
            $t->boolean('precompute')->default(false);                // 上架时选了「为全部服务商夜间预生成」
            $t->timestamp('precompute_done_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('listed_by')->nullable();
            $t->timestamp('listed_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'category']);
        });

        Schema::create('pv_asset_cache', function (Blueprint $t) {
            $t->id();
            $t->string('sha256', 64)->unique();
            $t->string('zy_asset_id', 64);
            $t->string('mime', 64)->nullable();
            $t->unsignedBigInteger('size_bytes')->default(0);
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
        });

        Schema::create('pv_renders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('template_id');                    // pv_templates.id
            $t->unsignedInteger('template_version');
            $t->string('input_hash', 64);                             // 模板版本 + 变量值（不含短号）
            $t->string('s', 6)->unique();                             // 素材短号，写进二维码链接
            $t->json('variables_json')->nullable();                   // 实际提交给帧印的变量（含 promo_url）
            $t->unsignedBigInteger('profile_version_id')->nullable(); // 当时的已审核资料版本
            $t->string('zy_render_id', 64)->nullable()->index();
            $t->string('idempotency_key', 128)->nullable();
            $t->unsignedInteger('attempt')->default(1);
            $t->string('status', 12);                                 // queued / rendering / fetching / ready / failed / expired
            $t->decimal('progress', 5, 3)->default(0);
            $t->string('error_code', 64)->nullable();
            $t->string('error_message', 255)->nullable();
            $t->string('storage_key', 255)->nullable();
            $t->unsignedBigInteger('size_bytes')->nullable();
            $t->decimal('duration', 8, 2)->nullable();
            $t->string('source', 8)->default('manual');               // manual / batch
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('last_polled_at')->nullable();
            $t->timestamps();
            $t->unique(['subject_id', 'template_id', 'template_version', 'input_hash'], 'pv_renders_input_unique');
            $t->index(['subject_id', 'created_at']);
            $t->index(['status', 'updated_at']);
        });

        Schema::create('pv_partner_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id')->unique();
            $t->string('phone', 20)->nullable();
            $t->string('contact', 20)->nullable();
            $t->string('city', 20)->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });

        Schema::create('pv_daily_usage', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id');
            $t->date('day');
            $t->unsignedInteger('renders')->default(0);
            $t->timestamps();
            $t->unique(['subject_id', 'day']);
        });

        Schema::create('pv_webhook_events', function (Blueprint $t) {
            $t->id();
            $t->string('delivery_id', 64)->unique();
            $t->string('zy_render_id', 64)->nullable();
            $t->string('event', 32)->nullable();
            $t->timestamp('received_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['pv_webhook_events', 'pv_daily_usage', 'pv_partner_settings', 'pv_renders', 'pv_asset_cache', 'pv_templates'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
