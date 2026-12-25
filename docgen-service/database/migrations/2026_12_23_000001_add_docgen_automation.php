<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 自动化第一期（普通表单首次提交后自动生成单据、发通知）。只加不改。
 *   dg_triggers
 *     kind / event_key   这条触发是什么事件：flow 审批结束（老数据都是它，event_key 空）/ submitted 首次提交（event_key = 记录号）；
 *                        「企业 + 规则 + kind + event_key」唯一，同一张单对同一条规则只触发一次。以后加别的事件只加 kind 的取值。
 *     source             从哪来的（user / share / docgen / recovered），给执行记录看
 *     stage              做到哪一步：generate 生成单据 / notify 发通知
 *     notify_*           通知发了没有、发给几个人、说明
 *   dg_event_cursors     每家企业的提交记录取到哪了
 */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL 的加列、加索引不能整体回滚：一项一项看，断在中间再跑一遍能补齐
        foreach ([
            'kind' => fn (Blueprint $t) => $t->string('kind', 16)->default('flow'),
            'event_key' => fn (Blueprint $t) => $t->string('event_key', 64)->nullable(),
            'source' => fn (Blueprint $t) => $t->string('source', 16)->nullable(),
            'stage' => fn (Blueprint $t) => $t->string('stage', 16)->default('generate'),
            'notify_status' => fn (Blueprint $t) => $t->string('notify_status', 16)->nullable(),
            'notify_count' => fn (Blueprint $t) => $t->unsignedInteger('notify_count')->default(0),
            'notify_note' => fn (Blueprint $t) => $t->string('notify_note', 200)->nullable(),
        ] as $name => $add) {
            if (! Schema::hasColumn('dg_triggers', $name)) {
                Schema::table('dg_triggers', function (Blueprint $t) use ($add): void {
                    $add($t);
                });
            }
        }
        if (! Schema::hasIndex('dg_triggers', 'dg_triggers_event_unique')) {
            Schema::table('dg_triggers', fn (Blueprint $t) => $t->unique(['company_id', 'rule_id', 'kind', 'event_key'], 'dg_triggers_event_unique'));
        }
        if (! Schema::hasTable('dg_event_cursors')) {
            Schema::create('dg_event_cursors', function (Blueprint $table) {
                $table->unsignedBigInteger('company_id')->primary();
                $table->unsignedBigInteger('after_id')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dg_event_cursors');
        if (Schema::hasColumn('dg_triggers', 'kind')) {
            Schema::table('dg_triggers', function (Blueprint $table) {
                $table->dropUnique('dg_triggers_event_unique');
                $table->dropColumn(['kind', 'event_key', 'source', 'stage', 'notify_status', 'notify_count', 'notify_note']);
            });
        }
    }
};
