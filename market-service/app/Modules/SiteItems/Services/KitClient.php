<?php

namespace App\Modules\SiteItems\Services;

use App\Modules\Core\Support\HttpJson;
use App\Support\MarketException;

/**
 * market → site-service Q2 Partner Kit，按 product/site-handoff/Q2-包格式.md §7（2026-12-09 首发）：
 *
 *   POST {base}/validate  {package(base64 zip), partner_id?, render:true}
 *        → {ok, kind, key, version, sha256, errors[{file,line?,code,message}], warnings[], manifest, meta, render{<theme>:{ok}}}
 *   POST {base}/preview   {package, partner_id?, theme?}
 *        → {html:{<theme>: "<!doctype html>…"}}（电脑 / 手机同一份 HTML，iframe 宽 1280 / 375；只能放 sandbox="allow-scripts" srcdoc）
 *   兼容 Q1 早期自拟形状：errors[].path、preview 回 items[{theme,device,ok,url?,html?,error?}]（测试替身用）。
 *
 * base 默认 /api/v1/internal/site/kit；头 X-Internal-Service-Token（SITE_KIT_INTERNAL_TOKEN，缺省用 INTERNAL_SERVICE_TOKEN
 * = jdy2.conf JDY2_INTERNAL_SERVICE_TOKEN）+ X-Service-Name: market-service（另带一份 X-Site-Internal-Token 兼容旧口径）。
 * 返回值统一带 source：remote（Q2 给的）/ stub（Q2 没部署：404 / 501 且允许桩时）。Q2 暂时不可用（连不上 / 5xx）抛 503，调用方不放行。
 */
class KitClient
{
    public function validate(string $kind, string $bytes, ?int $partnerId = null): array
    {
        $res = $this->call('/validate', array_filter(['kind' => $kind, 'package' => base64_encode($bytes), 'sha256' => hash('sha256', $bytes),
            'partner_id' => $partnerId, 'render' => true], fn ($v) => $v !== null));
        if ($res === null) {
            return ['source' => 'stub', 'ok' => true, 'errors' => [], 'warnings' => [['path' => '', 'code' => 'KIT_STUB', 'message' => 'site-service 素材校验接口还没上线，只做了市场侧本地检查']], 'meta' => null];
        }

        $errors = self::issues($res['errors'] ?? []);
        $ok = (bool) ($res['ok'] ?? false);
        // Q2 render：fixture 在每套官方主题下渲染一次（J3「渲染成功」）；任何一套失败都不放行
        foreach ((array) ($res['render'] ?? []) as $theme => $rr) {
            if (is_array($rr) && array_key_exists('ok', $rr) && ! $rr['ok']) {
                $ok = false;
                $errors[] = ['path' => 'render.'.mb_substr((string) $theme, 0, 40), 'code' => 'RENDER_FAILED', 'message' => '示例数据在主题 '.$theme.' 下渲染失败'];
            }
        }

        return ['source' => 'remote', 'ok' => $ok, 'errors' => $errors, 'warnings' => self::issues($res['warnings'] ?? []),
            'meta' => is_array($res['meta'] ?? null) ? $res['meta'] : null];
    }

    /** fixture × 主题 × 设备 的预览渲染（审核页、商品详情、自动检查的「手机断点渲染成功」） */
    public function preview(string $kind, string $bytes, array $themes, array $devices = ['desktop', 'mobile']): array
    {
        $res = $this->call('/preview', ['kind' => $kind, 'package' => base64_encode($bytes), 'sha256' => hash('sha256', $bytes), 'themes' => array_values($themes), 'devices' => array_values($devices)]);
        if ($res === null) {
            return ['source' => 'stub', 'items' => []];
        }
        $items = [];
        // Q2 形状：{html:{theme: html}} → 每个主题 × 设备一格（同一份 HTML，前端按 1280 / 375 宽显示）
        if (is_array($res['html'] ?? null)) {
            foreach ($res['html'] as $theme => $html) {
                $theme = mb_substr((string) $theme, 0, 64);
                if ($themes !== [] && ! in_array($theme, $themes, true) && ! in_array('*', $themes, true)) {
                    continue;
                }
                foreach ($devices as $d) {
                    $good = is_string($html) && $html !== '';
                    $items[] = ['theme' => $theme, 'device' => $d === 'mobile' ? 'mobile' : 'desktop', 'ok' => $good, 'url' => null,
                        'html' => $good ? mb_substr($html, 0, 600000) : null, 'error' => $good ? null : '没有渲染结果'];
                }
            }

            return ['source' => 'remote', 'items' => $items];
        }
        foreach ((array) ($res['items'] ?? []) as $it) {
            if (! is_array($it)) {
                continue;
            }
            $url = isset($it['url']) && is_string($it['url']) && preg_match('#^(https?://|/)[^\s"\'<>]+$#', $it['url']) ? $it['url'] : null;
            $items[] = ['theme' => mb_substr((string) ($it['theme'] ?? ''), 0, 64), 'device' => ($it['device'] ?? '') === 'mobile' ? 'mobile' : 'desktop', 'ok' => (bool) ($it['ok'] ?? false),
                'url' => $url, 'html' => isset($it['html']) && is_string($it['html']) ? mb_substr($it['html'], 0, 600000) : null, 'error' => isset($it['error']) ? mb_substr((string) $it['error'], 0, 300) : null];
        }

        return ['source' => 'remote', 'items' => $items];
    }

