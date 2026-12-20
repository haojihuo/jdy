<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * custops-service 第一波表（契约 product/22 W2 C1；口径见 admin-handoff/C0 §4.4）。
 *   cs_customer_snapshot  每家企业 1 行的宽表（列表筛选 / 排序只查它）
 *   cs_metric_daily       企业 × 指标 × 日（趋势）
 *   cs_tags / cs_customer_tags  手工标签
 *   cs_snapshot_runs      每次快照任务的结果
 *   cs_source_health      各数据源熔断状态
 *   cs_audit_outbox       审计 outbox（投给 log-service；「日志」页签也读它）
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cs_customer_snapshot', function (Blueprint $t): void {
            $t->unsignedBigInteger('company_id')->primary();
            $t->string('name', 200)->default('');
            $t->string('code', 64)->nullable();
            $t->string('company_status', 16)->default('active');
            $t->timestamp('registered_at')->nullable();
            $t->string('cert_status', 16)->default('none');
            $t->string('industry', 64)->nullable();
            $t->string('region', 64)->nullable();
            $t->string('edition_code', 32)->nullable();
            $t->string('edition_name', 64)->nullable();
            $t->string('cycle', 16)->nullable();
            $t->string('sub_status', 16)->default('none');
            $t->boolean('is_trial')->default(false);
            $t->boolean('is_paid')->default(false);
            $t->timestamp('expires_at')->nullable();
            $t->bigInteger('wallet_balance_cents')->nullable();
            $t->bigInteger('overage_pending_cents')->nullable();
            $t->unsignedInteger('members_total')->nullable();
            $t->unsignedInteger('members_active_30d')->nullable();
            $t->unsignedSmallInteger('active_days_30d')->nullable();
            $t->timestamp('last_active_at')->nullable();
            $t->unsignedInteger('systems')->nullable();
            $t->unsignedInteger('forms_total')->nullable();
            $t->unsignedBigInteger('records_total')->nullable();
            $t->unsignedBigInteger('records_30d')->nullable();
            $t->unsignedBigInteger('ai_points_month')->nullable();
            $t->decimal('storage_mb', 14, 2)->nullable();
            $t->unsignedInteger('licenses_active')->nullable();
            $t->unsignedInteger('complaints_open')->nullable();
            $t->string('source', 16)->default('natural');
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_name', 200)->nullable();
            $t->string('activity', 16)->default('unknown');
            $t->unsignedTinyInteger('activity_score')->nullable();
            $t->unsignedTinyInteger('health_score')->nullable();
            $t->string('health_color', 8)->default('gray');
            $t->string('risk', 8)->default('low');
            $t->string('potential', 8)->default('low');
            $t->json('risk_reasons')->nullable();
            $t->json('follower_names')->nullable();
            $t->string('hidden_kind', 16)->nullable();
            $t->json('data_gaps')->nullable();
            // 各源本次（或沿用上次）的原始条目：{service: {...customer-stats 条目...}}；源失败时沿用上次的值
            $t->json('raw')->nullable();
            $t->unsignedSmallInteger('rules_version')->default(1);
            $t->date('snapshot_date')->nullable();
            $t->timestamp('snapshot_at')->nullable();
            $t->timestamps();

            $t->index('name');
            $t->index(['hidden_kind', 'registered_at']);
            $t->index('edition_code');
            $t->index('sub_status');
            $t->index('expires_at');
            $t->index('health_score');
            $t->index('risk');
            $t->index('activity');
            $t->index('subject_id');
        });

        Schema::create('cs_metric_daily', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('metric', 32);
            $t->date('day');
            $t->decimal('value', 18, 2)->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'metric', 'day']);
            $t->index('day');
        });

        Schema::create('cs_tags', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 32)->unique();
            $t->string('color', 16)->default('default');
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
        });

        Schema::create('cs_customer_tags', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('tag_id');
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
            $t->unique(['company_id', 'tag_id']);
            $t->index('tag_id');
        });

        Schema::create('cs_snapshot_runs', function (Blueprint $t): void {
            $t->id();
            $t->string('trigger', 16)->default('nightly');   // nightly / manual / single
            $t->string('status', 16)->default('running');    // running / done / failed
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->unsignedInteger('companies')->default(0);
            $t->json('failed_sources')->nullable();          // {service: 失败批次数}
            $t->string('note', 200)->nullable();
            $t->timestamps();
        });

        Schema::create('cs_source_health', function (Blueprint $t): void {
            $t->string('service', 32)->primary();
            $t->unsignedInteger('fail_count')->default(0);
            $t->timestamp('opened_until')->nullable();
            $t->timestamp('last_ok_at')->nullable();
            $t->timestamp('last_error_at')->nullable();
            $t->string('last_error', 64)->nullable();
            $t->timestamps();
        });

        Schema::create('cs_audit_outbox', function (Blueprint $t): void {
            $t->id();
            $t->timestamp('at');                               // UTC
            $t->string('request_id', 64)->nullable();
            $t->unsignedBigInteger('company_id')->nullable();  // 受影响企业
            $t->unsignedBigInteger('actor_user_id')->default(0);
            $t->unsignedBigInteger('actor_company_id')->default(0);
            $t->string('action', 64);
            $t->string('level', 4)->default('L0');
            $t->string('target_type', 32)->nullable();
            $t->string('target_id', 128)->nullable();
            $t->string('method', 8)->nullable();
            $t->string('route', 200)->nullable();
            $t->string('result', 16)->default('success');
            $t->string('error_code', 64)->nullable();
            $t->string('ip', 64)->nullable();
            $t->unsignedInteger('duration_ms')->nullable();
            $t->json('detail')->nullable();                    // 已脱敏的摘要（筛选条件摘要、diff 等）
            $t->unsignedInteger('attempts')->default(0);
            $t->timestamp('next_attempt_at')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->index(['sent_at', 'next_attempt_at']);
            $t->index(['company_id', 'at']);
        });
    }

    public function down(): void
    {
        foreach (['cs_audit_outbox', 'cs_source_health', 'cs_snapshot_runs', 'cs_customer_tags', 'cs_tags', 'cs_metric_daily', 'cs_customer_snapshot'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
