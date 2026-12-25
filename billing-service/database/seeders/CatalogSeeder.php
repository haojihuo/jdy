<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * 目录种子（契约 §3、§4）：版本、配额 v1、计量项（enforce 全部 true，D10）、功能开关、价格、资源包。
 *
 * 幂等：只补缺的行，已有的行一律不动——种子跑完以后平台可以在后台改名称、单价、价格、enforce，
 * 重跑部署脚本不能把这些改动冲掉。配额模板按 (版本, 模板号, 计量项) 唯一，同样只补缺。
 *
 * 执行：php artisan db:seed --class=Database\\Seeders\\CatalogSeeder --force
 */
class CatalogSeeder extends Seeder
{
    /** 版本顺序和下面配额数组的列顺序一致 */
    public const EDITIONS = ['FREE', 'BASIC', 'PRO', 'FLAGSHIP', 'INTERNAL'];

    /** 语音转文字资源包：[编码, 名称, 计量项, 数量, 价格（分）, 有效期]。已经装好的环境由迁移 add_asr_minutes_meter 补 */
    public const ASR_PACK = ['PACK_ASR_300', '语音转文字包 300 分钟', 'asr_minutes', 300, 2900, 'PLAN'];

    /**
     * key => [名称, 类型, 单位, 执行方, [FREE, BASIC, PRO, FLAGSHIP, INTERNAL], 超额单价（微元）, 越小越好]
     *
     * @return array<string, array{0:string,1:string,2:string,3:string,4:list<int>,5:int,6:bool}>
     */
    public static function meters(): array
    {
        return [
            'ai_points' => ['算力点', 'FLOW', '点', 'ai-service,page-service', [200, 2000, 10000, 50000, -1], 50000, false],
            'page_assist_runs' => ['页面助手运行', 'FLOW', '次', 'page-service', [0, 50, 300, -1, -1], 2000000, false],
            'screenshots' => ['截图', 'FLOW', '张', 'page-service', [0, 200, 2000, 10000, -1], 50000, false],
            'page_builds' => ['页面编译 / 发布', 'FLOW', '次', 'page-service', [50, 1000, 10000, -1, -1], 10000, false],
            'ai_vision_images' => ['AI 看图', 'FLOW', '张', 'ai-service', [20, 200, 2000, 10000, -1], 100000, false],
            'ocr_calls' => ['文字识别', 'FLOW', '次', 'ai-service', [0, 200, 2000, 10000, -1], 50000, false],
            // 语音转文字（表单输入框的「语音输入」）：按识别的语音时长累计，不满一分钟的零头留到下次接着累计
            'asr_minutes' => ['语音转文字', 'FLOW', '分钟', 'ai-service', [10, 120, 600, 3000, -1], 100000, false],
            'ai_concurrent_runs' => ['同时运行的 AI 生成任务', 'RATE', '个', 'ai-service,page-service', [1, 2, 5, 10, -1], 0, false],
            'ai_run_max_points' => ['单次 AI 任务最多消耗', 'CAP', '点', 'ai-service,page-service', [50, 300, 1500, 5000, -1], 0, false],
            'max_employees' => ['成员', 'STOCK', '人', 'company-service', [5, 20, 50, 100, -1], 0, false],
            'max_admins' => ['管理员', 'STOCK', '人', 'company-service', [1, 3, 10, 50, -1], 0, false],
            'max_super_admins' => ['超级管理员', 'STOCK', '人', 'company-service', [1, 1, 2, 5, -1], 0, false],
            'max_cube_systems' => ['系统', 'STOCK', '个', 'company-service,ai-service', [2, 10, 30, 50, -1], 0, false],
            'max_custom_pages' => ['自定义页面', 'STOCK', '个', 'page-service', [3, 20, 100, 500, -1], 0, false],
            'max_forms_per_system' => ['单系统表单数', 'CAP', '个', 'forms-service', [15, 30, 100, -1, -1], 0, false],
            'max_records' => ['记录数', 'STOCK', '条', 'forms-service', [5000, 100000, 500000, 1000000, -1], 0, false],
            'storage_mb' => ['存储', 'STOCK', 'MB', 'oss-service,survey-service,page-service,docgen-service,weboffice-service', [1024, 5120, 20480, 51200, -1], 0, false],
            'single_file_mb' => ['单文件大小', 'CAP', 'MB', 'oss-service', [20, 50, 200, 1024, -1], 0, false],
            'data_factory_cards' => ['数据工厂卡片', 'STOCK', '个', 'datafactory-service', [2, 10, 50, -1, -1], 0, false],
            // 应用商店用量自检：免费版的数刚好装得下「隐患随手拍」；已经装好的环境由迁移 add_store_usage_meters 和 billing:store-fit 补
            'max_docgen_rules' => ['自动生成规则', 'STOCK', '条', 'docgen-service', [21, 100, 200, -1, -1], 0, false],
            'max_reports' => ['报表', 'STOCK', '张', 'company-service', [1, 20, 100, -1, -1], 0, false],
            'df_runs' => ['数据工厂运行', 'FLOW', '次', 'datafactory-service', [100, 3000, 30000, -1, -1], 10000, false],
            'df_min_schedule_minutes' => ['定时最短间隔', 'CAP', '分钟', 'datafactory-service', [60, 30, 10, 5, 1], 0, true],
            'docgen_docs' => ['单据生成', 'FLOW', '份', 'docgen-service', [20, 500, 5000, -1, -1], 50000, false],
            'max_surveys' => ['问卷', 'STOCK', '份', 'survey-service', [3, 20, -1, -1, -1], 0, false],
            'survey_responses' => ['问卷答卷', 'FLOW', '份', 'survey-service', [100, 2000, 20000, -1, -1], 10000, false],
            'sms' => ['短信', 'FLOW', '条', 'users-service,crontab', [0, 100, 1000, 5000, -1], 60000, false],
            'wps_sessions' => ['在线文档打开', 'FLOW', '次', 'weboffice-service', [0, 200, 2000, 10000, -1], 200000, false],
            'wps_concurrency' => ['在线文档同时编辑', 'RATE', '个', 'weboffice-service', [0, 2, 10, 50, -1], 0, false],
            'crontab_tasks' => ['定时消息任务', 'STOCK', '个', 'crontab', [2, 20, 200, -1, -1], 0, false],
            'messages' => ['消息推送', 'FLOW', '条', 'crontab', [500, 10000, 100000, -1, -1], 2000, false],
            // 预留：开放 API 还不存在，只建目录，不接
            'api_calls' => ['开放 API 调用', 'FLOW', '次', '', [0, 0, 100000, 1000000, -1], 0, false],
            // 合作伙伴体系（契约 product/13 Z7 / H9）：企业每周最多收几条服务商邀约，0 = 不接受；partner-service 读权益快照判断
            'partner_outreach_weekly' => ['每周可收服务商邀约', 'CAP', '条/周', 'partner-service', [3, 10, 20, 30, -1], 0, false],
            // 低代码第四波 Z1：表单 Excel 导入导出（forms-service 执行；导入按「新增 + 更新」的行数记月度用量，导出按单次行数封顶，硬上限另有 10000）
            'form_import_rows' => ['表单导入行数', 'FLOW', '行', 'forms-service', [0, 20000, 200000, -1, -1], 0, false],
            'form_export_max_rows' => ['单次导出最多行数', 'CAP', '行', 'forms-service', [1000, 5000, 10000, 10000, 10000], 0, false],
        ];
    }

