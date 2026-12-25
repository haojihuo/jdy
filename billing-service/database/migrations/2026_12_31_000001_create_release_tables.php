<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 到期缓冲与数据释放（契约 67 §4）。只加表，不改已有的表。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rel_rules', function (Blueprint $t): void {
            $t->id();
            $t->unsignedInteger('version')->unique();
            $t->json('config');
            $t->dateTime('effective_from');              // 只管这个时间以后到期的
            $t->string('status', 12)->default('ACTIVE'); // ACTIVE / RETIRED
            $t->unsignedBigInteger('request_id')->unique();
            $t->unsignedBigInteger('submitted_by');
            $t->unsignedBigInteger('approved_by');
            $t->string('reason', 500);
            $t->timestamps();
        });
        Schema::create('rel_cases', function (Blueprint $t): void {
            $t->id();
            $t->string('scope', 12)->default('COMPANY'); // COMPANY / LICENSE
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('license_id')->default(0);
            $t->unsignedBigInteger('system_id')->nullable();
            $t->string('edition_from', 32)->nullable();
            $t->dateTime('expired_at');
            $t->date('expired_on');                      // 北京日期
            $t->unsignedInteger('rule_version');
            $t->date('due_on');                          // 最后能用的一天（北京日期），次日冻结
            $t->dateTime('frozen_at')->nullable();
            $t->date('keep_until')->nullable();          // 留底最后一天，次日可清除
            $t->string('status', 12)->default('BUFFER'); // BUFFER / KEPT / RECOVERED / PURGING / PURGED
            $t->dateTime('paused_at')->nullable();
            $t->unsignedBigInteger('paused_by')->nullable();
            $t->string('paused_reason', 500)->nullable();
            $t->dateTime('hold_since')->nullable();
            $t->json('holds')->nullable();
            $t->boolean('manual_required')->default(false);
            $t->dateTime('recovered_at')->nullable();
            $t->unsignedBigInteger('recovered_by')->nullable();
            $t->string('recovered_kind', 24)->nullable();
            $t->json('purge_state')->nullable();
            $t->json('manifest')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['scope', 'company_id', 'license_id', 'expired_at'], 'rel_cases_once');
            $t->index(['status', 'due_on']);
            $t->index(['status', 'keep_until']);
        });
        Schema::create('rel_batches', function (Blueprint $t): void {
            $t->id();
            $t->string('batch_no', 32)->unique();
            $t->string('kind', 8);                       // FREEZE / PURGE
            $t->string('status', 12)->default('DRAFT');  // DRAFT / APPROVED / RUNNING / PAUSED / DONE / EXPIRED / CANCELLED
            $t->json('items');
            $t->string('items_hash', 64);
            $t->unsignedBigInteger('request_id')->nullable()->unique();
            $t->dateTime('approved_at')->nullable();
            $t->dateTime('auto_after')->nullable();
            $t->dateTime('expires_at')->nullable();
            $t->json('report')->nullable();
            $t->timestamps();
            $t->index(['kind', 'status']);
        });
        Schema::create('rel_notices', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('case_id')->default(0); // 到期前的提醒还没有记录 = 0
            $t->unsignedBigInteger('company_id')->index();
            $t->string('dedupe_key', 120)->unique();
            $t->string('kind', 12);                      // UPCOMING / EXPIRED / BUFFER / FROZEN / PURGE / PURGED / ACK / PHONE
            $t->integer('day_mark')->default(0);
            $t->string('channel', 8);                    // INBOX / SMS / PHONE / PAGE
            $t->unsignedBigInteger('user_id')->default(0);
            $t->string('title', 128)->default('');
            $t->string('content', 1000)->default('');
            $t->string('content_hash', 64)->default('');
            $t->string('status', 12)->default('PENDING'); // PENDING / SENT / FAILED / SKIPPED / REACHED
            $t->unsignedTinyInteger('tries')->default(0);
            $t->string('error', 190)->nullable();
            $t->dateTime('sent_at')->nullable();
            $t->timestamps();
            $t->index(['case_id', 'channel', 'status']);
            $t->index(['status', 'tries']);
        });
        Schema::create('rel_events', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('case_id')->default(0)->index();
            $t->string('action', 32);
            $t->string('from_status', 12)->nullable();
            $t->string('to_status', 12)->nullable();
            $t->json('detail')->nullable();
            $t->string('actor', 48)->default('system');
            $t->dateTime('created_at');
        });
        Schema::create('rel_runtime', function (Blueprint $t): void {
            $t->unsignedTinyInteger('id')->primary();
            $t->boolean('paused')->default(false);
            $t->unsignedBigInteger('paused_by')->nullable();
            $t->string('paused_reason', 500)->nullable();
            $t->dateTime('last_tick_at')->nullable();
            $t->string('clock_alert', 190)->nullable();
            $t->string('gateway_alert', 190)->nullable();
            $t->timestamps();
        });
        DB::table('rel_runtime')->insert(['id' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        foreach (['rel_runtime', 'rel_events', 'rel_notices', 'rel_batches', 'rel_cases', 'rel_rules'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
