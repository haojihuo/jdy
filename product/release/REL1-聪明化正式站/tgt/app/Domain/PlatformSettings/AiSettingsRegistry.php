<?php

namespace App\Domain\PlatformSettings;

/**
 * 平台后台 Y4（契约 24；A4 C7）：可在平台后台在线修改的 AI 额度 / 限流 / SSE 参数登记表。
 *
 * 每项：config 路径（multipliers 的项用 ['multipliers', 正则] 指到数组里的一个键）、env 名（只用于展示「默认值来自哪里」）、
 * 类型、上下限（allow_zero = 0 表示「不限」，允许 0 但非 0 时必须在 [min, max] 内）、分组、中文名与说明。
 * 不在表里的键一律不能写；AI_QUOTA_ENFORCE 属 A4 §2.4 B 类 env 开关，这里只读展示（改它走配置变更单）。
 */
final class AiSettingsRegistry
{
    public const GROUPS = [
        'quota' => '点数折算与起步余额',
        'reserve' => '额度预占',
        'rate' => '频率限制',
        'sse' => '流式连接（SSE）',
        'session' => '会话防失控上限',
    ];

    /**
     * @return array<string, array{group: string, label: string, help: string, env: string, type: 'int'|'float', min: float|int, max: float|int, allow_zero?: bool, path: string|array{0: string, 1: string}, unit?: string}>
     */
    public static function all(): array
    {
        return [
            // ---- 点数折算（直接影响每次调用扣多少点）----
            'quota.tokens_per_point' => ['group' => 'quota', 'label' => '每点 token 数', 'help' => '1 点 = 多少个 token（按模型系数加权前）。调小 = 同样用量扣更多点。', 'env' => 'AI_QUOTA_TOKENS_PER_POINT', 'type' => 'int', 'min' => 100, 'max' => 100000, 'path' => 'deepseek.quota.tokens_per_point', 'unit' => 'token'],
            'quota.cache_hit_weight' => ['group' => 'quota', 'label' => '缓存命中计费比例', 'help' => '命中上下文缓存的提示 token 按这个比例计点（0–1）。', 'env' => 'AI_QUOTA_CACHE_HIT_WEIGHT', 'type' => 'float', 'min' => 0, 'max' => 1, 'path' => 'deepseek.quota.cache_hit_weight'],
            'quota.mult.reasoner' => ['group' => 'quota', 'label' => '系数：推理模型（*reasoner*）', 'help' => '模型名含 reasoner 时的点数系数。', 'env' => 'AI_QUOTA_MULT_REASONER', 'type' => 'float', 'min' => 0.1, 'max' => 20, 'path' => ['multipliers', '/reasoner/i'], 'unit' => '倍'],
            'quota.mult.pro' => ['group' => 'quota', 'label' => '系数：deepseek-v4-pro', 'help' => 'deepseek-v4-pro 系列的点数系数。', 'env' => 'AI_QUOTA_MULT_PRO', 'type' => 'float', 'min' => 0.1, 'max' => 20, 'path' => ['multipliers', '/^deepseek-v4-pro/i'], 'unit' => '倍'],
            'quota.mult.thinking' => ['group' => 'quota', 'label' => '系数：常开思考模型', 'help' => 'glm-5.x / kimi-k3 / 千问 max / doubao pro 等常开思考模型的点数系数。', 'env' => 'AI_QUOTA_MULT_THINKING', 'type' => 'float', 'min' => 0.1, 'max' => 20, 'path' => ['multipliers', '/^(glm-5\.\d+(?!-flash)|kimi-k3|kimi-k2\.\d+-code(?!-highspeed)|qwen\d+(\.\d+)?-max|doubao-seed-\d+-\d+-pro)/i'], 'unit' => '倍'],
            'quota.mult.kimi' => ['group' => 'quota', 'label' => '系数：其它 Kimi / Moonshot', 'help' => '上面没覆盖到的 Kimi / Moonshot 型号的点数系数。', 'env' => 'AI_QUOTA_MULT_KIMI', 'type' => 'float', 'min' => 0.1, 'max' => 20, 'path' => ['multipliers', '/^(kimi-|moonshot-)/i'], 'unit' => '倍'],
            'quota.min.pipeline' => ['group' => 'quota', 'label' => '起步余额：一键生成流水线', 'help' => '余额低于这个点数时不让开始（避免跑一半被掐断）。0 = 不要求。', 'env' => 'AI_QUOTA_MIN_PIPELINE', 'type' => 'float', 'min' => 0, 'max' => 1000, 'path' => 'deepseek.quota.min_points.pipeline', 'unit' => '点'],
            'quota.min.demo' => ['group' => 'quota', 'label' => '起步余额：演示数据', 'help' => '同上。', 'env' => 'AI_QUOTA_MIN_DEMO', 'type' => 'float', 'min' => 0, 'max' => 1000, 'path' => 'deepseek.quota.min_points.demo', 'unit' => '点'],
            'quota.min.report' => ['group' => 'quota', 'label' => '起步余额：分析报告', 'help' => '同上。', 'env' => 'AI_QUOTA_MIN_REPORT', 'type' => 'float', 'min' => 0, 'max' => 1000, 'path' => 'deepseek.quota.min_points.report', 'unit' => '点'],
            'quota.min.expert' => ['group' => 'quota', 'label' => '起步余额：专家知识编译', 'help' => '同上。', 'env' => 'AI_QUOTA_MIN_EXPERT', 'type' => 'float', 'min' => 0, 'max' => 1000, 'path' => 'deepseek.quota.min_points.expert', 'unit' => '点'],
            'quota.min.tool' => ['group' => 'quota', 'label' => '起步余额：小工具运行', 'help' => '同上。', 'env' => 'AI_QUOTA_MIN_TOOL', 'type' => 'float', 'min' => 0, 'max' => 1000, 'path' => 'deepseek.quota.min_points.tool', 'unit' => '点'],
            'quota.limit_cache_ttl' => ['group' => 'quota', 'label' => '套餐额度缓存', 'help' => '平台改了套餐额度后最多这么久生效。', 'env' => 'AI_QUOTA_LIMIT_CACHE_TTL', 'type' => 'int', 'min' => 5, 'max' => 3600, 'path' => 'deepseek.quota.limit_cache_ttl', 'unit' => '秒'],

            // ---- 预占 ----
            'reserve.default_points' => ['group' => 'reserve', 'label' => '默认预占点数', 'help' => '没有起步余额的动作，门禁放行时先占这么多点；真实用量进账后冲掉。', 'env' => 'AI_QUOTA_RESERVE_DEFAULT', 'type' => 'float', 'min' => 0, 'max' => 100, 'path' => 'deepseek.quota.reserve.default_points', 'unit' => '点'],
            'reserve.ttl_seconds' => ['group' => 'reserve', 'label' => '预占自动回收', 'help' => '没花掉的预占多久后自动回收。', 'env' => 'AI_QUOTA_RESERVE_TTL', 'type' => 'int', 'min' => 60, 'max' => 7200, 'path' => 'deepseek.quota.reserve.ttl_seconds', 'unit' => '秒'],
            'reserve.max_per_user' => ['group' => 'reserve', 'label' => '每人同时预占笔数', 'help' => '超出挤掉他自己最早的一笔。0 = 不限。', 'env' => 'AI_QUOTA_RESERVE_MAX_PER_USER', 'type' => 'int', 'min' => 1, 'max' => 50, 'allow_zero' => true, 'path' => 'deepseek.quota.reserve.max_per_user', 'unit' => '笔'],

            // ---- 频率 ----
            'rate.per_user_per_minute' => ['group' => 'rate', 'label' => '每人每分钟', 'help' => '会花钱的写操作，同一企业同一用户每分钟次数。0 = 不限；非 0 时不低于 10，防止配错把全平台挡住。', 'env' => 'AI_RATE_PER_USER_PER_MINUTE', 'type' => 'int', 'min' => 10, 'max' => 10000, 'allow_zero' => true, 'path' => 'deepseek.quota.rate.per_user_per_minute', 'unit' => '次'],
            'rate.per_company_per_minute' => ['group' => 'rate', 'label' => '每企业每分钟', 'help' => '会花钱的写操作，同一企业每分钟次数。0 = 不限；非 0 时不低于 30，且不能小于「每人每分钟」。', 'env' => 'AI_RATE_PER_COMPANY_PER_MINUTE', 'type' => 'int', 'min' => 30, 'max' => 100000, 'allow_zero' => true, 'path' => 'deepseek.quota.rate.per_company_per_minute', 'unit' => '次'],

            // ---- SSE ----
            'sse.padding_bytes' => ['group' => 'sse', 'label' => 'SSE 垫片字节', 'help' => '域名前有 CDN / 代理攒包时，开头和每次心跳额外发的注释字节数。0 = 不垫。', 'env' => 'AI_SSE_PADDING_BYTES', 'type' => 'int', 'min' => 0, 'max' => 65536, 'path' => 'deepseek.sse_padding_bytes', 'unit' => '字节'],
            'sse.max_per_user' => ['group' => 'sse', 'label' => '每人同时在线流', 'help' => '超出回 429，前端退回轮询。0 = 不限。', 'env' => 'AI_SSE_MAX_PER_USER', 'type' => 'int', 'min' => 1, 'max' => 20, 'allow_zero' => true, 'path' => 'deepseek.sse.max_per_user', 'unit' => '条'],
            'sse.max_per_company' => ['group' => 'sse', 'label' => '每企业同时在线流', 'help' => '0 = 不限；非 0 时不能小于「每人同时在线流」。', 'env' => 'AI_SSE_MAX_PER_COMPANY', 'type' => 'int', 'min' => 2, 'max' => 200, 'allow_zero' => true, 'path' => 'deepseek.sse.max_per_company', 'unit' => '条'],
            'sse.max_total' => ['group' => 'sse', 'label' => '全平台同时在线流', 'help' => '要小于 ai 的 fpm 进程池（现为 16），给普通请求留进程。0 = 不限。', 'env' => 'AI_SSE_MAX_TOTAL', 'type' => 'int', 'min' => 2, 'max' => 64, 'allow_zero' => true, 'path' => 'deepseek.sse.max_total', 'unit' => '条'],
            'sse.turn_max_seconds' => ['group' => 'sse', 'label' => '单条回合流最长', 'help' => '到点收尾，前端从断点重连。', 'env' => 'AI_SSE_TURN_MAX_SECONDS', 'type' => 'int', 'min' => 30, 'max' => 1800, 'path' => 'deepseek.sse.turn_max_seconds', 'unit' => '秒'],
            'sse.slot_ttl' => ['group' => 'sse', 'label' => '流槽位续期超时', 'help' => '一条流多久不续期就算已经断了（进程被杀时靠它自愈）。', 'env' => 'AI_SSE_SLOT_TTL', 'type' => 'int', 'min' => 15, 'max' => 600, 'path' => 'deepseek.sse.slot_ttl', 'unit' => '秒'],

            // ---- 会话 ----
            'session.token_budget' => ['group' => 'session', 'label' => '单会话 token 上限', 'help' => '一个生成会话累计 token 的防失控上限（与套餐无关）。0 = 不限。', 'env' => 'AI_SESSION_TOKEN_BUDGET', 'type' => 'int', 'min' => 100000, 'max' => 50000000, 'allow_zero' => true, 'path' => 'deepseek.session_token_budget', 'unit' => 'token'],
        ];
    }

