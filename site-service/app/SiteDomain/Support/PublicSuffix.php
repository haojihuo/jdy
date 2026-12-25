<?php

namespace App\SiteDomain\Support;

/** 公共后缀列表（publicsuffix.org，MPL 2.0；Data/public_suffix_list.dat）。 */
final class PublicSuffix
{
    /** @var array<string, int>|null 规则 => 1 普通 / 2 例外（!） */
    private static ?array $rules = null;

    /** @return array{suffix: string, zone: ?string, known: bool} zone = 可注册主域名；$domain 本身就是后缀时为 null */
    public static function split(string $domain): array
    {
        $rules = self::rules();
        $labels = explode('.', $domain);
        $n = count($labels);
        $len = 0;
        $known = false;
        for ($i = 0; $i < $n; $i++) {
            $rest = implode('.', array_slice($labels, $i));
            $size = $n - $i;
            if (($rules[$rest] ?? 0) === 2) {
                $len = $size - 1;
                $known = true;
                break;
            }
            if (isset($rules[$rest])) {
                $len = $size;
                $known = true;
                break;
            }
            if ($i + 1 < $n && isset($rules['*.'.implode('.', array_slice($labels, $i + 1))])) {
                $len = $size;
                $known = true;
                break;
            }
        }
        $len = max(1, $len);
        $suffix = implode('.', array_slice($labels, $n - $len));

        return ['suffix' => $suffix, 'zone' => $n > $len ? implode('.', array_slice($labels, $n - $len - 1)) : null, 'known' => $known];
    }

    /** @return array<string, int> */
    private static function rules(): array
    {
        if (self::$rules !== null) {
            return self::$rules;
        }
        $out = [];
        foreach (file(__DIR__.'/../Data/public_suffix_list.dat', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
            if (str_starts_with($l, '//')) {
                continue;
            }
            $type = 1;
            if ($l[0] === '!') {
                $type = 2;
                $l = substr($l, 1);
            }
            if (preg_match('/[^\x00-\x7F]/', $l) === 1) {
                $wild = str_starts_with($l, '*.');
                $a = idn_to_ascii($wild ? substr($l, 2) : $l, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
                if ($a === false) {
                    continue;
                }
                $l = ($wild ? '*.' : '').$a;
            }
            $out[strtolower($l)] = $type;
        }
        if (count($out) < 1000) {
            throw new \RuntimeException('public suffix list missing');   // 宁可报错也不放行公共后缀
        }

        return self::$rules = $out;
    }
}