    /**
     * 功能开关：key => [名称, 路由前缀 / 菜单, [FREE, BASIC, PRO, FLAGSHIP, INTERNAL]]
     *
     * @return array<string, array{0:string,1:string,2:list<int>}>
     */
    public static function features(): array
    {
        return [
            'f_ai_studio' => ['AI 生成系统', '/api/v1/ai-generator/systems* 写操作；ai-studio', [1, 1, 1, 1, 1]],
            'f_ai_insight' => ['AI 问数', '/api/v1/ai-generator/insight*；ai-insight', [1, 1, 1, 1, 1]],
            'f_ai_tools' => ['AI 小工具', '/api/v1/ai-generator/tools*；ai-tools', [1, 1, 1, 1, 1]],
            'f_custom_page' => ['自定义页面', '/api/v1/pages* 写操作', [1, 1, 1, 1, 1]],
            'f_page_assist' => ['页面助手', '/api/v1/pages/*/assistant*', [0, 1, 1, 1, 1]],
            'f_data_factory' => ['数据工厂', '/api/v1/data-factory* 写操作；basic-settings_data-factory', [1, 1, 1, 1, 1]],
            'f_df_external' => ['外部数据源', '数据工厂里连接外部数据库、上传文件建数据集（datafactory-service 自己拦）', [0, 1, 1, 1, 1]],
            'f_docgen' => ['单据生成', '/api/v1/docgen* 写操作', [1, 1, 1, 1, 1]],
            'f_docgen_custom' => ['自建生成规则', '新建生成规则（docgen-service 自己拦）；关着时只能运行和修改应用自带的规则', [0, 1, 1, 1, 1]],
            'f_weboffice' => ['在线文档', '/api/v1/weboffice*', [0, 0, 1, 1, 1]],
            'f_survey' => ['问卷', '/api/v1/survey/*（不含 /survey-public/*）；survey', [1, 1, 1, 1, 1]],
            'f_message_push' => ['消息推送', '消息中心写操作；message-service', [0, 1, 1, 1, 1]],
            'f_print_designer' => ['打印模板设计', '打印模板写操作', [0, 1, 1, 1, 1]],
            'f_overage' => ['允许「余额续用」', 'billing 自己用', [0, 0, 1, 1, 1]],
            'f_form_import' => ['表单 Excel 导入', '/api/v1/forms/instances/import/*（forms-service 自己拦）', [0, 1, 1, 1, 1]],
            'f_form_export' => ['表单 Excel 导出', '/api/v1/forms/instances/export（forms-service 自己拦）', [1, 1, 1, 1, 1]],
            'f_website' => ['企业官网', '/api/v1/website/* 写操作（site-service 自己拦）；website', [0, 0, 1, 1, 1]],
        ];
    }

