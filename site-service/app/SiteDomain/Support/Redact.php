<?php

namespace App\SiteDomain\Support;

/** 脱敏：已知的密钥原样出现、或任何像密钥的长串，都换成 ***。 */
final class Redact
{
    /** @param  list<string>  $secrets */
    public static function text(string $s, array $secrets = []): string
    {
        foreach ($secrets as $x) {
            if (strlen($x) >= 4) {
                $s = str_replace([$x, rawurlencode($x), base64_encode($x)], '***', $s);
            }
        }
        $s = (string) preg_replace('/-----BEGIN [^-]+-----.*?(-----END [^-]+-----|$)/s', '***', $s);
        $s = (string) preg_replace('/(access[-_ ]?key[-_ a-z]*|secret|token|password|authorization)(["\']?\s*[:=]\s*["\']?)[^\s"\',;}]+/i', '$1$2***', $s);
        // 32 位以上的连续字母数字；TXT 校验值不是机密，不会走到这里
        return (string) preg_replace('/[A-Za-z0-9+\/_=]{32,}/', '***', $s);
    }
}
