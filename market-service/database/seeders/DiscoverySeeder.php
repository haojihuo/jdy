<?php

namespace Database\Seeders;

use App\Modules\Discovery\Services\DiscoverySettings;
use App\Modules\Discovery\Support\Text;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * MB · Discovery 种子（契约 §4.1）：常用业务同义词（M3 §7 举例「隐患 / 风险点」「点检 / 巡检」）+ 默认排序权重。
 * insertOrIgnore：重复执行不覆盖运营已改的同义词与权重。
 */
final class DiscoverySeeder extends Seeder
{
    private const SYNONYMS = [
        '隐患' => ['风险点', '危险源'],
        '巡检' => ['点检', '巡查'],
        '进销存' => ['库存管理', '出入库'],
        '报销' => ['费用报销', '差旅报销'],
        '考勤' => ['打卡', '出勤'],
        '客户管理' => ['crm', '客户关系'],
        '设备' => ['资产', '设施'],
        '合同' => ['协议'],
        '工单' => ['派工单', '维修单'],
        '审批' => ['流程', '签批'],
        '质检' => ['质量检验', '品检'],
        '招聘' => ['人才招聘', '面试'],
    ];

    public function run(): void
    {
        foreach (self::SYNONYMS as $term => $syn) {
            DB::table('mks_synonyms')->insertOrIgnore(['term' => Text::norm($term), 'synonyms' => json_encode($syn, JSON_UNESCAPED_UNICODE), 'updated_by' => 0,
                'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('mks_settings')->insertOrIgnore(['key' => 'rank_weights', 'value' => json_encode(DiscoverySettings::WEIGHTS), 'updated_by' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }
}
