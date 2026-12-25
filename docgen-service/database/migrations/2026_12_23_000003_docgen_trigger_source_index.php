<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 原单的「关联单据」要查这张单有没有自动执行失败，每次打开详情都查：按来源记录建一个索引。
 * 规则上记一下最后保存它的人叫什么：人被移出企业以后名字就查不到了，提醒里要写清是谁离职。只加不改，可以重复跑。 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('dg_triggers', 'dg_triggers_source_idx')) {
            Schema::table('dg_triggers', fn (Blueprint $t) => $t->index(['company_id', 'source_record_id'], 'dg_triggers_source_idx'));
        }
        if (! Schema::hasColumn('dg_rules', 'owner_name')) {
            Schema::table('dg_rules', fn (Blueprint $t) => $t->string('owner_name', 60)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('dg_triggers', 'dg_triggers_source_idx')) {
            Schema::table('dg_triggers', fn (Blueprint $t) => $t->dropIndex('dg_triggers_source_idx'));
        }
        if (Schema::hasColumn('dg_rules', 'owner_name')) {
            Schema::table('dg_rules', fn (Blueprint $t) => $t->dropColumn('owner_name'));
        }
    }
};
