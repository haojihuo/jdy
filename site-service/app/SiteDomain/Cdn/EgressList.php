<?php

namespace App\SiteDomain\Cdn;

/** 回源出口 IP 的过滤：只认公网单个 IP，或不大于 /24（v4）、/48（v6）的网段。 */
final class EgressList
{
    public static function clean(string $v): ?string
    {
        $v = trim($v);
        [$ip, $mask] = array_pad(explode('/', $v, 2), 2, null);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return null;
        }
        $v6 = str_contains($ip, ':');
        $ip = (string) inet_ntop((string) inet_pton($ip));
        if ($mask === null) {
            return $ip;
        }
        $max = $v6 ? 128 : 32;
        if (! ctype_digit($mask) || (int) $mask > $max || (int) $mask < ($v6 ? 48 : 24)) {
            return null;
        }

        return (int) $mask === $max ? $ip : $ip.'/'.(int) $mask;
    }
}
