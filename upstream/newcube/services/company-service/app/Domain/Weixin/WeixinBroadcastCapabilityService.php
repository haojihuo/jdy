<?php

namespace App\Domain\Weixin;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Probe/cache Official Account mass-news API entitlement (uploadnews / draft / mass/sendall).
 */
class WeixinBroadcastCapabilityService
{
    private const CACHE_TTL = 21600;

    public function __construct(
        private readonly WeixinOfficialAccountClient $wechat,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function get(int $companyId, bool $probe = false): array
    {
        $credentials = $this->wechat->credentialsOrFail($companyId);
        $appid = $credentials['appid'];
        $cacheKey = $this->cacheKey($appid);

        if (! $probe) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $this->format($cached, 'cache');
            }

            return $this->format([
                'mass_send_allowed' => null,
                'uploadnews_allowed' => null,
                'draft_api_allowed' => null,
                'reason' => null,
                'checked_at' => null,
            ], 'default');
        }

        $uploadnews = $this->interpretMaterial(
            $this->wechat->probePostCgiBin($companyId, '/cgi-bin/media/uploadnews', ['articles' => []])
        );
        $draft = $this->interpretMaterial(
            $this->wechat->probeGetCgiBin($companyId, '/cgi-bin/draft/count')
        );
        $mass = $this->interpretMass(
            $this->wechat->probePostCgiBin($companyId, '/cgi-bin/message/mass/sendall', [
                'filter' => ['is_to_all' => true],
                'mpnews' => ['media_id' => 'CAPACITY_PROBE_INVALID'],
                'msgtype' => 'mpnews',
                'send_ignore_reprint' => 0,
            ])
        );

        $payload = [
            'mass_send_allowed' => $mass,
            'uploadnews_allowed' => $uploadnews,
            'draft_api_allowed' => $draft,
            'reason' => null,
            'checked_at' => Carbon::now()->format('Y-m-d H:i:s'),
        ];
        if ($mass === false || ($uploadnews === false && $draft === false)) {
            $payload['reason'] = 'unauthorized';
        }

        Cache::put($cacheKey, $payload, self::CACHE_TTL);

