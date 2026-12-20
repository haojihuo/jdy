<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 企业官网核心表（S1；契约 product/28 S1 行 + H4 + H10，约定 S1-接口 §6）。
 * S2–S5 不改这些表；要加列在自己的时间戳段里 Schema::table。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sites', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id')->unique();           // H4 一家一个
            $t->string('slug', 32)->unique();
            $t->string('public_key', 24)->unique();
            $t->string('theme', 64);
            $t->json('settings');
            $t->unsignedInteger('revision')->default(1);
            $t->string('status', 16)->default('draft');               // draft / published / unpublished
            $t->boolean('offline')->default(false);                   // 平台下线
            $t->string('offline_reason', 500)->nullable();
            $t->timestamp('offline_at')->nullable();
            $t->unsignedBigInteger('offline_by')->nullable();
            $t->boolean('maintenance')->default(false);               // 企业停用 / 欠费
            $t->string('maintenance_reason', 64)->nullable();
            $t->timestamp('maintenance_at')->nullable();
            $t->string('review_status', 16)->default('none');         // none / pending / rejected（S5）
            $t->string('review_reason', 1000)->nullable();
            $t->unsignedBigInteger('published_version_id')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->unsignedBigInteger('owner_user_id')->default(0);
            $t->string('built_by', 48)->default('self');              // H10：self / platform / partner:<id>
            $t->string('theme_source', 48)->default('platform');      // H10：platform / partner:<id> / custom
            $t->unsignedBigInteger('created_by')->default(0);
            $t->unsignedBigInteger('updated_by')->default(0);
            $t->timestamps();
            $t->index(['status', 'offline', 'maintenance']);
        });

        Schema::create('site_slug_history', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->index();
            $t->string('slug', 32)->unique();
            $t->timestamp('redirect_until');
            $t->timestamps();
        });

        Schema::create('site_pages', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('key', 32);
            $t->string('path', 48);
            $t->string('title', 60);
            $t->unsignedInteger('sort')->default(0);
            $t->boolean('visible')->default(true);
            $t->json('seo')->nullable();
            $t->json('sections');
            $t->timestamps();
            $t->unique(['site_id', 'key']);
            $t->unique(['site_id', 'path']);
        });

        Schema::create('site_versions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedInteger('version');
            $t->string('status', 20)->default('building');
            $t->longText('config');
            $t->string('note', 200)->nullable();
            $t->string('actor_type', 16)->default('tenant');
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamp('published_at')->nullable();
            $t->unsignedInteger('file_count')->default(0);
            $t->unsignedBigInteger('bytes')->default(0);
            $t->string('error', 500)->nullable();
            $t->timestamps();
            $t->unique(['site_id', 'version']);
            $t->index(['site_id', 'status']);
        });

        Schema::create('site_assets', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->index();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('kind', 16);
            $t->string('name', 200);
            $t->string('mime', 100);
            $t->unsignedBigInteger('bytes');
            $t->char('sha256', 64);
            $t->string('path', 255);
            $t->unsignedInteger('width')->nullable();
            $t->unsignedInteger('height')->nullable();
            $t->json('variants')->nullable();
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('site_leads_log', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('company_id');
            $t->string('status', 16);                                  // ok / pending / failed / spam / limited
            $t->string('reason', 200)->nullable();
            $t->char('ip_hash', 64)->nullable();
            $t->char('content_hash', 64)->nullable();
            $t->text('payload_enc')->nullable();                       // 只有 pending 时有（加密），写成功即清空
            $t->unsignedInteger('attempts')->default(0);
            $t->string('form_instance_id', 64)->nullable();
            $t->timestamps();
            $t->index(['site_id', 'created_at']);
            $t->index(['status', 'updated_at']);
        });

        Schema::create('site_visits', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->date('day');
            $t->string('page_key', 32);
            $t->unsignedInteger('pv')->default(0);
            $t->unsignedInteger('uv')->default(0);
            $t->timestamps();
            $t->unique(['site_id', 'day', 'page_key']);
        });

        Schema::create('site_source_state', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('page_key', 32);
            $t->string('section_id', 24);
            $t->char('hash', 64)->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->timestamp('changed_at')->nullable();
            $t->string('error', 200)->nullable();
            $t->timestamps();
            $t->unique(['site_id', 'page_key', 'section_id']);
        });

        Schema::create('billing_pending_commits', function (Blueprint $t): void {
            $t->id();
            $t->string('idempotency_key', 191)->unique();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id')->default(0);
            $t->string('meter', 64);
            $t->json('payload');
            $t->unsignedInteger('attempts')->default(0);
            $t->string('last_error', 255)->nullable();
            $t->timestamp('next_attempt_at')->nullable()->index();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['billing_pending_commits', 'site_source_state', 'site_visits', 'site_leads_log', 'site_assets', 'site_versions', 'site_pages', 'site_slug_history', 'sites'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
