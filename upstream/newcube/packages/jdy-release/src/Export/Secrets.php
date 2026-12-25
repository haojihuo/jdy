<?php

declare(strict_types=1);

namespace Jdy2\Release\Export;

/** 从「配置」里去掉像口令的项。只用在配置上，不用在客户自己填的单据上（单据里叫「密码」的字段是客户的数据）。 */
final class Secrets
{
    private const KEY = '/pass(word|wd|code)?$|^pwd|pwd$|secret|token|credential|authorization|webhook|cookie|api[_-]?key|access[_-]?key|private[_-]?key|sign(ing)?[_-]?key|aes[_-]?key|app[_-]?key|口令|密码|密钥/iu';

    public static function strip(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                if (is_string($k) && preg_match(self::KEY, $k) === 1) {
                    continue;
                }
                $out[$k] = self::strip($v);
            }

            return $out;
        }
        if (is_string($value)) {
            // 地址里带的账号、口令
            $value = (string) preg_replace('#(https?://)[^/\s@]+@#i', '$1', $value);

            return (string) preg_replace('/([?&](?:[a-z_-]*(?:token|key|secret|sign|password|pwd|auth))=)[^&#\s"\']+/i', '$1（已去掉）', $value);
        }

        return $value;
    }
}
