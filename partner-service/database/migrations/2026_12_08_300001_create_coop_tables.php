<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D 包：名录、主页、合作、公海、新客线索、对话（P3 §6 + 12 §7.1）。表前缀 pd_（契约 §4）。
 * subject_id = A 的伙伴主体 id；company_id = company-service 企业 id。
 * JSON 一律存 text（sqlite 单测与 MySQL 都能跑）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pd_config', function (Blueprint $t) {
            $t->string('key', 64)->primary();
            $t->text('value_json');
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('updated_at')->nullable();
        });

        // 字典：能力标签、行业、地区、资质类型、需求类型、拒绝 / 结束原因、举报类型、价格档、规模档
        Schema::create('pd_dicts', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 32);
            $t->string('code', 64);
            $t->string('name', 128);
            $t->string('parent_code', 64)->nullable();
            $t->integer('sort')->default(0);
            $t->boolean('enabled')->default(true);
            $t->timestamps();
            $t->unique(['kind', 'code']);
        });

        Schema::create('pd_sensitive_words', function (Blueprint $t) {
            $t->id();
            $t->string('pattern', 255);
            $t->string('kind', 8)->default('word');     // word | regex
            $t->string('scope', 16)->default('all');    // profile | message | all
            $t->string('action', 8)->default('block');  // block | mask | flag
            $t->boolean('enabled')->default(true);
            $t->timestamps();
        });

        // 主页：免审字段 + 指向当前通过的版本
        Schema::create('pd_profiles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id')->unique();
            $t->unsignedBigInteger('company_id')->nullable()->index();
            $t->unsignedBigInteger('live_version_id')->nullable();
            $t->text('tags_json')->nullable();
            $t->text('industries_json')->nullable();
            $t->text('regions_json')->nullable();
            $t->boolean('remote_ok')->default(false);
            $t->string('price_band', 16)->nullable();
            $t->string('team_size_band', 16)->nullable();
            $t->unsignedSmallInteger('founded_year')->nullable();
            $t->text('promise_json')->nullable();
            // 合作联系人：不对企业展示，只用于平台通知
            $t->string('contact_name', 64)->nullable();
            $t->string('contact_mobile', 32)->nullable();
            $t->string('contact_email', 128)->nullable();
            $t->timestamp('contact_email_verified_at')->nullable();
            $t->string('email_verify_token', 64)->nullable();
            $t->timestamps();
        });

        // 要审核的字段按版本存；资质、案例随版本一起审（审核中名录继续展示上一个通过版本）
        Schema::create('pd_profile_versions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id')->index();
            $t->string('status', 16);  // draft | pending | approved | rejected
            $t->string('brand_name', 64)->nullable();
            $t->string('logo_file_id', 64)->nullable();
            $t->string('slogan', 64)->nullable();
            $t->text('intro')->nullable();
            $t->text('quals_json')->nullable();
            $t->text('cases_json')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->unsignedBigInteger('submitted_by')->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->text('reject_reasons_json')->nullable();
            $t->timestamps();
            $t->index(['status', 'submitted_at']);
        });

        // 名录冗余表：每主体一行，5 条件 + 排序底分（事件增量 + 每日 02:00 全量）
        Schema::create('pd_listings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id')->unique();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->boolean('listed')->default(false)->index();
            $t->text('reasons_json')->nullable();
            $t->string('name', 128)->nullable();
            $t->text('role_codes_json')->nullable();
            $t->text('industries_json')->nullable();
            $t->text('regions_json')->nullable();
            $t->text('tags_json')->nullable();
            $t->boolean('remote_ok')->default(false);
            $t->string('price_band', 16)->nullable();
            $t->decimal('score', 6, 2)->default(70);
            $t->string('tier', 4)->nullable();
            $t->boolean('in_protection')->default(true);
            $t->decimal('stars', 3, 2)->nullable();
            $t->unsignedInteger('review_count')->default(0);
            $t->text('score_tags_json')->nullable();
            $t->decimal('response_factor', 6, 4)->default(0);
            $t->decimal('activity_factor', 6, 4)->default(0);
            $t->decimal('paid_boost', 5, 2)->default(0);
            $t->boolean('promo')->default(false);
            $t->decimal('rank_base', 8, 4)->default(0);
            $t->unsignedInteger('avg_response_minutes')->nullable();
            $t->unsignedInteger('served_count')->default(0);
            $t->unsignedInteger('active_count')->default(0);
            $t->unsignedInteger('case_count')->default(0);
            $t->timestamp('listed_at')->nullable();
            $t->timestamp('first_activated_at')->nullable();
            $t->timestamp('recomputed_at')->nullable();
            $t->timestamps();
        });

        // 平台排的推广位、处罚类「下架名录 N 天」
        Schema::create('pd_promotions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id')->index();
            $t->timestamp('starts_at');
            $t->timestamp('ends_at');
            $t->string('note', 255)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        Schema::create('pd_holds', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id')->index();
            $t->string('kind', 16);      // DELIST | NO_OUTREACH
            $t->timestamp('until');
            $t->string('reason', 255);
            $t->string('ref', 64)->nullable();
            $t->timestamps();
        });

        // 企业合作偏好与画像（company 主库没有行业 / 地区 / 规模，在这里补，P3 R5）
        Schema::create('pd_prefs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->unique();
            $t->boolean('allow_outreach')->default(true);   // 允许服务商主动联系（Q4 默认开）
            $t->boolean('in_pool')->default(false);         // 接受服务商推荐（进公海池，默认关）
            $t->boolean('sms_notify')->default(false);
            $t->boolean('allow_new_lead')->default(true);   // 新客线索：允许平台及授权伙伴联系（12 §7.1 可关闭）
            $t->string('contact_email', 128)->nullable();
            $t->timestamp('contact_email_verified_at')->nullable();
            $t->string('email_verify_token', 64)->nullable();
            $t->string('industry_code', 64)->nullable();
            $t->string('region_code', 64)->nullable();
            $t->string('size_band', 16)->nullable();
            $t->string('display_name', 128)->nullable();    // 企业名缓存（中心库读不到时用）
            $t->timestamps();
        });

        Schema::create('pd_demands', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('creator_user_id');
            $t->string('type_code', 32);
            $t->string('title', 100)->nullable();
            $t->text('related_ref_json')->nullable();
            $t->string('budget_band', 16);
            $t->date('expect_start')->nullable();
            $t->date('expect_end')->nullable();
            $t->text('description');
            $t->text('attachment_file_ids_json')->nullable();
            $t->string('contact_name', 64)->nullable();
            $t->string('contact_mobile', 32)->nullable();
            $t->boolean('share_contact_on_accept')->default(true);
            $t->string('contact_email', 128)->nullable();
            $t->string('visibility', 16)->default('directed');  // directed | public
            $t->timestamp('pool_expire_at')->nullable();
            $t->string('status', 16)->default('open');          // draft | open | closed
            $t->timestamps();
        });

        Schema::create('pd_cooperations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('subject_id')->index();
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->string('role_code', 32)->nullable();
            $t->string('origin', 16);            // company | outreach | pool | lead
            $t->string('initiator_side', 8);     // company | partner
            $t->unsignedBigInteger('outreach_id')->nullable();
            $t->string('status', 16)->index();
            // 同一「企业 × 伙伴」只允许一条非终态合作：非终态时 = "company:subject"，终态置 null（唯一索引允许多个 null）
            $t->string('active_key', 64)->nullable()->unique();
            $t->string('reason_code', 32)->nullable();
            $t->string('reason_text', 500)->nullable();
            $t->text('proposal_json')->nullable();     // 伙伴发起时的申请内容（方案摘要、报价区间、附件）
            $t->string('need_info_question', 1000)->nullable();
            $t->unsignedInteger('sla_hours')->nullable();
            $t->timestamp('sla_started_at')->nullable();
            $t->timestamp('sla_due_at')->nullable()->index();
            $t->timestamp('expire_at')->nullable()->index();   // 到点关闭（超时后宽限 / 企业确认时限 / 补充信息 7 天）
            $t->timestamp('reminded_half_at')->nullable();
            $t->timestamp('reminded_2h_at')->nullable();
            $t->timestamp('overdue_at')->nullable();
            $t->timestamp('responded_at')->nullable();
            $t->timestamp('accepted_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('ended_by_side', 8)->nullable();
            $t->timestamp('frozen_at')->nullable();
            $t->string('pre_freeze_status', 16)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('company_user_id')->nullable();  // 企业侧对接人（通知用）
            $t->unsignedInteger('version')->default(0);
            $t->timestamps();
            $t->index(['company_id', 'subject_id']);
        });
        Schema::create('pd_coop_demands', function (Blueprint $t) {
            $t->unsignedBigInteger('cooperation_id');
            $t->unsignedBigInteger('demand_id')->index();
            $t->timestamp('created_at')->nullable();
            $t->primary(['cooperation_id', 'demand_id']);
        });
        Schema::create('pd_coop_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('cooperation_id')->index();
            $t->string('event_type', 32);
            $t->string('from_status', 16)->nullable();
            $t->string('to_status', 16)->nullable();
            $t->string('actor_side', 8);   // company | partner | platform | system
            $t->unsignedBigInteger('actor_user_id')->nullable();
            $t->text('payload_json')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('pd_contracts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('cooperation_id')->index();
            $t->string('uploader_side', 8);
            $t->unsignedBigInteger('uploader_user_id');
            $t->text('file_ids_json');
            $t->date('signed_at')->nullable();
            $t->unsignedBigInteger('amount_cents')->nullable();
            $t->timestamp('confirmed_by_other_at')->nullable();
            $t->timestamps();
        });

        Schema::create('pd_outreaches', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id')->index();
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('source', 8);           // pool | search | lead
            $t->unsignedBigInteger('lead_id')->nullable();
            $t->unsignedBigInteger('claim_id')->nullable();
            $t->unsignedBigInteger('nc_lead_id')->nullable();
            $t->string('direction', 64)->nullable();   // 服务方向（需求类型字典）
            $t->string('message', 600);
            $t->string('status', 12)->index();  // pending | intent | declined | expired | blocked | applied | closed
            $t->timestamp('intent_at')->nullable();
            $t->timestamp('protect_until')->nullable();
            $t->timestamp('expire_at')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->unsignedBigInteger('conversation_id')->nullable();
            $t->unsignedBigInteger('cooperation_id')->nullable();
            $t->unsignedBigInteger('created_by');
            $t->timestamps();
            $t->index(['subject_id', 'company_id', 'status']);
            $t->index(['company_id', 'created_at']);
        });

        Schema::create('pd_blocks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('subject_id');
            $t->string('blocker_side', 8);   // company | partner
            $t->unsignedBigInteger('created_by');
            $t->timestamps();
            $t->unique(['company_id', 'subject_id', 'blocker_side']);
        });

        // 公海池线索（只收自愿：公开需求单、企业开了「接受推荐」）
        Schema::create('pd_leads', function (Blueprint $t) {
            $t->id();
            $t->string('type', 16);   // public_demand | profile
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('demand_id')->nullable()->unique();
            $t->string('industry_code', 64)->nullable();
            $t->string('region_code', 64)->nullable();
            $t->string('size_band', 16)->nullable();
            $t->string('status', 8)->index();   // open | full | closed
            $t->unsignedTinyInteger('claim_count')->default(0);
            $t->timestamp('expire_at')->nullable();
            $t->timestamps();
        });
        Schema::create('pd_lead_claims', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('lead_id')->index();
            $t->unsignedBigInteger('subject_id')->index();
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->string('status', 12);   // claimed | followed | intent | converted | released
            $t->timestamp('claimed_at');
            $t->timestamp('followup_due_at')->nullable();
            $t->timestamp('protect_until')->nullable();
            $t->string('release_reason', 32)->nullable();
            $t->timestamp('released_at')->nullable();
            $t->unsignedBigInteger('outreach_id')->nullable();
            $t->unsignedBigInteger('claimed_by');
            $t->timestamps();
        });

        // 新客线索（12 §7.1）
        Schema::create('pd_nc_leads', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->unique();
            $t->string('company_name', 128);
            $t->string('contact_name', 64)->nullable();
            $t->string('contact_mobile', 32)->nullable();
            $t->string('industry_code', 64)->nullable();
            $t->string('region', 64)->nullable();
            $t->timestamp('registered_at')->nullable();
            $t->string('stage', 12);     // platform | partner | done
            $t->string('status', 12)->index();   // unassigned | assigned | contacted | converted | closed | lost
            $t->unsignedBigInteger('current_assignment_id')->nullable();
            $t->unsignedSmallInteger('assign_count')->default(0);
            $t->timestamp('stage_started_at')->nullable();
            $t->timestamp('converted_at')->nullable();
            $t->string('converted_by_type', 8)->nullable();
            $t->string('close_reason', 64)->nullable();
            $t->timestamps();
        });
        Schema::create('pd_nc_assignments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('lead_id')->index();
            $t->string('assignee_type', 8);   // platform | partner
            $t->unsignedBigInteger('assignee_user_id')->nullable();   // 平台客服
            $t->unsignedBigInteger('subject_id')->nullable()->index(); // 伙伴
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->string('status', 12);   // assigned | contacted | recalled | converted | closed | handed_over
            $t->timestamp('assigned_at');
            $t->timestamp('first_contact_due_at');
            $t->timestamp('contacted_at')->nullable();
            $t->timestamp('protect_until')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('end_reason', 32)->nullable();
            $t->unsignedBigInteger('assigned_by')->nullable();
            $t->timestamps();
            $t->index(['status', 'first_contact_due_at']);
        });
        Schema::create('pd_nc_followups', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('lead_id')->index();
            $t->unsignedBigInteger('assignment_id');
            $t->string('kind', 8);   // phone | chat | visit | note
            $t->string('content', 1000);
            $t->unsignedBigInteger('user_id');
            $t->string('actor_side', 8);
            $t->timestamp('created_at')->nullable();
        });
        // 平台客服名单（平台企业成员，平台管理员在线索页设置）
        Schema::create('pd_platform_staff', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->string('name', 64);
            $t->text('regions_json')->nullable();
            $t->boolean('enabled')->default(true);
            $t->timestamp('last_assigned_at')->nullable();
            $t->timestamps();
        });

        Schema::create('pd_conversations', function (Blueprint $t) {
            $t->id();
            $t->string('type', 12);    // outreach | cooperation
            $t->unsignedBigInteger('ref_id');
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('subject_id')->index();
            $t->unsignedBigInteger('partner_company_id')->nullable();
            $t->string('status', 12);  // restricted | open | readonly | archived
            $t->unsignedBigInteger('company_user_id')->nullable();
            $t->unsignedBigInteger('partner_user_id')->nullable();
            $t->unsignedBigInteger('last_message_id')->nullable();
            $t->timestamp('last_message_at')->nullable();
            $t->unsignedBigInteger('company_last_read_id')->default(0);
            $t->unsignedBigInteger('partner_last_read_id')->default(0);
            $t->timestamp('company_notified_at')->nullable();
            $t->timestamp('partner_notified_at')->nullable();
            $t->unsignedSmallInteger('leak_count')->default(0);
            $t->timestamp('readonly_at')->nullable();
            $t->timestamp('archive_at')->nullable();
            $t->timestamp('purge_at')->nullable();
            $t->timestamps();
            $t->unique(['type', 'ref_id']);
        });
        Schema::create('pd_messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('conversation_id');
            $t->string('sender_side', 8);   // company | partner | system
            $t->unsignedBigInteger('sender_user_id')->nullable();
            $t->string('kind', 8);          // text | image | file | card
            $t->text('body')->nullable();
            $t->string('file_id', 64)->nullable();
            $t->string('file_name', 200)->nullable();
            $t->boolean('masked')->default(false);
            $t->string('risk_flags', 128)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['conversation_id', 'id']);
        });

        Schema::create('pd_reports', function (Blueprint $t) {
            $t->id();
            $t->string('reporter_side', 8);
            $t->unsignedBigInteger('reporter_company_id')->index();
            $t->unsignedBigInteger('reporter_user_id');
            $t->string('target_type', 12);   // partner | company | message | outreach
            $t->unsignedBigInteger('target_id');
            $t->unsignedBigInteger('subject_id')->nullable()->index();  // 被举报伙伴（若有）
            $t->unsignedBigInteger('company_id')->nullable();           // 被举报企业（若有）
            $t->string('category', 32);
            $t->string('description', 1000)->nullable();
            $t->longText('evidence_json')->nullable();   // 证据快照（消息前后 20 条），保存 3 年
            $t->string('status', 12)->default('pending');   // pending | resolved | rejected
            $t->string('result_code', 32)->nullable();      // REJECT | WARN | DEDUCT | NO_OUTREACH | DELIST | EXPEL_PROPOSAL
            $t->string('result_note', 500)->nullable();
            $t->unsignedSmallInteger('result_days')->nullable();
            $t->boolean('low_priority')->default(false);
            $t->unsignedBigInteger('handled_by')->nullable();
            $t->timestamp('handled_at')->nullable();
            $t->timestamp('evidence_purge_at')->nullable();
            $t->timestamps();
        });

        Schema::create('pd_rate_counters', function (Blueprint $t) {
            $t->id();
            $t->string('subject', 64);
            $t->string('action', 32);
            $t->string('window', 16);
            $t->unsignedInteger('count')->default(0);
            $t->timestamps();
            $t->unique(['subject', 'action', 'window']);
        });

        // 平台查看会话等敏感动作留痕（P3 §4.1 审计）
        Schema::create('pd_audit_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('actor_user_id');
            $t->string('action', 48);
            $t->string('ref_type', 24);
            $t->unsignedBigInteger('ref_id');
            $t->string('note', 500)->nullable();
            $t->string('ip', 64)->nullable();
            $t->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['pd_audit_logs', 'pd_rate_counters', 'pd_reports', 'pd_messages', 'pd_conversations', 'pd_platform_staff', 'pd_nc_followups', 'pd_nc_assignments', 'pd_nc_leads',
            'pd_lead_claims', 'pd_leads', 'pd_blocks', 'pd_outreaches', 'pd_contracts', 'pd_coop_events', 'pd_coop_demands', 'pd_cooperations', 'pd_demands', 'pd_prefs',
            'pd_holds', 'pd_promotions', 'pd_listings', 'pd_profile_versions', 'pd_profiles', 'pd_sensitive_words', 'pd_dicts', 'pd_config'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
