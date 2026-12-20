<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 工作蓝图。
 *
 * 流水线里一张表单的字段一生成好就写到这里（整份蓝图的最新快照），不等整批几十张
 * 都跑完再落一个版本。读接口看到工作蓝图就优先用它，用户于是能看着表单一张张长出来。
 * 任何一个正式版本落库（BlueprintRepository::save）都会把它清掉 —— 它只是正式版本
 * 之间的「半成品」，不进版本历史。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_gen_sessions', function (Blueprint $table): void {
            $table->json('working_json')->nullable()->after('turn_json')
                ->comment('流水线进行中的工作蓝图快照；正式版本落库即清空');
        });
    }

    public function down(): void
    {
        Schema::table('ai_gen_sessions', function (Blueprint $table): void {
            $table->dropColumn('working_json');
        });
    }
};
