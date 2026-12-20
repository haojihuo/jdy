<?php

namespace App\Billing\Cost;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 成本核算器的默认数据：单价表、参考价目表、设置。只在表里还没有对应行时补进去（不覆盖平台改过的值）。
 *
 * 单价来源：product/33-成本核算.md §7.3（2026-12-16 查的官方价），点数来源：product/44-统一点数收费方案.md §2.3。
 * is_estimate = true 的是「估算，需核实」：页面上标黄，交接单里列出。
 */
final class CostDefaults
{
    /** 单价都按「元」写，入库换成微元 */
    private const DEEPSEEK_PEAK = '1-5 09:00-12:00,14:00-18:00';

    /** @return list<array<string, mixed>> */
    public static function rates(): array
    {
        $m = static fn (string $model, string $name, float $hit, float $miss, float $out, bool $est, string $note, float $peak = 1.0, ?string $win = null): array => [
            'rate_key' => 'model:'.$model, 'category' => 'model', 'name' => $name, 'pricing' => 'tokens', 'unit_label' => '元/百万词元',
            'in_hit' => $hit, 'in_miss' => $miss, 'out' => $out, 'unit' => 0.0, 'peak_multiplier' => $peak, 'peak_windows' => $win,
            'is_estimate' => $est, 'source_note' => $note,
        ];
        $u = static fn (string $key, string $category, string $name, string $label, float $price, bool $est, string $note): array => [
            'rate_key' => $key, 'category' => $category, 'name' => $name, 'pricing' => 'unit', 'unit_label' => $label,
            'in_hit' => 0.0, 'in_miss' => 0.0, 'out' => 0.0, 'unit' => $price, 'peak_multiplier' => 1.0, 'peak_windows' => null,
            'is_estimate' => $est, 'source_note' => $note,
        ];

        return [
            $m('deepseek-flash', 'DeepSeek Flash', 0.02, 1, 4, false, 'DeepSeek 官方价格页；工作日 9–12、14–18 点翻倍', 2.0, self::DEEPSEEK_PEAK),
            $m('deepseek-v4-flash', 'DeepSeek V4 Flash', 0.02, 1, 4, false, 'DeepSeek 官方价格页；工作日 9–12、14–18 点翻倍', 2.0, self::DEEPSEEK_PEAK),
            $m('deepseek-chat', 'DeepSeek（旧名 deepseek-chat）', 0.02, 1, 4, true, '官方页没列这个旧名字，按 Flash 价算（假设）', 2.0, self::DEEPSEEK_PEAK),
            $m('deepseek-v4-pro', 'DeepSeek V4 Pro', 0.15, 4.5, 13.5, false, 'DeepSeek 官方价格页；工作日 9–12、14–18 点翻倍', 2.0, self::DEEPSEEK_PEAK),
            $m('kimi-k3.1-pro', 'Kimi K3.1 Pro', 1.3, 13, 68, false, 'Kimi 官方价格页，税费另计'),
            $m('kimi-k3', 'Kimi K3', 1.3, 13, 68, true, '没查到单独价格，先按 K3.1 Pro 算'),
            $m('glm-4.6v', '智谱 GLM-4.6V（看图）', 0.2, 1, 3, false, '智谱官方价格页'),
            $m('glm-5.3', '智谱 GLM-5.3', 0.8, 4, 16, true, '没查官方价，估算'),
            $m('glm-5.3-flash', '智谱 GLM-5.3 Flash', 0.02, 0.1, 0.4, true, '没查官方价，估算'),
            $m('glm-5.3-flashx', '智谱 GLM-5.3 FlashX', 0.02, 0.1, 0.4, true, '没查官方价，估算'),
            $m('qwen3.8-max', '通义 Qwen3.8 Max', 1.2, 6, 24, true, '没查官方价，估算'),
            $m('doubao-seed-2-1-pro-260915', '豆包 Seed 2.1 Pro', 0.8, 4, 16, true, '没查官方价，估算'),
            // 账本里出现、单价表里没有的模型，先按 Kimi 的价算（偏贵，不会把成本算少），并出一条「有模型没定价」预警
            $m('_unknown', '没定价的模型（兜底）', 1.3, 13, 68, true, '单价表里没有的模型先按 Kimi 价兜底，请尽快补上'),

            $u('model:kimi-web-search', 'api', 'Kimi 联网搜索', '元/次', 0.01, false, 'Kimi 官方价格页（联网搜索 0.01 元/次）'),
            $u('api:ocr_tencent', 'api', '腾讯云文字识别（证照、票据）', '元/次', 0.15, false, '腾讯云官方价；买 10 万次包后约 0.05 元/次；每月免费 1,000 次没扣'),
            $u('api:asr_tencent', 'api', '腾讯云一句话识别（语音转文字）', '元/段', 0.0032, false, '腾讯云官方价 3.2 元/千次；按实际识别段数计'),
            $u('api:sms', 'api', '短信宝短信', '元/条', 0.07, true, '短信宝 1 万条档 0.07 元；5,000 条档 0.075 元。买的哪一档要核实'),
            $u('api:wps_open', 'api', 'WPS 在线文档（打开一次）', '元/次', 0.10, true, '官网没公开价，估算，可能差几倍，拿到合同价后改'),
            $u('api:hazard', 'api', '隐患识别接口', '元/次', 0.10, true, '外部接口，成本没核实，估算'),
            $u('api:site_ai_draft', 'api', '官网 AI 起稿（DeepSeek）', '元/次', 0.10, true, '官网 AI 没记词元，按一次 0.05～0.1 元估'),
            $u('api:site_ai_rewrite', 'api', '官网 AI 改一段（DeepSeek）', '元/次', 0.01, true, '官网 AI 没记词元，按几分钱估'),
            $u('storage:disk', 'storage', '存储（硬盘 + 备份）', '元/G·月', 0.35, true, '没查到服务器商报价，0.12～0.7 之间，取 0.35'),
            $u('self:server', 'self', '自家服务器干的活（单据、编译、截图、数据工厂、站内消息……）', '元/次', 0, false, '几乎不花钱，费用已在「服务器」固定成本里，按分摊规则摊'),
        ];
    }

