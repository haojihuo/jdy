<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A 包（Core）基础设施表：事件（pt_events）、待办、通知外发箱与模板、对外调用补偿队列、双人审核、审计、活跃打点、文件登记。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 进程内 / 跨服务事件（契约 §4、Z17）。event_uid 唯一，重复投递忽略
        Schema::create('pt_events', function (Blueprint $t) {
            $t->id();
            $t->string('event_uid', 128)->unique();
            $t->string('type', 64);
            $t->json('payload')->nullable();
            $t->string('source', 48)->nullable();               // 本服务模块名或外部服务名
            $t->string('status', 12)->default('PENDING');       // PENDING / DISPATCHED / FAILED
            $t->unsignedSmallInteger('tries')->default(0);
            $t->string('error', 500)->nullable();
            $t->timestamp('occurred_at')->nullable();
            $t->timestamp('dispatched_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['type', 'created_at']);
            $t->index(['status', 'created_at']);
        });

        Schema::create('pt_todos', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 48);
            $t->unsignedBigInteger('company_id');               // 0 = 平台待办
            $t->unsignedBigInteger('user_id')->nullable();      // 空 = 企业里有权处理的人都能看到
            $t->string('title', 255);
            $t->string('link', 255)->nullable();                // routeKey + query
            $t->timestamp('due_at')->nullable();
            $t->string('ref_key', 128)->nullable()->unique();   // 幂等 + resolveTodo
            $t->string('status', 8)->default('OPEN');           // OPEN / DONE
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status']);
        });

        // 通知外发箱（Z16）。一行 = 一个人（或一个待展开的角色）× 一个通道
        Schema::create('pt_notify_outbox', function (Blueprint $t) {
            $t->id();
            $t->string('event', 64);
            $t->string('channel', 8);                           // inbox / sms / email
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('role', 24)->nullable();                 // 待展开的团队角色（SUPER_ADMIN / PARTNER_ADMIN / ...）
            $t->string('email', 128)->nullable();
            $t->string('title', 255);
            $t->text('content')->nullable();
            $t->string('link', 255)->nullable();
            $t->json('vars')->nullable();
            $t->string('sms_template', 64)->nullable();
            $t->string('merge_key', 191)->nullable();           // 同一人同一事件 10 分钟内合并
            $t->unsignedInteger('merged_count')->default(0);
            $t->unsignedBigInteger('parent_id')->nullable();    // 角色展开出来的子行
            // PENDING / SENT / FAILED / NOT_SENT（通道未配置或无收件人）/ EXPANDED（角色行已展开）
            $t->string('status', 10)->default('PENDING');
            $t->string('reason', 64)->nullable();
            $t->unsignedSmallInteger('tries')->default(0);
            $t->timestamp('next_at')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->string('error', 500)->nullable();
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'next_at']);
            $t->index(['company_id', 'user_id', 'channel']);
            $t->index('merge_key');
        });

        // 通知模板（平台可改文案，不可改变量；P6 B.5.2）
        Schema::create('pt_notify_templates', function (Blueprint $t) {
            $t->id();
            $t->string('event', 64)->unique();
            $t->string('title', 255);
            $t->text('content')->nullable();
            $t->string('link', 255)->nullable();
            $t->json('channels')->nullable();                   // 默认通道
            $t->string('sms_template', 64)->nullable();         // users-service 短信模板编码
            $t->boolean('enabled')->default(true);
            $t->timestamps();
        });

        // 对外调用补偿（billing 不可用时，生效类动作先迁状态、后补资金动作，P1 §10.14）
        Schema::create('pt_outbox', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 32);                             // GRANTS_PUSH / GRANTS_END / GIFT_GRANT / ...
            $t->string('dedupe_key', 128)->unique();            // 同一对象只保留最新一条待办调用
            $t->json('payload');
            $t->string('status', 10)->default('PENDING');       // PENDING / DONE / FAILED
            $t->unsignedSmallInteger('tries')->default(0);
            $t->timestamp('next_at')->nullable();
            $t->string('error', 500)->nullable();
            $t->timestamps();
            $t->index(['status', 'next_at']);
        });

        // 双人审核（清退、强制退出、解除平台冻结、合规强制减能力）：发起人 ≠ 审核人
        Schema::create('pt_admin_requests', function (Blueprint $t) {
            $t->id();
            $t->string('action', 32);
            $t->string('target_type', 24);
            $t->string('target_id', 64);
            $t->json('payload')->nullable();
            $t->string('reason', 500);
            $t->unsignedBigInteger('requested_by');
            $t->string('status', 10)->default('PENDING');       // PENDING / EXECUTED / REJECTED / FAILED
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->json('result')->nullable();
            $t->unsignedTinyInteger('open_key')->nullable();    // 同一对象同一动作只能有一张待审
            $t->timestamps();
            $t->unique(['action', 'target_type', 'target_id', 'open_key'], 'uk_pt_admin_req_open');
        });

        Schema::create('pt_audit_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('actor_user_id')->default(0);
            $t->unsignedBigInteger('actor_company_id')->default(0);
            $t->string('action', 64);
            $t->string('target_type', 32)->nullable();
            $t->string('target_id', 64)->nullable();
            $t->string('reason', 500)->nullable();
            $t->json('before')->nullable();
            $t->json('after')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['target_type', 'target_id']);
        });

        // 每日活跃（网关 Jdy2ActivityPing 打点；门槛「连续 / 累计登录天数」用）
        Schema::create('pt_activity_days', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->date('day');
            $t->timestamp('created_at')->nullable();
            $t->unique(['company_id', 'user_id', 'day'], 'uk_pt_activity');
            $t->index(['company_id', 'day']);
        });

        // 文件登记：伙伴体系里引用到的 oss 文件（资质、合同、证据、主页图片）及谁可以看
        Schema::create('pt_files', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('oss_file_id');
            $t->unsignedBigInteger('owner_company_id');
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('scope', 16);                            // PRIVATE（仅本企业 + 平台）/ PROFILE（伙伴主页公开素材）/ SHARED（指定企业）
            $t->unsignedBigInteger('shared_company_id')->nullable();
            $t->string('ref_type', 32)->nullable();
            $t->string('ref_id', 64)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['oss_file_id', 'scope', 'shared_company_id', 'ref_type', 'ref_id'], 'uk_pt_files');
            $t->index('oss_file_id');
        });
    }

    public function down(): void
    {
        foreach (['pt_files', 'pt_activity_days', 'pt_audit_logs', 'pt_admin_requests', 'pt_outbox', 'pt_notify_templates', 'pt_notify_outbox', 'pt_todos', 'pt_events'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
