<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * dg_triggers.finisher_id：来源单据的审批流程最后是谁办的（平台用户号，审批服务回的）。
 * 规则里的「实际办理人」靠它从办理人名单里认出那个人；0 = 不知道（旧数据，或审批服务没回）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('dg_triggers', 'finisher_id')) {
            return;
        }
        Schema::table('dg_triggers', function (Blueprint $table) {
            $table->unsignedBigInteger('finisher_id')->default(0)->after('initiator_id');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('dg_triggers', 'finisher_id')) {
            Schema::table('dg_triggers', function (Blueprint $table) {
                $table->dropColumn('finisher_id');
            });
        }
    }
};
