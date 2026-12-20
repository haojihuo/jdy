<?php

namespace App\Market;

/**
 * 应用市场相关的配置读取。
 *
 * 为什么不新建 config/market.php：MG 包不许动 config/ 目录（已有配置文件由别的包维护）。
 * 这里先读 config('market.*')（以后若由 MD 加了配置文件就自动生效），没有就退回 env()。
 * ai-service 部署时执行的是 optimize:clear（不缓存配置），所以 env() 在运行期可用；
 * 若以后改成 config:cache，必须补 config/market.php 把这几个键接上，否则会全部读成缺省值。
 *
 * 键：
 *   AI_MARKET_TOKEN         installer 调本服务市场内部口时带的口令（X-Market-Internal-Token）
 *   MARKET_URL              market-service 地址，缺省 http://127.0.0.1:9226
 *   MARKET_INTERNAL_TOKEN   本服务调 market 内部口（tool-license）时带的口令
 */
final class MarketConfig
{
    public static function inboundToken(): string
    {
        return trim((string) (config('market.ai_market_token') ?? env('AI_MARKET_TOKEN', '')));
    }

    public static function marketUrl(): string
    {
        $url = trim((string) (config('market.url') ?? env('MARKET_URL', '')));

        return rtrim($url !== '' ? $url : 'http://127.0.0.1:9226', '/');
    }

    public static function outboundToken(): string
    {
        return trim((string) (config('market.internal_token') ?? env('MARKET_INTERNAL_TOKEN', '')));
    }
}
