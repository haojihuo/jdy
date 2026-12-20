<?php

namespace App\SitePartnerKit\Http\Controllers;

use App\Site\Support\SiteException;
use App\SitePartnerKit\KitService;
use App\SitePartnerKit\Models\KitVersion;
use App\SitePartnerKit\Package\KitIssues;
use App\SitePartnerKit\Package\PackageReader;
use App\SitePartnerKit\Render\KitPaths;
use App\SitePartnerKit\Support\KitJson;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 内部接口 /api/v1/internal/site/kit/*（Q2-包格式 §7.1 §7.2），Q1 / Q5 用。鉴权 kit.internal（X-Internal-Service-Token）。
 */
class KitInternalController
{
    public function __construct(private readonly KitService $kit) {}

    public function validatePackage(Request $r): JsonResponse
    {
        $body = $r->json()->all();
        $issues = new KitIssues;
        $files = $this->kit->filesFromPayload($body, $issues);
        $partnerId = max(0, (int) ($body['partner_id'] ?? 0));
        $render = ! array_key_exists('render', $body) || (bool) $body['render'];

        return KitJson::ok($this->kit->report($files, $issues, $partnerId, $render));
    }

    public function preview(Request $r): JsonResponse
    {
        $body = $r->json()->all();
        $issues = new KitIssues;
        $partnerId = max(0, (int) ($body['partner_id'] ?? 0));
        if (isset($body['kit_version_id'])) {
            $v = $this->version((int) $body['kit_version_id']);
            $zip = @file_get_contents(KitPaths::versionZip($v->id));
            $files = is_string($zip) ? PackageReader::fromZip($zip, $issues) : null;
            $partnerId = $v->partner_id;
        } else {
            $files = $this->kit->filesFromPayload($body, $issues);
        }
        $theme = isset($body['theme']) && is_string($body['theme']) ? $body['theme'] : null;
        $html = $files === null ? [] : $this->kit->previewHtml($files, $partnerId, $theme, $issues);
        // Q1 会多发 themes[] / devices[]：themes 只做过滤；设备由调用方的 iframe 宽度决定（页面是响应式的），这里不区分
        if ($theme === null && isset($body['themes']) && is_array($body['themes']) && ! isset($html['theme'])) {
            $html = array_intersect_key($html, array_flip(array_filter($body['themes'], 'is_string')));
        }

        return KitJson::ok(['html' => $html, 'errors' => $issues->errors, 'devices' => ['desktop' => 1280, 'mobile' => 375]]);
    }

    public function show(int $id): JsonResponse
    {
        $v = $this->version($id);

        return KitJson::ok($v->summary() + ['screenshots' => $this->kit->screenshots($v)]);
    }

    public function package(int $id): Response
    {
        $v = $this->version($id);
        $zip = @file_get_contents(KitPaths::versionZip($v->id));
        if (! is_string($zip)) {
            throw new SiteException(404, 'KIT_PACKAGE_MISSING', '版本包文件不见了');
        }

        return response($zip, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="'.$v->installed_key.'.zip"',
            'X-Kit-Sha256' => $v->sha256,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function status(Request $r, int $id): JsonResponse
    {
        $b = $r->validate([
            'status' => 'required|string|in:review,listed,rejected,offline',
            'reason' => 'nullable|string|max:500',
            'price_mode' => 'nullable|string|in:free,paid',
            'market_product_id' => 'nullable|integer|min:1',
            'market_version_id' => 'nullable|integer|min:1',
        ]);
        $v = $this->kit->setStatus($this->version($id), $b['status'], $b, (string) $r->attributes->get('kit_caller', ''));

        return KitJson::ok($v->summary());
    }

    public function installed(Request $r): JsonResponse
    {
        $keys = array_slice(array_values(array_filter(array_map('trim', explode(',', (string) $r->query('keys', ''))), static fn (string $k): bool => preg_match('/^pk\d{1,10}[_-][a-z][a-z0-9_-]{1,19}[_-]\d{1,6}$/', $k) === 1)), 0, 200);
        $out = [];
        if ($keys !== []) {
            foreach (KitVersion::query()->whereIn('installed_key', $keys)->get() as $v) {
                $out[$v->installed_key] = [
                    'kind' => $v->kind, 'partner_id' => $v->partner_id, 'package_id' => $v->package_id, 'version_id' => $v->id,
                    'version' => $v->version, 'status' => $v->status, 'installed' => $v->installed_at !== null,
                    'market_product_id' => $v->market_product_id, 'market_version_id' => $v->market_version_id,
                ];
            }
        }

        return KitJson::ok($out);
    }

    private function version(int $id): KitVersion
    {
        $v = KitVersion::query()->find($id);
        if ($v === null) {
            throw new SiteException(404, 'KIT_NOT_FOUND', '版本不存在');
        }

        return $v;
    }
}
