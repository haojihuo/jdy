<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 区分「发给模型的提示词」和「用户真的说出来的话」。
 *
 * ai_gen_messages 里 role=user 的行原本有两种来源：GenerationRunner 记下的整段
 * 阶段提示词（几千字），和工作台对话流要显示的那一句话。以前靠长度猜（超过 400
 * 字算提示词），结果用户一次性写长一点的需求就会在对话里凭空消失。
 */
return new class extends Migration
{
    /** 回填时沿用旧的长度判据，保持历史会话的对话流和升级前一模一样 */
    private const LEGACY_MAX_CHARS = 400;

    public function up(): void
    {
        Schema::table('ai_gen_messages', function (Blueprint $table): void {
            $table->boolean('is_conversation')->default(false)->after('role')
                ->comment('true = 对话流里要显示给用户的消息，false = 提示词与模型原始输出');

            $table->index(['session_id', 'is_conversation'], 'idx_agm_session_conversation');
        });

        // AI 给用户的回复一直都记成 system，整类都是对话
        DB::table('ai_gen_messages')->where('role', 'system')->update(['is_conversation' => true]);

        $short = [];

        DB::table('ai_gen_messages')
            ->select('id', 'content')
            ->where('role', 'user')
            ->orderBy('id')
            ->each(function (object $row) use (&$short): void {
                if (mb_strlen((string) $row->content) <= self::LEGACY_MAX_CHARS) {
                    $short[] = $row->id;
                }
            });

        foreach (array_chunk($short, 500) as $ids) {
            DB::table('ai_gen_messages')->whereIn('id', $ids)->update(['is_conversation' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('ai_gen_messages', function (Blueprint $table): void {
            $table->dropIndex('idx_agm_session_conversation');
            $table->dropColumn('is_conversation');
        });
    }
};
