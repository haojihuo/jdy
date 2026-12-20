<?php

namespace App\Billing\Cost;

use Illuminate\Support\Facades\DB;

/**
 * 成本来源清单：每一类真实成本现在从哪里计量、怎么算钱、还缺什么。页面「成本来源」和交接单 §1 用同一份。
 * status：ok 已自动采集 / partial 采到了但有缺口 / none 没有计量（只能按固定成本摊或等埋点）
 */
final class CostSources
{
    /** @return list<array<string, mixed>> */
    public static function inventory(): array
    {
        return [
            ['key' => 'ai_models', 'name' => 'AI 模型调用（DeepSeek、Kimi、智谱、通义、豆包）', 'status' => 'ok',
                'where' => 'ai-service 的 ai_usage_ledger（每调一次模型一行：模型、输入 / 命中缓存 / 输出词元）',
                'how' => '词元 × 单价表（每百万词元，分没命中 / 命中缓存 / 输出），DeepSeek 工作日高峰翻倍', 'rate_keys' => ['model:*'],
                'gap' => '调用失败、没记账的那次不在账本里（花了钱但没记）；官网 AI（site-service）只记了固定点数没记词元'],
            ['key' => 'web_search', 'name' => '联网查资料（Kimi 联网搜索）', 'status' => 'ok',
                'where' => 'ai_usage_ledger（model = kimi-web-search，每次一行）', 'how' => '0.01 元/次', 'rate_keys' => ['model:kimi-web-search'], 'gap' => ''],
            ['key' => 'vision', 'name' => 'AI 看图（智谱 GLM-4.6V）', 'status' => 'ok',
                'where' => 'ai_usage_ledger（小工具 tool_run，模型 glm-4.6v）；billing 的 ai_vision_images 只是张数，不重复算', 'how' => '按词元', 'rate_keys' => ['model:glm-4.6v'], 'gap' => ''],
            ['key' => 'hazard', 'name' => '隐患识别接口', 'status' => 'partial',
                'where' => 'ai_usage_ledger（model = hazard-api，每张一行）', 'how' => '按次 × 单价（估算 0.10 元）', 'rate_keys' => ['api:hazard'],
                'gap' => '接口真实单价没核实'],
            ['key' => 'site_ai', 'name' => '官网 AI（起稿、改写）', 'status' => 'partial',
                'where' => 'ai_usage_ledger（model = site-ai-flat，只有固定点数）', 'how' => '按次估：起稿 0.10 元、改一段 0.01 元', 'rate_keys' => ['api:site_ai_draft', 'api:site_ai_rewrite'],
                'gap' => 'site-service 调 DeepSeek 时没记词元，要在 SiteAi 里补记真实词元（交接单 §3 埋点 2）'],
            ['key' => 'ocr', 'name' => '文字识别（腾讯云 OCR）', 'status' => 'ok',
                'where' => 'billing 的 usage_ledger（计量项 ocr_calls，ai-service OcrStep 识别成功才记）', 'how' => '次数 × 0.15 元', 'rate_keys' => ['api:ocr_tencent'],
                'gap' => '每月免费 1,000 次没扣；买资源包后要改单价'],
            ['key' => 'asr', 'name' => '语音转文字（腾讯云一句话识别）', 'status' => 'ok',
                'where' => 'billing 的 usage_ledger（计量项 asr_minutes，每识别一段一行）', 'how' => '段数 × 0.0032 元（按实际段数，不再按每分钟 10 段估）', 'rate_keys' => ['api:asr_tencent'], 'gap' => ''],
            ['key' => 'sms', 'name' => '短信（短信宝）', 'status' => 'partial',
                'where' => 'billing 的 usage_ledger（计量项 sms：企业主动发的通知、登录状态下的验证码）', 'how' => '条数 × 0.07 元', 'rate_keys' => ['api:sms'],
                'gap' => '注册 / 找回密码的验证码、平台系统通知不记 billing（没有企业）——已留上报口 /internal/billing/cost-events，users-service 两处埋点见交接单 §3'],
            ['key' => 'wps', 'name' => '在线文档（WPS）', 'status' => 'partial',
                'where' => 'billing 的 usage_ledger（计量项 wps_sessions，每签一次打开令牌一行）', 'how' => '次数 × 0.10 元（估算）', 'rate_keys' => ['api:wps_open'],
                'gap' => 'WPS 合同价没拿到；如果是按人 / 按年收费，要改成固定成本'],
            ['key' => 'maps', 'name' => '地图', 'status' => 'none',
                'where' => '只有官网「联系我们」里嵌的地图（前端直接嵌，不经过我们服务器）', 'how' => '不花钱（用的是免费嵌入）', 'rate_keys' => [], 'gap' => '以后接地图接口（地址解析、定位）要补计量'],
            ['key' => 'storage', 'name' => '存储（服务器硬盘 + 备份）', 'status' => 'partial',
                'where' => 'billing 的 stock_report_values（各服务每天 1 点报每家企业占多少 MB）', 'how' => '每天：G × 0.35 元 ÷ 当月天数', 'rate_keys' => ['storage:disk'],
                'gap' => '文件存在服务器硬盘上，没用对象存储；单价是估的；只能从部署这天起逐日累计'],
            ['key' => 'cdn', 'name' => 'CDN 流量', 'status' => 'none',
                'where' => '没有按企业的流量计量', 'how' => '按月固定成本（230 元）放进「分摊规则」摊', 'rate_keys' => [],
                'gap' => '要按企业摊得准，得从 CDN 日志按域名 / 路径统计（以后做）'],
            ['key' => 'servers', 'name' => '服务器（固定月费）', 'status' => 'none',
                'where' => '不是按量的', 'how' => '按月固定成本（3,300 元）按规则摊：按调用量 / 按活跃用户 / 平均', 'rate_keys' => ['self:server'], 'gap' => ''],
            ['key' => 'self_hosted', 'name' => '自家服务器干的活（单据、编译、截图、数据工厂、站内消息、问卷、导入）', 'status' => 'ok',
                'where' => 'billing 的 usage_ledger 各计量项', 'how' => '单价 0（花的是服务器的钱，已在固定成本里）；次数用来按调用量分摊', 'rate_keys' => ['self:server'], 'gap' => ''],
            ['key' => 'points', 'name' => '扣的点数（收入那一边）', 'status' => 'partial',
                'where' => 'billing 的 point_events（kind = CHARGE，统一点数的扣点流水）；没有流水时按 point_prices 价目表估', 'how' => '点数 × 每点折合（设置里，默认 0.07 元）',
                'rate_keys' => [], 'gap' => '统一点数的表已经上线；还没有扣点流水（CHARGE）时按它的价目表估，有了流水自动改用实扣'],
        ];
    }

    /** 每个来源这个月采到了多少 @return list<array<string, mixed>> */
    public static function withStats(string $ym): array
    {
        $byKey = DB::table('cost_entries')->where('month', $ym)->groupBy('rate_key')
            ->selectRaw('rate_key, COUNT(*) as n, SUM(cost_micros) as cost')->get()->keyBy('rate_key');
        $out = [];
        foreach (self::inventory() as $s) {
            $n = 0;
            $cost = 0;
            foreach ($byKey as $k => $r) {
                foreach ($s['rate_keys'] as $pattern) {
                    if ($pattern === $k || (str_ends_with($pattern, '*') && str_starts_with((string) $k, substr($pattern, 0, -1))
                        && ! in_array($k, ['model:kimi-web-search', 'model:glm-4.6v'], true))) {
                        $n += (int) $r->n;
                        $cost += (int) $r->cost;
                    }
                }
            }
            $out[] = $s + ['entries' => $n, 'cost_yuan' => Money::yuan($cost, 4)];
        }

        return $out;
    }
}
