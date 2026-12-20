<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 统一点数第二轮（PT 交接单 §10）：
 *  - 官网「AI 生成 SEO」单列一个动作 site_seo（1 点，和改写一段同价），site-service 改成先冻结后结算后要用；
 *  - 写明 ai_ask 包含小工具运行：每运行一次算一次，包括「上传后自动运行」、批量运行按条算、失败的那条退回。
 *  - 沙箱版（SANDBOX，委托搭建用）每月送点从 0 改成照专业版 3000：老配额模板沙箱照专业版给，
 *    委托会话的用量本来就记到付款企业，不带委托的直接操作不该一点都用不了。
 * 只补价目表里没有的动作、只改说明文字，不动已有价格。
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        if (! DB::table('point_prices')->where('action', 'site_seo')->exists()) {
            $sort = (int) DB::table('point_prices')->where('action', 'site_rewrite')->value('sort');
            DB::table('point_prices')->insert([
                'action' => 'site_seo', 'name' => 'AI 生成官网 SEO（标题、关键词、描述）', 'category' => '官网 AI', 'unit' => '次', 'points' => 1,
                'min_points' => 0, 'extra_per_chars' => 0, 'extra_points' => 0, 'extra_max' => 0, 'billable' => true, 'note' => null,
                'sort' => ($sort > 0 ? $sort : 70) + 5, 'effective_at' => $now->copy()->startOfDay()->subDay(), 'status' => 1, 'created_by' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        DB::table('point_monthly')->where('edition_code', 'SANDBOX')->where('points', 0)->update(['points' => 3000, 'updated_at' => $now]);
        DB::table('point_prices')->where('action', 'ai_ask')->where('note', '一次读写超过 1 万字的，每多 1 万字加 1 点')->update([
            'note' => '一次读写超过 1 万字的，每多 1 万字加 1 点。小工具每运行一次算一次（包括上传照片后自动运行）；批量运行按条算，失败的条数退回',
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('point_prices')->where('action', 'site_seo')->delete();
        DB::table('point_monthly')->where('edition_code', 'SANDBOX')->where('points', 3000)->update(['points' => 0]);
        DB::table('point_prices')->where('action', 'ai_ask')->where('note', 'like', '%小工具每运行一次%')->update(['note' => '一次读写超过 1 万字的，每多 1 万字加 1 点']);
    }
};
