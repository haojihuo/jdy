<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 官网自有域名（契约 product/51 §3）。只建新表，不改旧表。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_domains', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('site_id');
            $t->string('domain', 253);                       // 小写 punycode
            $t->string('display', 253);
            $t->string('zone', 253);                         // 可注册主域名（公共后缀 + 1）
            // 占用：TXT 通过后 claim_key = domain（全局唯一）；没验证的不占，别人照样能加、谁先证明归谁
            $t->string('claim_key', 253)->nullable()->unique();
            // 同一企业同一域名只有一条没解绑的
            $t->string('live_key', 280)->nullable()->unique();
            $t->string('status', 16)->default('pending_txt');
            $t->string('prev_status', 16)->nullable();
            $t->string('failed_step', 16)->nullable();
            $t->string('driver', 16);
            $t->string('txt_token', 64);
            $t->timestamp('txt_verified_at')->nullable();
            $t->string('icp', 40);
            $t->timestamp('icp_declared_at')->nullable();
            $t->unsignedBigInteger('icp_declared_by')->default(0);
            $t->string('icp_review', 16)->default('pending');  // pending / approved / rejected / not_required
            $t->string('icp_review_note', 300)->nullable();
            $t->unsignedBigInteger('icp_reviewed_by')->nullable();
            $t->timestamp('icp_reviewed_at')->nullable();
            $t->string('cname_target', 253)->nullable();
            $t->timestamp('cname_since')->nullable();          // 从什么时候开始等 CNAME
            $t->string('cert_status', 16)->default('none');
            $t->timestamp('cert_requested_at')->nullable();
            $t->timestamp('cert_expires_at')->nullable();
            $t->unsignedTinyInteger('cert_requests')->default(0);
            $t->timestamp('cert_renewed_at')->nullable();
            $t->unsignedSmallInteger('cert_notice')->nullable();  // 已提醒到哪一档（30 / 7）
            $t->boolean('is_primary')->default(false);
            $t->json('dns_seen')->nullable();                 // {txt:{ok,seen,at}, cname:{ok,seen,at}}
            $t->unsignedSmallInteger('dns_fail_days')->default(0);
            $t->string('error_code', 48)->nullable();
            $t->string('error_message', 500)->nullable();
            $t->boolean('error_retryable')->default(false);
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->string('suspended_by', 16)->nullable();        // platform / plan / company
            $t->string('suspend_reason', 300)->nullable();
            $t->timestamp('remove_requested_at')->nullable();
            $t->string('remove_reason', 32)->nullable();
            $t->timestamp('whitelist_submitted_at')->nullable();
            $t->string('whitelist_status', 32)->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->timestamp('activated_at')->nullable();
            $t->timestamp('next_run_at')->nullable();
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
            $t->index(['status', 'next_run_at']);
            $t->index(['company_id', 'status']);
            $t->index(['site_id', 'status']);
            $t->index('domain');
        });

        Schema::create('site_domain_events', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('domain_id')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('domain', 253)->nullable();
            $t->string('action', 40);
            $t->string('from_status', 16)->nullable();
            $t->string('to_status', 16)->nullable();
            $t->string('actor_type', 16)->default('system');
            $t->unsignedBigInteger('actor_user_id')->nullable();
            $t->string('error_code', 48)->nullable();
            $t->string('message', 500)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['domain_id', 'id']);
            $t->index(['company_id', 'id']);
        });

        Schema::create('site_cdn_settings', function (Blueprint $t): void {
            $t->unsignedTinyInteger('id')->primary();          // 只有 1
            $t->boolean('enabled')->default(false);
            $t->string('driver', 16)->default('fake');
            $t->text('access_key_id_enc')->nullable();
            $t->text('access_key_secret_enc')->nullable();
            $t->date('key_expires_on')->nullable();
            $t->json('data')->nullable();                      // 其余设置
            $t->json('runtime')->nullable();                   // 系统自己记的：出口 IP、校验方式、提醒档位
            $t->unsignedInteger('revision')->default(1);
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });

        Schema::create('site_cdn_resources', function (Blueprint $t): void {
            $t->id();
            $t->string('driver', 16);
            $t->string('kind', 16);                            // server / domain / certificate / header
            $t->string('scope', 40);                           // shared / company:<id> / livecheck
            $t->string('name', 253);
            $t->string('remote_id', 100)->nullable();
            $t->string('server_remote_id', 100)->nullable();
            $t->unsignedBigInteger('domain_id')->nullable();
            $t->string('cname', 253)->nullable();
            $t->string('status', 16)->default('creating');     // creating（先登记再提交）/ ready
            $t->text('secret_enc')->nullable();
            $t->text('secret_prev_enc')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->json('meta')->nullable();
            $t->timestamps();
            $t->unique(['driver', 'kind', 'name'], 'site_cdn_res_name_uq');
            $t->index(['driver', 'kind', 'remote_id'], 'site_cdn_res_remote_ix');
            $t->index('domain_id');
        });

        Schema::create('site_cdn_traffic', function (Blueprint $t): void {
            $t->id();
            $t->date('day');
            $t->string('domain', 253);
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('bytes')->default(0);
            $t->unsignedBigInteger('requests')->default(0);
            $t->timestamps();
            $t->unique(['day', 'domain']);
        });

        // 主域名变了要重渲染的站点（canonical、站点地图）；做完删掉
        Schema::create('site_domain_rerenders', function (Blueprint $t): void {
            $t->unsignedBigInteger('site_id')->primary();
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('run_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['site_domain_rerenders', 'site_cdn_traffic', 'site_cdn_resources', 'site_cdn_settings', 'site_domain_events', 'site_domains'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
