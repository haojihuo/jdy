<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** MA · Core：事件、外发箱、双人审核、审计、设置、通知、待办、序号（契约 §4.1 mkt_ 前缀） */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mkt_events', function (Blueprint $t) {
            $t->id();
            $t->string('event_uid', 128)->unique();   // 幂等：同一 uid 只处理一次
            $t->string('type', 64)->index();
            $t->string('source', 48)->default('market-service');
            $t->longText('payload')->nullable();
            $t->string('status', 16)->default('DONE'); // DONE / FAILED（监听器出错，market:outbox 重派）
            $t->text('error')->nullable();
            $t->unsignedInteger('tries')->default(0);
            $t->timestamp('occurred_at')->nullable();
            $t->timestamps();
        });
        Schema::create('mkt_outbox', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 48);
            $t->string('dedupe_key', 160)->unique();
            $t->longText('payload')->nullable();
            $t->string('status', 16)->default('PENDING')->index(); // PENDING / DONE / FAILED
            $t->unsignedInteger('tries')->default(0);
            $t->timestamp('next_at')->nullable()->index();
            $t->text('error')->nullable();
            $t->timestamps();
        });
        Schema::create('mkt_dual_reviews', function (Blueprint $t) {
            $t->id();
            $t->string('action', 48);
            $t->string('target_type', 32);
            $t->string('target_id', 64);
            $t->longText('payload')->nullable();
            $t->string('reason', 500);
            $t->unsignedBigInteger('requested_by')->default(0);
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->string('status', 16)->default('PENDING')->index(); // PENDING / EXECUTED / FAILED / REJECTED
            $t->unsignedTinyInteger('open_key')->nullable();       // 待审时 = 1，处理后置空：同一对象同一动作同时只能有一张待审单
            $t->longText('result')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
            $t->unique(['action', 'target_type', 'target_id', 'open_key'], 'mkt_dual_reviews_open');
        });
        Schema::create('mkt_audit_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('actor_user_id')->default(0);
            $t->unsignedBigInteger('actor_company_id')->default(0);
            $t->string('action', 64)->index();
            $t->string('target_type', 32)->nullable();
            $t->string('target_id', 64)->nullable();
            $t->string('reason', 500)->nullable();
            $t->longText('before')->nullable();
            $t->longText('after')->nullable();
            $t->string('ip', 64)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['target_type', 'target_id']);
        });
        Schema::create('mkt_settings', function (Blueprint $t) {
            $t->string('key', 64)->primary();
            $t->longText('value')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('mkt_notifications', function (Blueprint $t) {
            $t->id();
            $t->string('event', 64);
            $t->string('channel', 16)->default('inbox');
            $t->unsignedBigInteger('company_id')->default(0)->index();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('role', 32)->nullable();
            $t->string('title', 255);
            $t->text('content')->nullable();
            $t->string('link', 255)->nullable();
            $t->string('ref', 128)->nullable();
            $t->string('status', 16)->default('PENDING')->index(); // PENDING / SENT / NOT_SENT / FAILED
            $t->string('reason', 64)->nullable();
            $t->unsignedInteger('tries')->default(0);
            $t->text('error')->nullable();
            $t->timestamp('next_at')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
        });
        Schema::create('mkt_todos', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 48);
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('title', 255);
            $t->string('link', 255);
            $t->string('ref_key', 128)->nullable()->unique();
            $t->string('status', 16)->default('OPEN');
            $t->timestamp('due_at')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
        });
        Schema::create('mkt_sequences', function (Blueprint $t) {
            $t->string('name', 32)->primary();
            $t->string('day', 8);
            $t->unsignedBigInteger('value')->default(0);
        });
    }

    public function down(): void
    {
        foreach (['mkt_sequences', 'mkt_todos', 'mkt_notifications', 'mkt_settings', 'mkt_audit_logs', 'mkt_dual_reviews', 'mkt_outbox', 'mkt_events'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