    /** 只读展示的 env 开关（B 类，改它走配置变更单） */
    public static function readonly(): array
    {
        return [
            'quota.enforce' => ['label' => '额度强制（AI_QUOTA_ENFORCE）', 'env' => 'AI_QUOTA_ENFORCE', 'path' => 'deepseek.quota.enforce', 'help' => 'env 开关，只读；如需修改请走「配置变更单」。'],
        ];
    }

    /** @return array<string, mixed>|null */
    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /**
     * 把输入规整成登记类型并校验上下限；不合法返回错误文字。
     *
     * @return array{0: int|float|null, 1: ?string}
     */
    public static function normalize(string $key, mixed $value): array
    {
        $def = self::get($key);
        if ($def === null) {
            return [null, '不支持的设置项'];
        }
        if (is_bool($value) || is_array($value) || $value === null || (is_string($value) && trim($value) === '')) {
            return [null, '必须是数字'];
        }
        $str = is_string($value) ? trim($value) : (string) $value;
        if (! is_numeric($str)) {
            return [null, '必须是数字'];
        }
        if ($def['type'] === 'int') {
            if (! preg_match('/^-?\d+$/', $str)) {
                return [null, '必须是整数'];
            }
            $num = (int) $str;
        } else {
            $num = round((float) $str, 4);
            if (! is_finite($num)) {
                return [null, '必须是数字'];
            }
        }
        if (($def['allow_zero'] ?? false) && $num == 0) {
            return [$def['type'] === 'int' ? 0 : 0.0, null];
        }
        if ($num < $def['min'] || $num > $def['max']) {
            $range = $def['min'].' ~ '.$def['max'].(($def['allow_zero'] ?? false) ? '（或 0 = 不限）' : '');

            return [null, '超出允许范围 '.$range];
        }

        return [$num, null];
    }

    /**
     * 跨项约束（在合并后的生效值上判断）。
     *
     * @param  array<string, int|float>  $effective
     * @return array<string, string> 键 → 错误
     */
    public static function crossCheck(array $effective): array
    {
        $errors = [];
        $pairs = [
            ['rate.per_user_per_minute', 'rate.per_company_per_minute', '「每企业每分钟」不能小于「每人每分钟」'],
            ['sse.max_per_user', 'sse.max_per_company', '「每企业同时在线流」不能小于「每人同时在线流」'],
            ['sse.max_per_company', 'sse.max_total', '「全平台同时在线流」不能小于「每企业同时在线流」'],
        ];
        foreach ($pairs as [$small, $big, $msg]) {
            $a = $effective[$small] ?? 0;
            $b = $effective[$big] ?? 0;
            if ($a > 0 && $b > 0 && $b < $a) {
                $errors[$big] = $msg;
            }
        }

        return $errors;
    }
}
