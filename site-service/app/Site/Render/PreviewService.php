<?php

namespace App\Site\Render;

use App\Site\Models\Site;
use Illuminate\Support\Facades\Cache;

/**
 * 预览令牌（S1-接口 §5）：32 字节随机，10 分钟，绑定站点 + 那一份配置（已校验）。iframe 地址 /site-preview/<token>/<页面路径>/。
 */
class PreviewService
{
    public function issue(Site $site, array $config): array
    {
        $token = bin2hex(random_bytes(32));
        $ttl = (int) config('site.preview_ttl', 600);
        Cache::put('site:preview:'.$token, ['site_id' => (int) $site->id, 'company_id' => (int) $site->company_id, 'config' => $config], $ttl);   // site_id 0 = 还没开通时看 AI 方案

        return ['token' => $token, 'expires_at' => now()->addSeconds($ttl)->toIso8601String()];
    }

    /** @return array{site_id: int, config: array<string, mixed>}|null */
    public function resolve(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }
        $v = Cache::get('site:preview:'.$token);

        return is_array($v) && isset($v['site_id'], $v['config']) ? $v : null;
    }

    public static function pageUrl(string $token, string $path): string
    {
        return SiteUrls::previewBase($token).($path === '' ? '' : $path.'/');
    }
}