    /** @return list<array<string, mixed>> 参考价目表（方案 44 §2.3） */
    public static function actions(): array
    {
        $a = static fn (string $key, string $name, string $cat, string $basis, float $points, float $min, float $extra, string $unit, string $note, int $sort): array => compact('key', 'name', 'cat', 'basis', 'points', 'min', 'extra', 'unit', 'note', 'sort');

        return [
            $a('ai_ask', '问 AI 一个问题（问数、小工具跑一次）', 'AI 问答', 'run', 1, 0, 1, '次', '超过 1 万词元（不算命中缓存的）每多 1 万加 1 点', 10),
            $a('ai_modify', '让 AI 改一处系统', 'AI 改系统', 'run', 2, 0, 1, '次', '同一会话 5 分钟内连着的调用算一次；超长加点同上', 20),
            $a('ai_build', 'AI 搭一套系统', 'AI 搭系统', 'form', 2, 20, 0, '张表单', '每张表单 2 点，起步 20 点；规划、演示数据、自动修错都含在里面', 30),
            $a('ai_report', 'AI 生成一份报告', 'AI 报告', 'run', 5, 0, 0, '份', '', 40),
            $a('page_assist', 'AI 做 / 改一个页面', '页面助手', 'run', 50, 0, 0, '次', '同一页面 15 分钟内连着的调用算一次；含截图、编译', 50),
            $a('site_draft', '官网 AI 起稿', '官网 AI', 'run', 10, 0, 0, '次', '', 60),
            $a('site_rewrite', '官网 AI 改一段', '官网 AI', 'run', 1, 0, 0, '次', '', 61),
            $a('asr_minute', '语音转文字', '语音', 'qty', 1, 0, 0, '分钟', '按累计分钟', 70),
            $a('ai_vision', 'AI 看一张图', 'AI 看图', 'run', 1, 0, 0, '张', '', 80),
            $a('ocr', '识别一张证照 / 发票', '证照识别', 'qty', 5, 0, 0, '张', '', 90),
            $a('hazard', '识别一张隐患照片', '隐患识别', 'run', 5, 0, 0, '张', '成本没核实', 100),
            $a('sms', '发一条短信', '短信', 'qty', 2, 0, 0, '条', '验证码和平台通知不扣点', 110),
            $a('wps_open', '打开一次在线文档编辑', '在线文档', 'qty', 2, 0, 0, '次', 'WPS 成本没核实', 120),
            // 不扣点：成本由平台承担（有的含在别的动作报价里）
            $a('web_search', '联网查资料（搭系统时）', '附带成本', 'free', 0, 0, 0, '次', '含在「AI 搭一套系统」的报价里', 200),
            $a('ai_other', '其他 AI 调用（没关联到具体动作）', '附带成本', 'free', 0, 0, 0, '次', '', 210),
            $a('hardsys_ai', '写死系统里的 AI', '平台承担', 'free', 0, 0, 0, '次', '契约 D3：写死系统不扣点', 220),
            $a('platform_ai', '平台自己用的 AI（教程问答、模型探测）', '平台承担', 'free', 0, 0, 0, '次', '', 230),
            $a('sms_platform', '平台发的短信（验证码、系统通知）', '平台承担', 'free', 0, 0, 0, '条', '获客成本，不扣点', 240),
            $a('docgen', '单据生成', '不扣点', 'free', 0, 0, 0, '份', '', 300),
            $a('page_build', '页面编译 / 发布', '不扣点', 'free', 0, 0, 0, '次', '', 310),
            $a('screenshot', '页面助手截图', '不扣点', 'free', 0, 0, 0, '张', '', 320),
            $a('df_run', '数据工厂运行', '不扣点', 'free', 0, 0, 0, '次', '', 330),
            $a('message', '站内消息推送', '不扣点', 'free', 0, 0, 0, '条', '', 340),
            $a('survey', '问卷答卷', '不扣点', 'free', 0, 0, 0, '份', '', 350),
            $a('form_import', '表单导入', '不扣点', 'free', 0, 0, 0, '行', '', 360),
            $a('storage', '存储（按套餐给）', '不扣点', 'free', 0, 0, 0, 'G·月', '套餐里给的，不走点数；成本按 G·天 摊到企业', 370),
            $a('other_meter', '其他计量项', '不扣点', 'free', 0, 0, 0, '次', '', 380),
        ];
    }

