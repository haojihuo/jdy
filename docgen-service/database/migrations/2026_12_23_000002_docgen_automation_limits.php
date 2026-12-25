<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 自动化第一期评审后补的。只加不改；每一列、每个索引单独看，做到一半断了再跑一遍就补齐。
 *   dg_triggers
 *     reason_code       被哪一道上限拦下来的（queue_full / share_rate / root_limit / depth_limit / unavailable）
 *     root_key          算在哪张最初的单子头上；root_docs 在它头上占了几张
 *     notify_progress   通知发到哪了（一次只发一批）
 *   dg_jobs.lane        0 先做（手工、审批触发）/ 1 后做（表单提交后）
 *   dg_auto_roots       每张最初的单子连锁生成了几张
 *   dg_event_cursors    gap_from / gap_to 自动化最近一次关掉的那段时间
 */
return new class extends Migration
{
    public function up(): void
    {
        $columns = [
            'dg_triggers' => [
                'reason_code' => fn (Blueprint $t) => $t->string('reason_code', 32)->nullable(),
                'root_key' => fn (Blueprint $t) => $t->string('root_key', 64)->nullable(),
                'root_docs' => fn (Blueprint $t) => $t->unsignedInteger('root_docs')->default(0),
                'notify_progress' => fn (Blueprint $t) => $t->text('notify_progress')->nullable(),
            ],
            'dg_jobs' => ['lane' => fn (Blueprint $t) => $t->unsignedTinyInteger('lane')->default(0)],
            'dg_event_cursors' => [
                'gap_from' => fn (Blueprint $t) => $t->timestamp('gap_from')->nullable(),
                'gap_to' => fn (Blueprint $t) => $t->timestamp('gap_to')->nullable(),
            ],
        ];
        foreach ($columns as $table => $adds) {
            foreach ($adds as $name => $add) {
                if (! Schema::hasColumn($table, $name)) {
                    Schema::table($table, function (Blueprint $t) use ($add): void {
                        $add($t);
                    });
                }
            }
        }
        if (! Schema::hasTable('dg_auto_roots')) {
            Schema::create('dg_auto_roots', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id');
                $t->string('root_key', 64);
                $t->unsignedInteger('docs')->default(0);
                $t->timestamps();
                $t->unique(['company_id', 'root_key'], 'dg_auto_roots_unique');
            });
        }
        $indexes = [
            'dg_triggers' => [
                // 认领：类别 → 企业轮流 → 先来的先做；数一家企业排着多少条也用它
                'dg_triggers_turn_idx' => ['status', 'kind', 'company_id', 'id'],
                // 数分享链接一小时触发了几次
                'dg_triggers_share_idx' => ['company_id', 'rule_id', 'source', 'ended_at'],
            ],
            'dg_jobs' => ['dg_jobs_turn_idx' => ['status', 'lane', 'company_id', 'id']],
        ];
        foreach ($indexes as $table => $adds) {
            foreach ($adds as $name => $cols) {
                if (! Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $t) => $t->index($cols, $name));
                }
            }
        }
        // 上一份迁移做到一半断过的话，防重复的唯一索引会缺：在这里补
        if (! Schema::hasIndex('dg_triggers', 'dg_triggers_event_unique')) {
            Schema::table('dg_triggers', fn (Blueprint $t) => $t->unique(['company_id', 'rule_id', 'kind', 'event_key'], 'dg_triggers_event_unique'));
        }
    }

    public function down(): void
    {
        foreach (['dg_triggers' => ['dg_triggers_turn_idx', 'dg_triggers_share_idx'], 'dg_jobs' => ['dg_jobs_turn_idx']] as $table => $names) {
            foreach ($names as $name) {
                if (Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
                }
            }
        }
        Schema::dropIfExists('dg_auto_roots');
        foreach (['dg_triggers' => ['reason_code', 'root_key', 'root_docs', 'notify_progress'], 'dg_jobs' => ['lane'], 'dg_event_cursors' => ['gap_from', 'gap_to']] as $table => $cols) {
            if (Schema::hasTable($table) && Schema::hasColumns($table, $cols)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($cols));
            }
        }
    }
};
