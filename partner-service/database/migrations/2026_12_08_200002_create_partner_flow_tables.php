<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * B 包 · 伙伴流程引擎（P2 §3~§5；表前缀 pf_，契约 §4）。
 * 角色、套餐、身份不在这里（A 包），一律用 code / membership_id 引用。
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---------- 定义 ----------
        Schema::create('pf_forms', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 48);
            $t->unsignedInteger('version');
            $t->string('name', 100);
            $t->string('status', 16)->default('draft');        // draft / published
            $t->longText('form_schema')->nullable();           // FormSchemaConfig 子集
            $t->longText('field_schema');                       // PersistedFieldSchema[] 子集（P2 §3.4）
            $t->unsignedBigInteger('published_by')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            $t->unique(['code', 'version']);
        });

        Schema::create('pf_flows', function (Blueprint $t): void {
            $t->id();
            $t->string('flow_code', 48)->unique();
            $t->string('name', 100);
            $t->string('purpose', 24);
            $t->boolean('is_system_default')->default(false);   // 每个用途一个系统内置默认（种子）
            $t->string('remark', 255)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('pf_flow_versions', function (Blueprint $t): void {
            $t->id();
            $t->string('flow_code', 48);
            $t->unsignedInteger('version');
            $t->string('status', 16)->default('draft');        // draft / published / archived
            $t->boolean('stop_new')->default(false);           // 停止新建（旧版本有在途实例时用）
            $t->longText('graph_json');
            $t->longText('compiled_json')->nullable();
            $t->text('refs')->nullable();
            $t->text('settings')->nullable();                  // withdraw_rule、max_visits、max_steps
            $t->string('checksum', 64)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('published_by')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            $t->unique(['flow_code', 'version']);
            // 同一编码最多一个草稿：draft_key 草稿时 = flow_code，其余 NULL
            $t->string('draft_key', 48)->nullable()->unique();
        });

        // 角色 × 套餐（'' = 全部）× 用途 → 流程编码
        Schema::create('pf_bindings', function (Blueprint $t): void {
            $t->id();
            $t->string('role_type_code', 48);
            $t->string('plan_code', 48)->default('');
            $t->string('purpose', 24);
            $t->string('flow_code', 48);
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['role_type_code', 'plan_code', 'purpose'], 'pf_bind_uniq');
        });

        // ---------- 运行时 ----------
        Schema::create('pf_instances', function (Blueprint $t): void {
            $t->id();
            $t->string('instance_no', 32)->unique();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('applicant_user_id')->nullable();
            $t->string('started_by', 16)->default('user');     // user / system / platform
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->unsignedBigInteger('membership_id')->nullable();
            $t->string('role_type_code', 48);
            $t->string('from_plan_code', 48)->nullable();
            $t->string('to_plan_code', 48)->nullable();
            $t->string('purpose', 24);
            $t->string('flow_code', 48);
            $t->unsignedInteger('flow_version');
            $t->longText('compiled_snapshot');
            $t->longText('threshold_snapshot')->nullable();
            $t->longText('vars')->nullable();                  // apply.* 与各节点输出变量
            $t->string('status', 16);                          // draft/running/suspended/approved/rejected/withdrawn/terminated/expired/discarded
            $t->string('current_node_id', 64)->nullable();
            $t->unsignedBigInteger('current_run_id')->nullable();
            $t->string('current_actor', 2)->nullable();        // E / P / S
            $t->string('waiting_for', 16)->nullable();
            $t->unsignedInteger('step_count')->default(0);
            $t->unsignedInteger('rev')->default(0);            // 乐观锁
            $t->timestamp('started_at')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('end_reason', 255)->nullable();
            $t->timestamp('cooldown_until')->nullable();
            $t->unsignedBigInteger('reuse_from_id')->nullable();
            // 非终态时 = company:role:purpose，终态置 NULL；唯一索引实现「同时只能一个」（P2 §4.1）
            $t->string('active_key', 140)->nullable()->unique();
            // 改档位类（upgrade/downgrade/exit）非终态时 = company:tier，同一企业同时只能一个
            $t->string('tier_key', 80)->nullable()->unique();
            $t->timestamp('last_activity_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status']);
            $t->index(['purpose', 'status']);
            $t->index(['flow_code', 'status']);
        });

        Schema::create('pf_node_runs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('instance_id');
            $t->string('node_id', 64);
            $t->string('node_type', 16);
            $t->string('node_name', 100)->nullable();
            $t->unsignedInteger('attempt')->default(1);
            $t->unsignedBigInteger('prev_run_id')->nullable();
            $t->string('status', 16);                          // pending/active/waiting/completed/superseded/skipped/cancelled/timed_out/failed
            $t->string('actor', 2);
            $t->longText('data')->nullable();                  // 提交的数据（保留，退回不清）
            $t->longText('draft')->nullable();                 // 暂存
            $t->string('result', 24)->nullable();              // 出口：next/pass/reject/return/paid/timeout/fail…
            $t->text('notice')->nullable();                    // 退回原因等给企业看的提示
            $t->timestamp('entered_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamp('due_at')->nullable();
            $t->unsignedInteger('rev')->default(0);
            $t->string('branch_token', 32)->nullable();        // 预留并行分支
            $t->string('error', 500)->nullable();
            $t->timestamps();
            $t->index(['instance_id', 'node_id']);
            $t->index(['instance_id', 'status']);
        });

        Schema::create('pf_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('instance_id');
            $t->unsignedBigInteger('node_run_id');
            $t->string('assignee_type', 8);                    // post / user
            $t->unsignedBigInteger('assignee_id');
            $t->unsignedBigInteger('claimed_by')->nullable();
            $t->timestamp('claimed_at')->nullable();
            $t->unsignedInteger('seq')->default(1);
            $t->string('sign_mode', 8)->default('any');        // any / all / order
            $t->unsignedBigInteger('parent_task_id')->nullable();
            $t->string('status', 16);                          // pending / waiting / done / transferred / cancelled
            $t->string('action', 16)->nullable();              // approve / reject / return
            $t->text('comment')->nullable();
            $t->longText('data')->nullable();
            $t->unsignedBigInteger('acted_by')->nullable();
            $t->timestamp('acted_at')->nullable();
            $t->timestamp('due_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'assignee_type', 'assignee_id']);
            $t->index(['node_run_id']);
        });

        Schema::create('pf_payments', function (Blueprint $t): void {
            $t->id();
            $t->string('pay_no', 40)->unique();                // 本服务单号 = 给 billing 的幂等键
            $t->unsignedBigInteger('instance_id');
            $t->unsignedBigInteger('node_run_id');
            $t->string('node_id', 64);
            $t->unsignedBigInteger('company_id');
            $t->string('order_no', 64)->nullable()->unique();  // billing 订单号
            $t->bigInteger('amount_cents');
            $t->bigInteger('paid_cents')->default(0);
            $t->text('lines');                                 // [{kind, amount_cents, target_wallet_type?}]
            $t->string('status', 16);                          // CREATING / PENDING / PAID / CLOSED / FAILED
            $t->string('refund_policy', 16)->default('to_cash');
            $t->string('refund_status', 24)->nullable();
            // flow = 本服务直接向 billing 建的通用费用单；core = A 的身份订单（入驻 NEW / 续费 RENEW / 升级 UPGRADE），退款由 A 负责
            $t->string('source', 8)->default('flow');
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
            $t->index(['instance_id', 'node_id']);
            $t->index(['status']);
        });

        Schema::create('pf_timers', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('instance_id');
            $t->unsignedBigInteger('node_run_id')->nullable();
            $t->unsignedBigInteger('task_id')->nullable();
            $t->string('kind', 16);                            // remind / timeout / wait / pay_expire / claim_release / draft_expire
            $t->timestamp('fire_at');
            $t->timestamp('fired_at')->nullable();
            $t->timestamp('cancelled_at')->nullable();
            $t->text('payload')->nullable();
            $t->timestamps();
            $t->index(['fired_at', 'cancelled_at', 'fire_at'], 'pf_timer_due');
            $t->index(['node_run_id']);
        });

        // 只追加的审计流
        Schema::create('pf_events', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('instance_id')->nullable();
            $t->unsignedBigInteger('node_run_id')->nullable();
            $t->string('event_type', 40);
            $t->string('actor_type', 16);                      // company / platform / system
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('from_status', 16)->nullable();
            $t->string('to_status', 16)->nullable();
            $t->text('payload')->nullable();
            $t->string('reason', 500)->nullable();
            $t->string('ip', 64)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['instance_id', 'id']);
        });

        // 写接口幂等：Idempotency-Key → 首次结果
        Schema::create('pf_idempotency', function (Blueprint $t): void {
            $t->id();
            $t->string('idem_key', 160)->unique();
            $t->unsignedBigInteger('company_id')->default(0);
            $t->unsignedSmallInteger('http_status')->default(200);
            $t->longText('response')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        // 出站调用外发箱（billing 建单 / 关单 / 退款）
        Schema::create('pf_outbox', function (Blueprint $t): void {
            $t->id();
            $t->string('target', 16);                          // billing
            $t->string('method', 8);
            $t->string('path', 255);
            $t->longText('payload')->nullable();
            $t->string('idempotency_key', 120)->unique();
            $t->string('status', 16)->default('PENDING');      // PENDING / DONE / FAILED / DEAD
            $t->unsignedInteger('attempts')->default(0);
            $t->timestamp('next_at')->nullable();
            $t->string('last_error', 500)->nullable();
            $t->string('ref_type', 24)->nullable();
            $t->unsignedBigInteger('ref_id')->nullable();
            $t->longText('response')->nullable();
            $t->timestamps();
            $t->index(['status', 'next_at']);
        });

        Schema::create('pf_review_posts', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 48)->unique();
            $t->string('name', 100);
            $t->unsignedBigInteger('leader_user_id')->nullable();
            $t->string('status', 16)->default('ACTIVE');
            $t->timestamps();
        });
        Schema::create('pf_review_post_members', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('post_id');
            $t->unsignedBigInteger('user_id');
            $t->string('user_name', 64)->nullable();
            $t->timestamps();
            $t->unique(['post_id', 'user_id']);
        });

        // 平台干预（部分双人复核，P2 §4.7）
        Schema::create('pf_interventions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('instance_id');
            $t->string('op', 24);
            $t->text('params')->nullable();
            $t->string('reason', 500);
            $t->unsignedBigInteger('requested_by');
            $t->string('status', 16);                          // PENDING / EXECUTED / REJECTED / FAILED
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_comment', 500)->nullable();
            $t->text('result')->nullable();
            $t->timestamps();
            $t->index(['status']);
        });

        // ---------- 考试 / 培训（简版）----------
        Schema::create('pf_exam_banks', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 48)->unique();
            $t->string('name', 100);
            $t->timestamps();
        });
        Schema::create('pf_exam_questions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('bank_id');
            $t->string('type', 8);                             // single / multi / judge
            $t->text('stem');
            $t->text('options')->nullable();                   // [{key, text}]
            $t->text('answer');                                // ["A"] / ["A","C"] / [true]
            $t->unsignedInteger('score')->default(1);
            $t->timestamps();
            $t->index('bank_id');
        });
        Schema::create('pf_exam_papers', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 48)->unique();
            $t->string('name', 100);
            $t->text('rules');                                 // [{bank_code, count}]
            $t->unsignedInteger('pass_score');
            $t->unsignedInteger('time_limit_min')->default(60);
            $t->unsignedInteger('max_attempts')->default(3);
            $t->string('status', 16)->default('ACTIVE');
            $t->timestamps();
        });
        Schema::create('pf_exam_attempts', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('paper_id');
            $t->unsignedBigInteger('instance_id')->nullable();
            $t->unsignedBigInteger('node_run_id')->nullable();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->text('question_ids');
            $t->longText('answers')->nullable();
            $t->unsignedInteger('score')->nullable();
            $t->boolean('passed')->nullable();
            $t->timestamp('started_at');
            $t->timestamp('deadline_at');
            $t->timestamp('submitted_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'paper_id']);
        });
        Schema::create('pf_trainings', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 48)->unique();
            $t->string('name', 100);
            $t->text('items');                                 // [{id, title, url, min_seconds}]
            $t->string('status', 16)->default('ACTIVE');
            $t->timestamps();
        });
        Schema::create('pf_training_progress', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('training_id');
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->string('item_id', 48);
            $t->unsignedInteger('seconds')->default(0);
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamps();
            $t->unique(['training_id', 'company_id', 'user_id', 'item_id'], 'pf_tp_uniq');
        });
        Schema::create('pf_contract_templates', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 48)->unique();
            $t->string('name', 100);
            $t->string('file_id', 64)->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->string('status', 16)->default('ACTIVE');
            $t->timestamps();
        });

        // 平台配置操作审计（不可删）
        Schema::create('pf_audit_logs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('action', 48);
            $t->string('target_type', 32);
            $t->string('target_id', 64)->nullable();
            $t->longText('before')->nullable();
            $t->longText('after')->nullable();
            $t->string('ip', 64)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['target_type', 'target_id']);
        });
    }

    public function down(): void
    {
        foreach ([
            'pf_audit_logs', 'pf_contract_templates', 'pf_training_progress', 'pf_trainings', 'pf_exam_attempts', 'pf_exam_papers',
            'pf_exam_questions', 'pf_exam_banks', 'pf_interventions', 'pf_review_post_members', 'pf_review_posts', 'pf_outbox',
            'pf_idempotency', 'pf_events', 'pf_timers', 'pf_payments', 'pf_tasks', 'pf_node_runs', 'pf_instances', 'pf_bindings',
            'pf_flow_versions', 'pf_flows', 'pf_forms',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