    /** @return array<string, mixed> */
    public static function settings(): array
    {
        return [
            // 每 1 点折合多少元收入：默认按最低卖价 0.07（方案 44：50,000 点包七折），算出的毛利偏保守
            'point_yuan' => 0.07,
            // 目标：收入 ≥ 成本 × 3（方案 44 §2.3 定价规则）
            'target_multiple' => 3,
            // 一家企业当月变动成本超过这个数（元）就提醒一次
            'company_alert_yuan' => 50,
            // 固定成本（元/月），按分摊规则摊到企业。默认值是正式站的数（product/33：5 台服务器合计 3,300，CDN 230，杂项 100）
            'fixed_costs' => [
                ['name' => '服务器', 'monthly_yuan' => 3300, 'is_estimate' => true, 'note' => '正式站 5 台合计（33 号文档，老板给的数）'],
                ['name' => 'CDN', 'monthly_yuan' => 230, 'is_estimate' => true, 'note' => '每月，含多少流量不清楚'],
                ['name' => '杂项（证书域名、异地备份等）', 'monthly_yuan' => 100, 'is_estimate' => true, 'note' => '假设'],
            ],
            // 分摊规则：calls 按调用量 / users 按活跃用户 / even 平均
            'allocation_rule' => 'calls',
            // 平台自己和内部企业也分摊（看得到它们用掉多少）；关掉就只在收费企业之间摊
            'allocate_internal' => true,
        ];
    }

    private static bool $ensured = false;

    /** 补齐默认行（幂等）。表还没建（迁移没跑）时什么也不做 */
    public static function ensure(): void
    {
        if (self::$ensured || ! Schema::hasTable('cost_rates')) {
            return;
        }
        $now = now();
        $have = DB::table('cost_rates')->distinct()->pluck('rate_key')->all();
        foreach (self::rates() as $r) {
            if (in_array($r['rate_key'], $have, true)) {
                continue;
            }
            DB::table('cost_rates')->insert([
                'rate_key' => $r['rate_key'], 'category' => $r['category'], 'name' => $r['name'], 'pricing' => $r['pricing'],
                'unit_label' => $r['unit_label'],
                'in_miss_micros' => Money::micros($r['in_miss']), 'in_hit_micros' => Money::micros($r['in_hit']),
                'out_micros' => Money::micros($r['out']), 'unit_micros' => Money::micros($r['unit']),
                'peak_multiplier' => $r['peak_multiplier'], 'peak_windows' => $r['peak_windows'],
                'effective_from' => '2026-01-01', 'is_estimate' => $r['is_estimate'], 'source_note' => $r['source_note'],
                'created_by' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $haveActions = DB::table('cost_actions')->pluck('action_key')->all();
        foreach (self::actions() as $a) {
            if (in_array($a['key'], $haveActions, true)) {
                continue;
            }
            DB::table('cost_actions')->insert([
                'action_key' => $a['key'], 'name' => $a['name'], 'category' => $a['cat'], 'basis' => $a['basis'],
                'points' => $a['points'], 'min_points' => $a['min'], 'extra_per_10k' => $a['extra'], 'unit_label' => $a['unit'],
                'note' => $a['note'] !== '' ? $a['note'] : null, 'sort' => $a['sort'], 'updated_by' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        self::$ensured = true;
    }

    /** 测试用：每个用例的数据库是新的 */
    public static function reset(): void
    {
        self::$ensured = false;
    }
}
