<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 附件按消息生效（2026-12-17 用户改契约，见 App\Domain\Attachments\AttachmentScope）。
 *
 *  - ai_gen_sessions.attach_scope_json：此刻可以交给 AI 读的附件与这件事的边界；null = 上线前的老会话，还没重算过
 *
 * 只加可空列，老数据不用回填；回退时删掉这一列即可（老代码不读它）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('ai_gen_sessions', 'attach_scope_json')) {
            return;
        }
        Schema::table('ai_gen_sessions', function (Blueprint $table) {
            $table->json('attach_scope_json')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('ai_gen_sessions', 'attach_scope_json')) {
            return;
        }
        Schema::table('ai_gen_sessions', function (Blueprint $table) {
            $table->dropColumn('attach_scope_json');
        });
    }
};