    /** §7.2 审核结果回写：POST versions/{id}/status {status, reason?, price_mode?, market_product_id?, market_version_id?}；失败抛 MarketException（调用方记下重试） */
    public function status(int $kitVersionId, array $body): array
    {
        $cfg = (array) config('market_site_items.site');

        return HttpJson::send('site', 'POST', $cfg['url'].$cfg['base'].'/versions/'.$kitVersionId.'/status', $this->headers(), $body, (int) ($cfg['timeout'] ?? 20));
    }

    /** §7.2 拉冻结的 zip 原件（头 X-Kit-Sha256）；拿不到 / sha 对不上抛 503 / 422 */
    public function fetchPackage(int $kitVersionId): array
    {
        $cfg = (array) config('market_site_items.site');
        $max = (int) config('market_site_items.max_bytes', 5242880);
        try {
            $res = \Illuminate\Support\Facades\Http::timeout((int) ($cfg['timeout'] ?? 20))->withHeaders($this->headers())
                ->get($cfg['url'].$cfg['base'].'/versions/'.$kitVersionId.'/package');
        } catch (\Throwable) {
            throw new MarketException('SITE_KIT_UNAVAILABLE', '官网素材服务暂时不可用，请稍后再试', 503, ['service' => 'site']);
        }
        if ($res->status() === 404) {
            throw MarketException::notFound('Q2 没有这个素材版本');
        }
        $bytes = $res->body();
        if (! $res->successful() || $bytes === '') {
            throw new MarketException('SITE_KIT_UNAVAILABLE', '官网素材服务暂时不可用，请稍后再试', 503, ['service' => 'site', 'status' => $res->status()]);
        }
        if (strlen($bytes) > $max) {
            throw MarketException::validation(['package' => ['包超过 '.round($max / 1048576, 1).'MB']]);
        }

        return ['bytes' => $bytes, 'sha256' => hash('sha256', $bytes), 'content_sha256' => self::contentHash($bytes),
            'header_sha256' => strtolower((string) $res->header('X-Kit-Sha256'))];
    }

    /**
     * FD7：Q2 的 sha256 / X-Kit-Sha256 是「内容哈希」（Q2-包格式 §7.1，PackageReader::contentHash）：
     * 路径排序后逐个拼 `路径 \0 sha256(内容) \n` 再取 sha256，与 zip 字节无关。读不了 zip 回空串。
     */
    public static function contentHash(string $bytes): string
    {
        if (! class_exists(\ZipArchive::class) || ! str_starts_with($bytes, "PK\x03\x04")) {
            return '';
        }
        $tmp = tempnam(sys_get_temp_dir(), 'mkskit');
        if ($tmp === false) {
            return '';
        }
        try {
            file_put_contents($tmp, $bytes);
            $zip = new \ZipArchive;
            if ($zip->open($tmp, \ZipArchive::RDONLY) !== true) {
                return '';
            }
            $files = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if ($name === '' || str_ends_with($name, '/')) {
                    continue;
                }
                $data = $zip->getFromIndex($i);
                if (! is_string($data)) {
                    $zip->close();

                    return '';
                }
                $files[$name] = $data;
            }
            $zip->close();
            ksort($files, SORT_STRING);
            $h = hash_init('sha256');
            foreach ($files as $path => $data) {
                hash_update($h, $path."\0".hash('sha256', $data)."\n");
            }

            return hash_final($h);
        } finally {
            @unlink($tmp);
        }
    }

    private function headers(): array
    {
        $cfg = (array) config('market_site_items.site');
        $token = (string) ($cfg['token'] ?? '') ?: (string) config('market.notify.internal_service_token', '');

        return array_filter(['X-Internal-Service-Token' => $token, 'X-Service-Name' => 'market-service', 'Accept' => 'application/json']);
    }

    /** null = Q2 接口不存在且允许桩 */
    protected function call(string $path, array $body): ?array
    {
        $cfg = (array) config('market_site_items.site');
        if (($cfg['mode'] ?? 'auto') === 'stub') {
            return null;
        }
        try {
            $token = (string) ($cfg['token'] ?? '') ?: (string) config('market.notify.internal_service_token', '');

            return HttpJson::send('site', 'POST', $cfg['url'].$cfg['base'].$path, array_filter([
                'X-Internal-Service-Token' => $token,
                'X-Site-Internal-Token' => $token,
                'X-Service-Name' => 'market-service',
            ]), $body, (int) ($cfg['timeout'] ?? 20));
        } catch (MarketException $e) {
            if ($e->errorCode === 'UPSTREAM_NOT_SUPPORTED' && ($cfg['stub_when_missing'] ?? true)) {
                return null;
            }
            if (in_array($e->errorCode, ['UPSTREAM_NOT_SUPPORTED', 'UPSTREAM_UNAVAILABLE'], true)) {
                throw new MarketException('SITE_KIT_UNAVAILABLE', '官网素材检查服务暂时不可用，请稍后再试', 503, ['service' => 'site']);
            }
            throw $e;
        }
    }

    private static function issues(mixed $list): array
    {
        $out = [];
        foreach (array_slice((array) $list, 0, 100) as $x) {
            $x = is_array($x) ? $x : ['message' => (string) $x];
            $path = (string) ($x['path'] ?? $x['file'] ?? '');
            if (isset($x['line']) && is_numeric($x['line'])) {
                $path .= ':'.(int) $x['line'];
            }
            $out[] = ['path' => mb_substr($path, 0, 200), 'code' => mb_substr((string) ($x['code'] ?? 'invalid'), 0, 48), 'message' => mb_substr((string) ($x['message'] ?? ''), 0, 300)];
        }

        return $out;
    }
}