        return $this->format($payload, 'probe');
    }

    /**
     * @param  array<string, bool|null>  $flags
     */
    public function rememberFlags(int $companyId, array $flags): void
    {
        try {
            $appid = $this->wechat->credentialsOrFail($companyId)['appid'];
        } catch (\Throwable) {
            return;
        }

        $cacheKey = $this->cacheKey($appid);
        $cached = Cache::get($cacheKey);
        $base = is_array($cached) ? $cached : [
            'mass_send_allowed' => null,
            'uploadnews_allowed' => null,
            'draft_api_allowed' => null,
            'reason' => null,
        ];
        foreach ($flags as $key => $value) {
            $base[$key] = $value;
        }
        $base['checked_at'] = Carbon::now()->format('Y-m-d H:i:s');
        if (($base['mass_send_allowed'] ?? null) === false
            || (($base['uploadnews_allowed'] ?? null) === false && ($base['draft_api_allowed'] ?? null) === false)) {
            $base['reason'] = 'unauthorized';
        } else {
            $base['reason'] = null;
        }
        Cache::put($cacheKey, $base, self::CACHE_TTL);
    }

    public function rememberFromError(int $companyId, string $message): void
    {
        if (! $this->isUnauthorizedError($message)) {
            if (preg_match('/errcode\s*=\s*45028/i', $message) === 1) {
                $this->rememberFlags($companyId, ['mass_send_allowed' => true]);
            }

            return;
        }

        $flags = ['mass_send_allowed' => false];
        if (str_contains($message, 'uploadnews') || str_contains($message, "\u{56fe}\u{6587}\u{7d20}\u{6750}")) {
            $flags['uploadnews_allowed'] = false;
        }
        if (str_contains($message, 'draft') || str_contains($message, "\u{8349}\u{7a3f}")) {
            $flags['draft_api_allowed'] = false;
        }
        $this->rememberFlags($companyId, $flags);
    }

    public function isUnauthorizedError(string $message): bool
    {
        return preg_match('/errcode\s*=\s*(48001|50001)/i', $message) === 1
            || str_contains(strtolower($message), 'api unauthorized');
    }

    public function humanize(string $message): string
    {
        $message = trim($message);
        if ($message === '') {
            return "\u{7fa4}\u{53d1}\u{5931}\u{8d25}";
        }

        if (preg_match('/errcode\s*=\s*(\d+)/i', $message, $matches) === 1) {
            $code = (int) $matches[1];

            return match ($code) {
                48001, 50001 => "\u{516c}\u{4f17}\u{53f7}\u{672a}\u{83b7}\u{5f97}\u{56fe}\u{6587}\u{7fa4}\u{53d1}\u{63a5}\u{53e3}\u{6743}\u{9650}\u{ff08}errcode={$code}\u{ff09}\u{3002}\u{8bf7}\u{4f7f}\u{7528}\u{5df2}\u{8ba4}\u{8bc1}\u{670d}\u{52a1}\u{53f7}\u{5e76}\u{5728}\u{5fae}\u{4fe1}\u{516c}\u{4f17}\u{5e73}\u{53f0}\u{5f00}\u{901a}\u{7fa4}\u{53d1}/\u{7d20}\u{6750}\u{80fd}\u{529b}\u{3002}",
                45028 => "\u{7fa4}\u{53d1}\u{989d}\u{5ea6}\u{5df2}\u{7528}\u{5c3d}\u{ff08}errcode=45028\u{ff09}\u{ff0c}\u{8bf7}\u{660e}\u{65e5}\u{518d}\u{8bd5}\u{6216}\u{5347}\u{7ea7}\u{516c}\u{4f17}\u{53f7}\u{7fa4}\u{53d1}\u{989d}\u{5ea6}\u{3002}",
                45065 => "\u{5ba2}\u{6237}\u{7aef}\u{7fa4}\u{53d1}\u{6d88}\u{606f}\u{88ab}\u{9650}\u{5236}\u{ff08}errcode=45065\u{ff09}\u{ff0c}\u{8bf7}\u{7a0d}\u{540e}\u{91cd}\u{8bd5}\u{3002}",
                40007, 40132 => "\u{56fe}\u{6587}\u{7d20}\u{6750} media_id \u{65e0}\u{6548}\u{6216}\u{5df2}\u{8fc7}\u{671f}\u{ff0c}\u{8bf7}\u{91cd}\u{65b0}\u{4fdd}\u{5b58}\u{5c01}\u{9762}\u{540e}\u{518d}\u{7fa4}\u{53d1}\u{3002}",
                45009 => "\u{63a5}\u{53e3}\u{8c03}\u{7528}\u{8d85}\u{8fc7}\u{9650}\u{5236}\u{ff0c}\u{8bf7}\u{7a0d}\u{540e}\u{91cd}\u{8bd5}\u{3002}",
                default => mb_substr($message, 0, 500),
            };
        }

        if ($this->isUnauthorizedError($message)) {
            return "\u{516c}\u{4f17}\u{53f7}\u{672a}\u{83b7}\u{5f97}\u{56fe}\u{6587}\u{7fa4}\u{53d1}\u{63a5}\u{53e3}\u{6743}\u{9650}\u{3002}\u{8bf7}\u{4f7f}\u{7528}\u{5df2}\u{8ba4}\u{8bc1}\u{670d}\u{52a1}\u{53f7}\u{5e76}\u{5728}\u{5fae}\u{4fe1}\u{516c}\u{4f17}\u{5e73}\u{53f0}\u{5f00}\u{901a}\u{7fa4}\u{53d1}/\u{7d20}\u{6750}\u{80fd}\u{529b}\u{3002}";
        }

        return mb_substr($message, 0, 500);
    }

    /**
     * @param  array{errcode: int, errmsg: string, raw: array<string, mixed>}  $probe
     */
    private function interpretMaterial(array $probe): ?bool
    {
        $code = (int) ($probe['errcode'] ?? 0);
        if (in_array($code, [48001, 50001], true)) {
            return false;
        }

        return true;
    }

    /**
     * @param  array{errcode: int, errmsg: string, raw: array<string, mixed>}  $probe
     */
    private function interpretMass(array $probe): ?bool
    {
        $code = (int) ($probe['errcode'] ?? 0);
        if (in_array($code, [48001, 50001], true)) {
            return false;
        }
        if (in_array($code, [0, 40007, 40132, 45009, 45028, 45065, 45166, 45011], true)) {
            return true;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function format(array $payload, string $source): array
    {
        $mass = $payload['mass_send_allowed'] ?? null;
        $uploadnews = $payload['uploadnews_allowed'] ?? null;
        $draft = $payload['draft_api_allowed'] ?? null;

        $materialOk = $uploadnews === true || $draft === true || ($uploadnews === null && $draft === null);
        $canBroadcast = $materialOk && $mass !== false;
        if ($mass === false || ($uploadnews === false && $draft === false)) {
            $canBroadcast = false;
        }

        $tip = "\u{5168}\u{5458}\u{7fa4}\u{53d1}\u{4f1a}\u{63a8}\u{7ed9}\u{516c}\u{4f17}\u{53f7}\u{5168}\u{90e8}\u{5173}\u{6ce8}\u{7528}\u{6237}\u{ff08}\u{542b}\u{975e}\u{4f01}\u{4e1a}\u{6210}\u{5458}\u{ff09}\u{ff0c}\u{4e0e}\u{300c}\u{5fae}\u{4fe1}\u{6d88}\u{606f}\u{63a8}\u{9001}\u{300d}\u{70b9}\u{540d}\u{63a8}\u{9001}\u{4e0d}\u{540c}\u{3002}";
        if ($canBroadcast === false) {
            $tip = "\u{5f53}\u{524d}\u{516c}\u{4f17}\u{53f7}\u{672a}\u{83b7}\u{5f97}\u{56fe}\u{6587}\u{7fa4}\u{53d1}\u{63a5}\u{53e3}\u{6743}\u{9650}\u{ff08}\u{5e38}\u{89c1} errcode=48001\u{ff09}\u{3002}\u{8bf7}\u{4f7f}\u{7528}\u{5df2}\u{8ba4}\u{8bc1}\u{670d}\u{52a1}\u{53f7}\u{ff0c}\u{5e76}\u{5728}\u{5fae}\u{4fe1}\u{516c}\u{4f17}\u{5e73}\u{53f0}\u{5f00}\u{901a}\u{7fa4}\u{53d1}\u{4e0e}\u{7d20}\u{6750}\u{80fd}\u{529b}\u{540e}\u{518d}\u{8bd5}\u{3002}";
        } elseif ($source === 'default') {
            $tip .= "\u{5efa}\u{8bae}\u{5148}\u{70b9}\u{300c}\u{68c0}\u{6d4b}\u{7fa4}\u{53d1}\u{6743}\u{9650}\u{300d}\u{786e}\u{8ba4}\u{8d26}\u{53f7}\u{80fd}\u{529b}\u{3002}";
        }

        return [
            'can_broadcast' => $canBroadcast,
            'mass_send_allowed' => $mass,
            'uploadnews_allowed' => $uploadnews,
            'draft_api_allowed' => $draft,
            'reason' => $payload['reason'] ?? null,
            'tip' => $tip,
            'checked_at' => $payload['checked_at'] ?? null,
            'source' => $source,
        ];
    }

    private function cacheKey(string $appid): string
    {
        return 'weixin:broadcast_capability:'.$appid;
    }
}
