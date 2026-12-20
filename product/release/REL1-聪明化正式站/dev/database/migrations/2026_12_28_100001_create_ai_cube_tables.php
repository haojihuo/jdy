<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 契约 37 第 6.2 节：AI 鼠标搭建。只新增表，不改旧表；回退就是删掉这些表。
 * 会话和系统的关系只记在 ai_cube_bindings，不写 ai_gen_sessions.target_system_app_id（写了系统会从「CUBE系统设置」消失）。
 */
// 放 JSON 的列故意用 longText，不用 json 类型：MySQL 的 json 会重排对象里键的先后，
// 排步骤时拿「存下的」和「要做的」比，先后变了就当成没设过，同一张表单会被反复打开重存（真 HTTP 走查抓到过）。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_cube_systems', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('system_app_id');
            $t->string('lease_hash', 64)->nullable();
            $t->unsignedInteger('lease_epoch')->default(0);
            $t->unsignedBigInteger('lease_user_id')->nullable();
            $t->string('lease_user_name', 100)->nullable();
            $t->string('lease_tab', 64)->nullable();
            $t->dateTime('lease_expires_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'system_app_id'], 'uq_ai_cube_systems');
        });

        Schema::create('ai_cube_bindings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('session_id');
            $t->unsignedBigInteger('system_app_id');
            $t->unsignedBigInteger('bound_by');
            $t->timestamps();
            $t->unique('session_id', 'uq_ai_cube_bindings_session');
            $t->unique(['company_id', 'system_app_id'], 'uq_ai_cube_bindings_system');
        });

        Schema::create('ai_cube_runs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('system_app_id');
            $t->unsignedBigInteger('session_id');
            $t->unsignedBigInteger('user_id');
            $t->string('client_id', 64);
            $t->string('status', 16)->default('planning');
            $t->string('pause_reason', 16)->nullable();
            $t->string('pause_text', 300)->nullable();
            $t->unsignedInteger('plan_version')->default(1);
            $t->boolean('plan_complete')->default(false);
            $t->string('speed', 8)->default('normal');
            $t->unsignedTinyInteger('free_replans')->default(0);
            $t->longText('checklist_json')->nullable();
            $t->dateTime('started_at')->nullable();
            $t->dateTime('finished_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'system_app_id', 'client_id'], 'uq_ai_cube_runs_client');
            $t->index(['company_id', 'system_app_id', 'status'], 'ix_ai_cube_runs_system');
        });

        Schema::create('ai_cube_batches', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('run_id');
            $t->unsignedInteger('seq');
            $t->string('ref', 100);
            $t->unsignedInteger('plan_version')->default(1);
            $t->string('kind', 16);
            $t->string('title', 120);
            $t->string('pace', 8)->default('normal');
            $t->string('status', 16)->default('pending');
            $t->longText('target_json');
            $t->longText('depends_json')->nullable();
            $t->longText('base_json')->nullable();
            $t->longText('fields_json')->nullable();
            $t->longText('refs_json')->nullable();
            $t->longText('written_json')->nullable();
            $t->unsignedInteger('claimed_epoch')->default(0);
            $t->unsignedTinyInteger('failures')->default(0);
            $t->string('error', 300)->nullable();
            $t->timestamps();
            $t->unique(['run_id', 'seq'], 'uq_ai_cube_batches_seq');
            $t->unique(['run_id', 'ref'], 'uq_ai_cube_batches_ref');
            $t->index(['run_id', 'status'], 'ix_ai_cube_batches_status');
        });

        Schema::create('ai_cube_steps', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('run_id');
            $t->unsignedBigInteger('batch_id');
            $t->string('uid', 48);
            $t->unsignedInteger('seq');
            $t->unsignedInteger('plan_version')->default(1);
            $t->string('action', 40);
            $t->longText('params_json');
            $t->boolean('writes')->default(false);
            $t->string('risk', 8)->default('normal');
            $t->string('say', 120);
            $t->string('why', 200)->nullable();
            $t->longText('rule_json')->nullable();
            $t->string('status', 16)->default('pending');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->longText('receipt_json')->nullable();
            $t->longText('evidence_json')->nullable();
            $t->string('request_id', 64)->nullable();
            $t->unsignedBigInteger('actor_user_id')->nullable();
            $t->dateTime('done_at')->nullable();
            $t->timestamps();
            $t->unique(['run_id', 'uid'], 'uq_ai_cube_steps_uid');
            $t->index(['batch_id', 'seq'], 'ix_ai_cube_steps_batch');
            $t->index('created_at', 'ix_ai_cube_steps_created');
        });

        Schema::create('ai_cube_objects', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('system_app_id');
            $t->unsignedBigInteger('session_id');
            $t->string('kind', 12);
            $t->string('obj_key', 100);
            $t->string('name', 120)->nullable();
            $t->unsignedBigInteger('real_id')->nullable();
            $t->unsignedInteger('generation')->default(1);
            $t->string('origin', 8)->default('ai');
            $t->longText('fields_json')->nullable();
            $t->unsignedBigInteger('version_id')->nullable();
            $t->string('version_mark', 40)->nullable();
            $t->string('fingerprint', 64)->nullable();
            $t->boolean('removed')->default(false);
            $t->boolean('withdrawn')->default(false);
            $t->timestamps();
            $t->unique(['session_id', 'kind', 'obj_key'], 'uq_ai_cube_objects');
            $t->index(['company_id', 'system_app_id'], 'ix_ai_cube_objects_system');
        });

        Schema::create('ai_cube_tickets', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('run_id');
            $t->unsignedBigInteger('step_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedInteger('epoch');
            $t->string('hash', 64);
            $t->longText('ops_json');
            $t->longText('used_json')->nullable();
            $t->dateTime('expires_at');
            $t->timestamps();
            $t->index('step_id', 'ix_ai_cube_tickets_step');
            $t->index('created_at', 'ix_ai_cube_tickets_created');
        });

        Schema::create('ai_cube_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('run_id');
            $t->string('type', 32);
            $t->longText('data_json')->nullable();
            $t->dateTime('created_at');
            $t->index(['run_id', 'id'], 'ix_ai_cube_events_run');
            $t->index('created_at', 'ix_ai_cube_events_created');
        });
    }

    public function down(): void
    {
        foreach (['events', 'tickets', 'objects', 'steps', 'batches', 'runs', 'bindings', 'systems'] as $name) {
            Schema::dropIfExists('ai_cube_'.$name);
        }
    }
};
