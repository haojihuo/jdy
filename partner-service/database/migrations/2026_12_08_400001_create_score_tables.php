<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * E 包（评分、标签、评价、投诉、违约账单）表，前缀 ps_（契约 §4）。设计见 P4 §8.1，差异写在 product/partner-handoff/E.md。
 * 评分按「身份」（membership = 伙伴 × 角色）算；subject_id 冗余存着，方便按主体聚合和跨企业隔离查询。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 全局可配项（Z9）：影子期、各用途开关、阈值……；值是 JSON
        Schema::create('ps_settings', function (Blueprint $t) {
            $t->string('key', 64)->primary();
            $t->text('value')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('updated_at')->nullable();
        });

        // 评分模型（每个角色类型一套，带版本）
        Schema::create('ps_models', function (Blueprint $t) {
            $t->id();
            $t->string('role_type_code', 32);              // '*' = 没有专属模型的角色共用
            $t->unsignedInteger('version');
            $t->string('status', 20);                      // DRAFT / PENDING_APPROVAL / SCHEDULED / ACTIVE / ARCHIVED
            $t->longText('config');
            $t->timestamp('effective_at')->nullable();
            $t->boolean('immediate')->default(false);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('published_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamps();
            $t->unique(['role_type_code', 'version']);
            $t->index(['role_type_code', 'status']);
        });

        // 事件奖惩规则（随模型版本）
        Schema::create('ps_event_types', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('model_id');
            $t->string('code', 32);
            $t->string('name', 64);
            $t->string('trigger_event', 191)->nullable();  // 业务事件名，多个用 | 分隔
            $t->decimal('points', 7, 2)->default(0);
            $t->unsignedInteger('full_days')->default(30);
            $t->unsignedInteger('decay_days')->default(60);
            $t->decimal('cap_30d', 7, 2)->nullable();
            $t->string('scope', 8)->default('ROLE');      // ROLE / PARTNER（主体级，写到所有身份）
            $t->boolean('appealable')->default(true);
            $t->boolean('incident_exempt')->default(false);
            $t->boolean('enabled')->default(true);
            $t->unique(['model_id', 'code']);
        });

        // 处罚规则（Z9：AUTO / CONFIRM / NOTIFY_ONLY）
        Schema::create('ps_penalty_rules', function (Blueprint $t) {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('name', 64);
            $t->string('description', 255)->nullable();
            $t->text('trigger');                           // {kind: BAND|BELOW|EVENT|RECOVER, band, below, days, event}
            $t->string('action', 16);                      // SET_FLAG / CLEAR_FLAG / FORCE_EXIT
            $t->string('flag', 32)->nullable();
            $t->boolean('expel')->default(false);
            $t->string('mode', 12)->default('CONFIRM');
            $t->boolean('shadow_exempt')->default(false);
            $t->boolean('enabled')->default(true);
            $t->timestamps();
        });

        // 规范化事实
        Schema::create('ps_facts', function (Blueprint $t) {
            $t->id();
            $t->string('event_uid', 160)->nullable()->unique();
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->unsignedBigInteger('client_company_id')->nullable();
            $t->string('fact_type', 32);
            $t->string('ref_type', 32)->nullable();
            $t->string('ref_id', 64)->nullable();
            $t->decimal('value', 16, 4)->default(0);
            $t->text('attrs')->nullable();
            $t->boolean('counted')->default(true);
            $t->string('discount_reason', 64)->nullable();
            $t->timestamp('occurred_at');
            $t->timestamp('created_at')->nullable();
            $t->index(['subject_id', 'fact_type', 'occurred_at']);
            $t->index(['client_company_id']);
        });

        // 即时奖惩
        Schema::create('ps_score_events', function (Blueprint $t) {
            $t->id();
            $t->string('event_uid', 160)->unique();
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->string('role_code', 32)->nullable();
            $t->string('type_code', 32);
            $t->string('type_name', 64);
            $t->decimal('points', 7, 2);
            $t->timestamp('full_until')->nullable();
            $t->timestamp('decay_until')->nullable();
            $t->string('status', 20)->default('ACTIVE');  // ACTIVE / APPEALING / REVOKED / PENDING_APPROVAL
            $t->boolean('appealable')->default(true);
            $t->timestamp('appeal_due_at')->nullable();
            $t->string('source_ref_type', 32)->nullable();
            $t->string('source_ref_id', 64)->nullable();
            $t->unsignedInteger('model_version')->nullable();
            $t->string('reason', 500)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->string('revoked_reason', 255)->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
            $t->index(['membership_id', 'status']);
            $t->index(['subject_id', 'type_code', 'created_at']);
        });

        Schema::create('ps_metric_daily', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('membership_id');
            $t->date('stat_date');
            $t->string('metric_code', 32);
            $t->decimal('raw_value', 16, 4)->nullable();
            $t->unsignedInteger('sample_n')->default(0);
            $t->decimal('norm_value', 6, 2)->default(0);
            $t->unique(['membership_id', 'stat_date', 'metric_code']);
        });

        Schema::create('ps_score_snapshots', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('membership_id');
            $t->unsignedBigInteger('subject_id');
            $t->string('role_code', 32);
            $t->date('stat_date');
            $t->unsignedInteger('model_version')->nullable();
            $t->decimal('base', 6, 2);
            $t->decimal('bonus', 6, 2);
            $t->decimal('penalty', 6, 2);
            $t->decimal('total', 5, 2);
            $t->string('band', 1);
            $t->text('dims')->nullable();
            $t->text('counts')->nullable();
            $t->decimal('percentile', 5, 2)->nullable();
            $t->boolean('protected')->default(false);
            $t->timestamp('created_at')->nullable();
            $t->unique(['membership_id', 'stat_date']);
            $t->index(['subject_id', 'stat_date']);
        });

        Schema::create('ps_score_current', function (Blueprint $t) {
            $t->unsignedBigInteger('membership_id')->primary();
            $t->unsignedBigInteger('subject_id')->index();
            $t->string('role_code', 32);
            $t->decimal('base', 6, 2)->default(70);
            $t->decimal('bonus', 6, 2)->default(0);
            $t->decimal('penalty', 6, 2)->default(0);
            $t->decimal('total', 5, 2)->default(70);
            $t->string('band', 1)->default('B');
            $t->boolean('protected')->default(true);
            $t->timestamp('protection_until')->nullable();
            $t->unsignedInteger('model_version')->nullable();
            $t->string('last_reason', 64)->nullable();
            $t->timestamp('updated_at')->nullable();
        });

        Schema::create('ps_score_changes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('membership_id')->index();
            $t->decimal('before', 5, 2)->nullable();
            $t->decimal('after', 5, 2);
            $t->string('cause', 12);                       // DAILY / EVENT / REVOKE / MODEL / INIT
            $t->string('ref_id', 64)->nullable();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('ps_tag_defs', function (Blueprint $t) {
            $t->id();
            $t->string('code', 32)->unique();
            $t->string('name', 32);
            $t->string('kind', 8);                         // RULE / MANUAL / SYSTEM
            $t->text('roles')->nullable();
            $t->text('rule')->nullable();
            $t->string('visibility', 10)->default('PUBLIC');
            $t->integer('priority')->default(0);
            $t->string('color', 16)->nullable();
            $t->unsignedInteger('revoke_after_days')->default(0);
            $t->unsignedInteger('max_valid_days')->nullable();
            $t->string('description', 255)->nullable();
            $t->boolean('enabled')->default(true);
            $t->timestamps();
        });

        Schema::create('ps_partner_tags', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->string('tag_code', 32);
            $t->string('source', 8);                       // RULE / MANUAL / SYSTEM
            $t->string('status', 8)->default('ACTIVE');    // ACTIVE / EXPIRED / REVOKED
            $t->timestamp('granted_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('unmet_since')->nullable();
            $t->timestamp('remind_at')->nullable();
            $t->string('reason', 255)->nullable();
            $t->unsignedBigInteger('operator_id')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->string('revoked_reason', 255)->nullable();
            $t->timestamps();
            $t->index(['subject_id', 'status']);
            $t->index(['membership_id', 'tag_code']);
        });

        // 伙伴 ↔ 客户企业的服务关系（由 D 的 coop.* 与 F 的 delegation.* 事件记录）：投诉资格、评价触发、有效客户数
        Schema::create('ps_service_links', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->string('role_code', 32)->nullable();
            $t->unsignedBigInteger('client_company_id');
            $t->string('ref_type', 12);                    // COOP / DELEGATION
            $t->string('ref_id', 64);
            $t->string('status', 8)->default('ACTIVE');    // ACTIVE / ENDED
            $t->unsignedBigInteger('contact_user_id')->nullable();
            $t->unsignedInteger('chat_rounds')->default(0);
            $t->unsignedInteger('submissions')->default(0);
            $t->timestamp('started_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->timestamp('last_periodic_at')->nullable();
            $t->timestamps();
            $t->unique(['ref_type', 'ref_id']);
            $t->index(['client_company_id', 'subject_id']);
        });

        Schema::create('ps_review_tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('client_company_id');
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->unsignedBigInteger('link_id')->nullable();
            $t->string('trigger_type', 16);                // DELEGATION / COOP_END / COOP_PERIODIC
            $t->string('trigger_ref', 64);
            $t->timestamp('due_at');
            $t->string('status', 8)->default('OPEN');      // OPEN / DONE / EXPIRED
            $t->unsignedBigInteger('review_id')->nullable();
            $t->timestamps();
            $t->unique(['trigger_type', 'trigger_ref', 'client_company_id'], 'uk_ps_review_task');
            $t->index(['client_company_id', 'status']);
        });

        Schema::create('ps_reviews', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->string('role_code', 32)->nullable();
            $t->unsignedBigInteger('client_company_id');
            $t->unsignedBigInteger('reviewer_user_id');
            $t->string('trigger_type', 16);
            $t->string('trigger_ref', 64);
            $t->unsignedTinyInteger('stars');
            $t->text('dim_stars')->nullable();
            $t->text('tags')->nullable();
            $t->text('content')->nullable();
            $t->text('images')->nullable();
            $t->boolean('anonymous')->default(false);
            $t->boolean('recommend')->default(false);
            $t->decimal('weight', 4, 2)->default(1);
            $t->boolean('counted')->default(true);
            $t->string('status', 10)->default('PUBLISHED'); // PUBLISHED / HIDDEN / APPEALING
            $t->unsignedTinyInteger('edit_count')->default(0);
            $t->text('append_content')->nullable();
            $t->timestamp('append_at')->nullable();
            $t->text('reply')->nullable();
            $t->timestamp('reply_at')->nullable();
            $t->string('hidden_reason', 255)->nullable();
            $t->timestamps();
            $t->unique(['trigger_type', 'trigger_ref', 'client_company_id'], 'uk_ps_review');
            $t->index(['subject_id', 'status']);
        });

        Schema::create('ps_complaints', function (Blueprint $t) {
            $t->id();
            $t->string('complaint_no', 32)->unique();
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->unsignedBigInteger('client_company_id')->nullable();
            $t->unsignedBigInteger('complainant_user_id')->nullable();
            $t->string('relation_type', 12);               // COOP / DELEGATION / PLATFORM
            $t->string('relation_ref', 64)->nullable();
            $t->string('type', 20);
            $t->string('severity', 8);
            $t->text('content');
            $t->text('evidence')->nullable();
            $t->text('snapshot')->nullable();              // 受理时的不可篡改快照（关系、时间线）
            $t->string('status', 12);
            $t->string('ruling', 8)->nullable();
            $t->string('ruling_note', 1000)->nullable();
            $t->timestamp('sla_due_at')->nullable();
            $t->boolean('escalated')->default(false);
            $t->boolean('needs_evidence')->default(false);
            $t->timestamp('accepted_at')->nullable();
            $t->timestamp('defense_due_at')->nullable();
            $t->timestamp('defended_at')->nullable();
            $t->timestamp('appeal_due_at')->nullable();
            $t->unsignedBigInteger('handler_id')->nullable();
            $t->unsignedBigInteger('created_by_platform')->nullable();
            $t->unsignedBigInteger('ruled_by')->nullable();
            $t->timestamp('ruled_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->string('open_key', 191)->nullable()->unique(); // 同企业同伙伴同事由处理中只能 1 单
            $t->timestamps();
            $t->index(['subject_id', 'status']);
            $t->index(['client_company_id', 'status']);
        });

        Schema::create('ps_complaint_logs', function (Blueprint $t) {
            $t->id();
            $t->string('complaint_no', 32)->index();
            $t->string('action', 64);
            $t->string('actor_type', 10);                  // COMPANY / PARTNER / PLATFORM / SYSTEM
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->text('content')->nullable();
            $t->text('attachments')->nullable();
            $t->string('visibility', 8)->default('ALL');   // ALL / COMPANY / PARTNER / INTERNAL
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('ps_penalties', function (Blueprint $t) {
            $t->id();
            $t->string('penalty_no', 32)->unique();
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->string('source', 10);                      // COMPLAINT / VIOLATION / RISK
            $t->string('source_ref', 64)->nullable();
            $t->text('score_event_ids')->nullable();
            $t->string('status_action', 16)->default('NONE');
            $t->string('bill_no', 32)->nullable();
            $t->timestamp('appeal_due_at')->nullable();
            $t->string('status', 16)->default('PENDING_FINAL');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['subject_id', 'status']);
        });

        // 违约账单（12 §7.2 / Z5）：双人审核后调 billing 建 PENALTY 单
        Schema::create('ps_penalty_bills', function (Blueprint $t) {
            $t->id();
            $t->string('bill_no', 32)->unique();
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('amount_cents');
            $t->string('violation_type', 32);
            $t->string('description', 1000);
            $t->text('evidence')->nullable();
            $t->string('complaint_no', 32)->nullable();
            $t->decimal('score_points', 7, 2)->default(0);
            $t->string('flag', 32)->nullable();
            $t->string('status', 16);
            $t->string('prev_status', 16)->nullable();
            $t->string('billing_no', 40)->nullable();
            $t->unsignedBigInteger('frozen_cents')->default(0);
            $t->unsignedBigInteger('deducted_cents')->default(0);
            $t->unsignedBigInteger('arrears_cents')->default(0);
            $t->timestamp('appeal_due_at')->nullable();
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->unsignedBigInteger('cancel_requested_by')->nullable();
            $t->string('cancel_reason', 500)->nullable();
            $t->unsignedBigInteger('cancel_reviewed_by')->nullable();
            $t->timestamp('executed_at')->nullable();
            $t->timestamps();
            $t->index(['subject_id', 'status']);
        });

        Schema::create('ps_appeals', function (Blueprint $t) {
            $t->id();
            $t->string('appeal_no', 32)->unique();
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('target_type', 16);
            $t->string('target_id', 64);
            $t->string('reason', 1000);
            $t->text('evidence')->nullable();
            $t->string('status', 10)->default('PENDING');
            $t->string('result_note', 1000)->nullable();
            $t->unsignedBigInteger('reviewer_id')->nullable();
            $t->unsignedBigInteger('original_operator_id')->nullable();
            $t->timestamp('due_at')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->unique(['target_type', 'target_id']);      // 同一对象只能申诉一次
            $t->index(['subject_id', 'status']);
        });

        Schema::create('ps_suggestions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->string('rule_code', 40);
            $t->string('action', 16);
            $t->string('trigger', 255);
            $t->string('mode', 12);
            $t->string('status', 10);                      // OPEN / CONFIRMED / DISMISSED / EXECUTED / SHADOW / NOTIFIED
            $t->string('open_key', 128)->nullable()->unique();
            $t->unsignedBigInteger('confirmed_by')->nullable();
            $t->unsignedBigInteger('handled_by')->nullable();
            $t->string('note', 500)->nullable();
            $t->timestamps();
        });

        Schema::create('ps_relations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_a');
            $t->unsignedBigInteger('company_b');
            $t->text('signals')->nullable();
            $t->unsignedInteger('strength_score')->default(0);
            $t->string('verdict', 10);                     // AUTO / SUSPECT / CONFIRMED / CLEARED
            $t->timestamp('first_seen')->nullable();
            $t->timestamp('last_seen')->nullable();
            $t->timestamp('cleared_until')->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamps();
            $t->unique(['company_a', 'company_b']);
        });

        // 关联识别的原始信号（只存哈希）：同法人/信用代码/手机/IP/设备指纹
        Schema::create('ps_fingerprints', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('kind', 16);
            $t->string('hash', 64);
            $t->date('day');
            $t->timestamp('created_at')->nullable();
            $t->unique(['company_id', 'kind', 'hash', 'day'], 'uk_ps_fp');
            $t->index(['kind', 'hash']);
        });

        Schema::create('ps_incident_windows', function (Blueprint $t) {
            $t->id();
            $t->timestamp('start_at');
            $t->timestamp('end_at');
            $t->string('scope', 64)->nullable();
            $t->string('reason', 255);
            $t->unsignedBigInteger('created_by');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['ps_incident_windows', 'ps_fingerprints', 'ps_relations', 'ps_suggestions', 'ps_appeals', 'ps_penalty_bills', 'ps_penalties',
            'ps_complaint_logs', 'ps_complaints', 'ps_reviews', 'ps_review_tasks', 'ps_service_links', 'ps_partner_tags', 'ps_tag_defs',
            'ps_score_changes', 'ps_score_current', 'ps_score_snapshots', 'ps_metric_daily', 'ps_score_events', 'ps_facts', 'ps_penalty_rules',
            'ps_event_types', 'ps_models', 'ps_settings'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
