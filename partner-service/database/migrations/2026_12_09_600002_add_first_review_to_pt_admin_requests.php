<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * XB2（RB2 P1-4）：系统发起（requested_by = 0）的资金类审核单要两位不同的审核人批准——
 * 第一位批准时只记 first_reviewed_by / first_reviewed_at（单子仍是 PENDING），第二位（≠ 第一位）批准才执行。
 * 只加两个可空列，不动已有数据。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pt_admin_requests', function (Blueprint $t) {
            $t->unsignedBigInteger('first_reviewed_by')->nullable()->after('requested_by');
            $t->timestamp('first_reviewed_at')->nullable()->after('first_reviewed_by');
        });
    }

    public function down(): void
    {
        Schema::table('pt_admin_requests', function (Blueprint $t) {
            $t->dropColumn(['first_reviewed_by', 'first_reviewed_at']);
        });
    }
};
