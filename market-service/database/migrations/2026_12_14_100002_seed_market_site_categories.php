<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Q1 · 官网相关类目（契约 29 J1，幂等，按 code 覆盖名称、不动已有 id）：
 *   后台 back.site_item  官网主题与区块（TEMPLATE site_theme / site_section，税目 SOFTWARE）
 *   后台 back.site_build 官网建设（SERVICE：代建 / 代运维，税目 IT_SERVICE；Q3 的里程碑模板按这个类目认）
 *   前台 front.website → front.website.theme 主题 / front.website.section 区块 / front.website.build 官网代建
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $put = static function (string $code, array $row) use ($now): int {
            $id = DB::table('mkt_categories')->where('code', $code)->value('id');
            if ($id) {
                DB::table('mkt_categories')->where('id', $id)->update(['name' => $row['name'], 'updated_at' => $now]);

                return (int) $id;
            }

            return (int) DB::table('mkt_categories')->insertGetId($row + ['code' => $code, 'status' => 'ACTIVE', 'created_at' => $now, 'updated_at' => $now]);
        };
        $sort = (int) DB::table('mkt_categories')->where('kind', 'BACK')->whereNull('parent_id')->max('sort');
        $put('back.site_item', ['kind' => 'BACK', 'parent_id' => null, 'name' => '官网主题与区块', 'tax_code' => 'SOFTWARE', 'sort' => $sort + 1]);
        $put('back.site_build', ['kind' => 'BACK', 'parent_id' => null, 'name' => '官网建设', 'tax_code' => 'IT_SERVICE', 'sort' => $sort + 2]);
        $fsort = (int) DB::table('mkt_categories')->where('kind', 'FRONT')->whereNull('parent_id')->max('sort');
        $root = $put('front.website', ['kind' => 'FRONT', 'parent_id' => null, 'name' => '企业官网', 'sort' => $fsort + 1]);
        $put('front.website.theme', ['kind' => 'FRONT', 'parent_id' => $root, 'name' => '官网主题', 'sort' => 0]);
        $put('front.website.section', ['kind' => 'FRONT', 'parent_id' => $root, 'name' => '官网区块', 'sort' => 1]);
        $put('front.website.build', ['kind' => 'FRONT', 'parent_id' => $root, 'name' => '官网代建与代运维', 'sort' => 2]);
    }

    public function down(): void
    {
        // 类目可能已被商品引用：只停用，不删
        DB::table('mkt_categories')->whereIn('code', ['back.site_item', 'back.site_build', 'front.website', 'front.website.theme', 'front.website.section', 'front.website.build'])
            ->update(['status' => 'DISABLED', 'updated_at' => now()]);
    }
};