    public function run(): void
    {
        $now = now();

        DB::transaction(function () use ($now): void {
            $editions = [
                ['FREE', '企业免费版', 0, false, false, 10, '注册即送，长期有效；含自定义表单、审批和基础统计'],
                ['BASIC', '企业基础版', 1, true, false, 20, '部门级应用，含数据工厂、单据生成与消息推送'],
                ['PRO', '企业专业版', 2, true, true, 30, '企业级规模，含在线文档、余额续用；可试用 14 天（每家一次）'],
                ['FLAGSHIP', '企业高阶版', 3, true, false, 40, '更大容量：100 个席位、50 个应用、50GB 存储'],
                ['INTERNAL', '内部无限版', 99, false, false, 90, '不对外售卖，平台指派；全部不限、永不过期'],
                // 合作伙伴委托用的沙箱企业（契约 product/13 H8）：不售卖、不跑生命周期、不回写上游；存量类配额另有硬上限（config billing.sandbox_quotas）
                ['SANDBOX', '沙箱版', 98, false, false, 95, '委托搭建用的沙箱企业，不对外售卖；流量类用量改记到付款企业'],
            ];
            foreach ($editions as [$code, $name, $rank, $sellable, $trial, $sort, $desc]) {
                $this->insertMissing('editions', ['code' => $code], [
                    'name' => $name, 'rank' => $rank, 'sellable' => $sellable, 'trial_allowed' => $trial,
                    'version' => 1, 'status' => 1, 'sort' => $sort, 'description' => $desc,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $sort = 0;
            foreach (self::meters() as $key => [$name, $type, $unit, $executors, $limits, $price, $reverse]) {
                $sort += 10;
                $this->insertMissing('meters', ['key' => $key], [
                    'name' => $name, 'type' => $type, 'unit' => $unit, 'unit_price_micros' => $price,
                    'unit_cost_micros' => 0, 'enforce' => true, 'reverse' => $reverse,
                    'executors' => $executors, 'sort' => $sort, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->seedQuotas($key, $limits, $now);
            }
            foreach (self::features() as $key => [$name, $hint, $values]) {
                $sort += 10;
                $this->insertMissing('meters', ['key' => $key], [
                    'name' => $name, 'type' => 'FEATURE', 'unit' => '', 'unit_price_micros' => 0,
                    'unit_cost_micros' => 0, 'enforce' => true, 'reverse' => false,
                    'executors' => 'gateway', 'route_hint' => $hint, 'sort' => $sort,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->seedQuotas($key, $values, $now);
            }

            $this->seedSandboxQuotas($now);
            $this->backfillLaterQuotaVersions($now);

            // 2026-12-23 起只按年卖；月付保留价格行但下架（最后一列 = 是否在售）
            $skus = [
                ['BASIC_MONTH', 'BASIC', 'MONTH', 1, 39900, 0],
                ['BASIC_YEAR', 'BASIC', 'YEAR', 12, 198000, 1],
                ['PRO_MONTH', 'PRO', 'MONTH', 1, 99900, 0],
                ['PRO_YEAR', 'PRO', 'YEAR', 12, 580000, 1],
                ['FLAGSHIP_YEAR', 'FLAGSHIP', 'YEAR', 12, 980000, 1],
            ];
            foreach ($skus as [$code, $edition, $cycle, $months, $price, $onSale]) {
                $this->insertMissing('skus', ['code' => $code], [
                    'edition_code' => $edition, 'cycle' => $cycle, 'months' => $months, 'price_cents' => $price,
                    'status' => $onSale, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $packs = [
                ['PACK_AI_5K', '算力点包 5000', 'ai_points', 5000, 19900, '12M'],
                ['PACK_AI_50K', '算力点包 50000', 'ai_points', 50000, 169900, '12M'],
                ['PACK_STORAGE_50G', '存储包 50G', 'storage_mb', 51200, 29900, 'PLAN'],
                ['PACK_MEMBERS_10', '成员包 10 人', 'max_employees', 10, 19900, 'PLAN'],
                ['PACK_SYSTEMS_5', '系统包 5 个', 'max_cube_systems', 5, 29900, 'PLAN'],
                ['PACK_SMS_1K', '短信包 1000 条', 'sms', 1000, 7900, 'PLAN'],
                ['PACK_RECORDS_1M', '记录包 100 万条', 'max_records', 1000000, 19900, 'PLAN'],
                ['PACK_PAGE_ASSIST_100', '页面助手包 100 次', 'page_assist_runs', 100, 19900, 'PLAN'],
                self::ASR_PACK,
            ];
            $sort = 0;
            foreach ($packs as [$code, $name, $meter, $amount, $price, $validity]) {
                $sort += 10;
                $this->insertMissing('packs', ['code' => $code], [
                    'name' => $name, 'meter_key' => $meter, 'amount' => $amount, 'price_cents' => $price,
                    'validity' => $validity, 'min_edition_rank' => 1, 'status' => 1, 'sort' => $sort,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        });
    }

    /**
     * SANDBOX 的配额模板 v1：默认照专业版（PRO）的值，存量类按沙箱硬上限覆盖；运行时再叠 config('billing.sandbox_quotas')。
     * 不进 EDITIONS（上面那些按列取值的数组只有 5 列），单独补缺。
     */
    private function seedSandboxQuotas(mixed $now): void
    {
        $pro = array_search('PRO', self::EDITIONS, true);
        $values = [];
        foreach (self::meters() as $key => $def) {
            $values[$key] = $def[4][$pro];
        }
        foreach (self::features() as $key => $def) {
            $values[$key] = $def[2][$pro];
        }
        $values = array_merge($values, self::SANDBOX_OVERRIDES);
        foreach ($values as $key => $v) {
            $this->insertMissing('edition_quotas', ['edition_code' => 'SANDBOX', 'version' => 1, 'meter_key' => $key], [
                'limit_value' => $v, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /** 沙箱的硬上限（P5 §4 建议值）；不收邀约、不续用 */
    public const SANDBOX_OVERRIDES = [
        'max_employees' => 100, 'max_cube_systems' => 20, 'max_forms_per_system' => 100, 'max_records' => 5000, 'storage_mb' => 2048,
        'partner_outreach_weekly' => 0, 'f_overage' => 0, 'max_docgen_rules' => -1, 'max_reports' => -1,
    ];

    /**
     * 平台在后台改过某版本的配额后会生成新模板号（version 2、3…），已售订阅按自己的模板号取配额；
     * 目录里后加的计量项 / 功能开关只种在 version 1，老的新模板号里没有这一项就等于 0（功能关、额度 0）。
     * 这里把「内置版本的、模板号不是 1 的」模板里缺的项按种子值补上（只补缺，不改已有值，幂等；每次部署 db:seed 都会跑）。
     * 平台自建的版本（不在 EDITIONS / SANDBOX 里）没有种子值可参照，不补，交给平台在套餐配置页自己设。
     */
    private function backfillLaterQuotaVersions(mixed $now): void
    {
        $seed = [];
        foreach (self::EDITIONS as $i => $edition) {
            foreach (self::meters() as $key => $def) {
                $seed[$edition][$key] = $def[4][$i];
            }
            foreach (self::features() as $key => $def) {
                $seed[$edition][$key] = $def[2][$i];
            }
        }
        $seed['SANDBOX'] = array_merge($seed['PRO'], self::SANDBOX_OVERRIDES);
        $versions = DB::table('edition_quotas')->select(['edition_code', 'version'])->where('version', '<>', 1)->distinct()->get();
        foreach ($versions as $v) {
            foreach ($seed[(string) $v->edition_code] ?? [] as $key => $limit) {
                $this->insertMissing('edition_quotas', ['edition_code' => (string) $v->edition_code, 'version' => (int) $v->version, 'meter_key' => $key], [
                    'limit_value' => $limit, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    /** @param list<int> $limits */
    private function seedQuotas(string $meterKey, array $limits, mixed $now): void
    {
        foreach (self::EDITIONS as $i => $edition) {
            $this->insertMissing('edition_quotas', ['edition_code' => $edition, 'version' => 1, 'meter_key' => $meterKey], [
                'limit_value' => $limits[$i], 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $key
     * @param  array<string, mixed>  $values
     */
    private function insertMissing(string $table, array $key, array $values): void
    {
        if (! DB::table($table)->where($key)->exists()) {
            DB::table($table)->insert($key + $values);
        }
    }
}
