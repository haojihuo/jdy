<?php

namespace App\Modules\Promo\Zhenyin;

use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * 图片素材上传缓存 pv_asset_cache：按文件 SHA-256 记帧印 asset_id，同一个 Logo 只传一次（方案 §2.1）。
 * 只缓存图片；底片视频每个模板传一次，直接记在 pv_templates。
 */
final class AssetCache
{
    public const IMAGE_MIMES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/jpg' => 'jpg', 'image/webp' => 'webp'];

    public function __construct(private readonly ZhenyinClient $zy) {}

    /** @return string 帧印素材引用 asset:<id> */
    public function imageRef(string $bytes, string $mime): string
    {
        $mime = strtolower(trim(explode(';', $mime)[0]));
        if (! isset(self::IMAGE_MIMES[$mime])) {
            $mime = $this->sniff($bytes) ?? $mime;
        }
        if (! isset(self::IMAGE_MIMES[$mime])) {
            throw new PartnerException('PROMO_LOGO_FORMAT', 'Logo 只支持 PNG / JPG / WebP，请在主页资料里换一个再审核', 422);
        }
        $sha = hash('sha256', $bytes);
        $hit = DB::table('pv_asset_cache')->where('sha256', $sha)->first();
        if ($hit) {
            DB::table('pv_asset_cache')->where('id', $hit->id)->update(['last_used_at' => now()]);

            return 'asset:'.$hit->zy_asset_id;
        }
        $a = $this->zy->uploadAsset($bytes, 'logo-'.substr($sha, 0, 12).'.'.self::IMAGE_MIMES[$mime], $mime);
        $id = (string) ($a['id'] ?? '');
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
            throw new PartnerException('ZHENYIN_BAD_RESPONSE', '视频服务返回的素材编号不对', 502);
        }
        DB::table('pv_asset_cache')->insertOrIgnore(['sha256' => $sha, 'zy_asset_id' => $id, 'mime' => $mime, 'size_bytes' => strlen($bytes),
            'last_used_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return 'asset:'.(string) DB::table('pv_asset_cache')->where('sha256', $sha)->value('zy_asset_id');
    }

    private function sniff(string $b): ?string
    {
        return match (true) {
            str_starts_with($b, "\x89PNG") => 'image/png',
            str_starts_with($b, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($b, 'RIFF') && substr($b, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
    }
}
