<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F 包（委托身份与委托单）的表，前缀 dlg_（契约 §4）。设计依据 P5 §9.1，差异：
 *  - 审计日志不按月分表，单表 + month 列 + 索引（一期量级够用；要分表时按 month 迁移即可）；
 *  - 敏感字段、范围都放在 dlg_delegations.scope_json 里（委托发出后范围不可改，不需要单独维护）；
 *  - 「当前有效」用可空的 active_key 列 + 唯一索引表达（MySQL 没有部分唯一索引，A 的 live_key 同一做法）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dlg_scope_templates', function (Blueprint $t) {
            $t->id();
            $t->string('code', 16)->unique();
            $t->string('name', 64);
            $t->string('description', 255)->nullable();
            $t->json('types');                       // ['build_new','modify','data'] 子集
            $t->json('scope_json')->nullable();     // 对象 × 操作的默认勾选
            $t->boolean('enabled')->default(true);
            $t->unsignedInteger('sort')->default(0);
            $t->timestamps();
        });

        Schema::create('dlg_delegations', function (Blueprint $t) {
            $t->id();
            $t->string('no', 32)->unique();
            $t->unsignedBigInteger('customer_company_id')->index();
            $t->string('customer_name', 128)->nullable();
            $t->unsignedBigInteger('partner_subject_id')->index();
            $t->unsignedBigInteger('partner_company_id')->nullable()->index();
            $t->string('partner_name', 128)->nullable();
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->unsignedBigInteger('cooperation_id')->nullable();
            $t->string('template_code', 16)->nullable();
            $t->json('types');
            $t->json('scope_json');
            $t->unsignedInteger('scope_version')->default(1);
            $t->string('status', 24)->index();
            $t->string('paused_from', 24)->nullable();
            $t->string('paused_by', 16)->nullable();       // CUSTOMER / PLATFORM / FREEZE / COOP
            $t->json('flags')->nullable();
            $t->unsignedInteger('accept_hours')->default(24);
            $t->unsignedInteger('first_enter_hours')->default(48);
            $t->timestamp('accept_by')->nullable();
            $t->timestamp('first_enter_by')->nullable();
            $t->timestamp('deliver_by')->nullable();
            $t->timestamp('access_expires_at')->nullable();
            $t->timestamp('acceptance_until')->nullable();
            $t->timestamp('gray_until')->nullable();
            $t->unsignedBigInteger('sandbox_company_id')->nullable()->index();
            $t->string('sandbox_state', 24)->nullable();
            $t->string('sandbox_task_id', 64)->nullable();
            $t->timestamp('sandbox_destroyed_at')->nullable();
            $t->string('ai_payer', 16)->default('PARTNER');
            $t->unsignedInteger('ai_cap_points')->nullable();
            $t->unsignedInteger('max_staff')->nullable();
            $t->json('reviewer_user_ids')->nullable();
            $t->text('requirement_md')->nullable();
            $t->json('attachment_file_ids')->nullable();
            $t->json('milestones')->nullable();
            $t->string('reuse_consent', 16)->default('none');
            $t->unsignedInteger('round')->default(0);
            $t->unsignedBigInteger('created_by');
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('accepted_at')->nullable();
            $t->timestamp('first_entered_at')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamp('terminated_at')->nullable();
            $t->string('terminated_by', 16)->nullable();
            $t->string('terminated_reason', 255)->nullable();
            $t->timestamp('terminate_requested_at')->nullable();
            $t->string('terminate_request_reason', 255)->nullable();
            // 授权同步：每次需要改 users / company 的授权时 access_version+1，同步成功后写 access_synced_version；
            // 两者不等 = 有没同步成功的变更（尤其是吊销），定时任务每分钟重试
            $t->unsignedInteger('access_version')->default(0);
            $t->unsignedInteger('access_synced_version')->default(0);
            $t->string('access_sync_error', 255)->nullable();
            $t->timestamp('access_revoked_at')->nullable();
            $t->unsignedInteger('version')->default(0); // 乐观锁
            $t->timestamps();
        });

        Schema::create('dlg_systems', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('delegation_id')->index();
            $t->string('mode', 16);                   // new / modify / data / reference_only
            $t->unsignedBigInteger('prod_system_id')->nullable();
            $t->unsignedBigInteger('sandbox_system_id')->nullable();
            $t->json('column_ids_json')->nullable();
            $t->json('base_fingerprint_json')->nullable();
            $t->timestamps();
        });

        Schema::create('dlg_staff', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('delegation_id');
            $t->unsignedBigInteger('user_id');
            $t->string('side', 16);                    // partner / customer
            $t->string('role', 16);                    // lead / builder / data_operator / viewer / reviewer
            $t->string('display_name', 64)->nullable();
            $t->string('status', 16)->default('active');
            $t->unsignedBigInteger('assigned_by')->nullable();
            $t->unsignedBigInteger('prod_iam_user_id')->nullable();
            $t->unsignedBigInteger('sandbox_iam_user_id')->nullable();
            $t->timestamp('first_entered_at')->nullable();
            $t->timestamps();
            $t->unique(['delegation_id', 'user_id', 'side'], 'uk_dlg_staff');
        });

        Schema::create('dlg_sessions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('delegation_id')->index();
            $t->unsignedBigInteger('user_id');
            $t->string('target_kind', 16);
            $t->unsignedBigInteger('token_id')->nullable();
            $t->string('ip', 64)->nullable();
            $t->string('ua', 255)->nullable();
            $t->timestamp('issued_at')->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->string('revoke_reason', 64)->nullable();
            $t->timestamps();
            $t->unique(['delegation_id', 'token_id'], 'uk_dlg_session_token');
        });

        Schema::create('dlg_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('delegation_id')->index();
            $t->unsignedInteger('seq');
            $t->string('actor_side', 16)->nullable();   // customer / partner / platform / system
            $t->unsignedBigInteger('actor_user_id')->nullable();
            $t->string('event', 48);
            $t->string('from_status', 24)->nullable();
            $t->string('to_status', 24)->nullable();
            $t->json('payload_json')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->unique(['delegation_id', 'seq'], 'uk_dlg_event_seq');
        });

        Schema::create('dlg_audit_logs', function (Blueprint $t) {
            $t->id();
            $t->string('request_id', 64)->unique();
            $t->unsignedBigInteger('delegation_id');
            $t->unsignedBigInteger('real_user_id');
            $t->unsignedBigInteger('company_id');
            $t->string('mode', 16);
            $t->string('method', 8);
            $t->string('path', 255);
            $t->string('route', 128)->nullable();
            $t->string('object_type', 32)->nullable();
            $t->string('object_id', 64)->nullable();
            $t->unsignedBigInteger('system_id')->nullable();
            $t->unsignedBigInteger('column_id')->nullable();
            $t->unsignedSmallInteger('status');
            $t->unsignedInteger('duration_ms')->nullable();
            $t->string('ip', 64)->nullable();
            $t->string('ua', 255)->nullable();
            $t->string('body_digest', 1024)->nullable();
            $t->string('query', 512)->nullable();
            $t->char('month', 6);
            $t->timestamp('at');
            $t->timestamp('created_at')->nullable();
            $t->index(['delegation_id', 'at'], 'ix_dlg_audit_dlg_at');
            $t->index(['month'], 'ix_dlg_audit_month');
        });

        Schema::create('dlg_data_changes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('delegation_id')->index();
            $t->string('request_id', 64)->nullable()->unique();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('system_id');
            $t->unsignedBigInteger('column_id');
            $t->unsignedBigInteger('definition_id');
            $t->string('instance_id', 32)->nullable();
            $t->string('op', 8);                        // create / update / delete
            $t->string('status', 16)->default('pending'); // pending / applied / failed
            $t->unsignedSmallInteger('http_status')->nullable();
            $t->longText('before_json')->nullable();
            $t->longText('after_json')->nullable();
            $t->string('batch_id', 64)->nullable()->index();
            $t->timestamp('rolled_back_at')->nullable();
            $t->string('rollback_result', 64)->nullable();
            $t->unsignedBigInteger('rolled_back_by')->nullable();
            $t->timestamps();
        });

        Schema::create('dlg_submissions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('delegation_id')->index();
            $t->unsignedInteger('round');
            $t->unsignedBigInteger('submitted_by');
            $t->string('package_file_id', 64)->nullable();
            $t->string('diff_id', 64)->nullable();
            $t->json('lint_json')->nullable();
            $t->json('summary_json')->nullable();
            $t->text('partner_note')->nullable();
            $t->string('status', 16)->default('pending'); // pending / approved / rejected / withdrawn
            $t->unsignedBigInteger('reviewer_user_id')->nullable();
            $t->json('comments_json')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('dlg_publishes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('delegation_id')->index();
            $t->unsignedBigInteger('submission_id');
            $t->string('installer_task_id', 64)->nullable();
            $t->json('options_json')->nullable();
            $t->json('conflicts_json')->nullable();
            $t->string('status', 16)->default('PUBLISHING');
            $t->unsignedBigInteger('published_by');
            $t->timestamp('published_at')->nullable();
            $t->string('rollback_task_id', 64)->nullable();
            $t->timestamp('rollback_until')->nullable();
            $t->timestamps();
        });

        Schema::create('dlg_design_locks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('system_id');
            $t->unsignedBigInteger('delegation_id')->index();
            $t->unsignedTinyInteger('active_key')->nullable(); // 1 = 生效；释放后置 NULL
            $t->timestamp('locked_at');
            $t->timestamp('released_at')->nullable();
            $t->unsignedBigInteger('force_unlocked_by')->nullable();
            $t->string('force_unlock_reason', 255)->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'system_id', 'active_key'], 'uk_dlg_lock_active');
            $t->index(['company_id', 'active_key']);
        });

        Schema::create('dlg_enter_codes', function (Blueprint $t) {
            $t->id();
            $t->char('code_hash', 64)->unique();
            $t->unsignedBigInteger('delegation_id');
            $t->unsignedBigInteger('user_id');
            $t->string('target_kind', 16);
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->timestamps();
        });

        // 伙伴作品与客户同意（P5 §8，需求 10 预留；一期只建表，接口随市场二期）
        Schema::create('dlg_partner_works', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('partner_subject_id')->index();
            $t->string('source_kind', 24);
            $t->unsignedBigInteger('source_delegation_id')->nullable();
            $t->string('package_file_id', 64)->nullable();
            $t->string('package_hash', 64)->nullable();
            $t->string('title', 128);
            $t->string('status', 16)->default('draft');
            $t->timestamps();
        });
        Schema::create('dlg_work_consents', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('work_id')->index();
            $t->unsignedBigInteger('delegation_id');
            $t->unsignedBigInteger('customer_company_id');
            $t->string('package_hash', 64);
            $t->unsignedBigInteger('decided_by');
            $t->string('decision', 16);
            $t->timestamp('decided_at');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['dlg_work_consents', 'dlg_partner_works', 'dlg_enter_codes', 'dlg_design_locks', 'dlg_publishes', 'dlg_submissions',
            'dlg_data_changes', 'dlg_audit_logs', 'dlg_events', 'dlg_sessions', 'dlg_staff', 'dlg_systems', 'dlg_delegations', 'dlg_scope_templates'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
