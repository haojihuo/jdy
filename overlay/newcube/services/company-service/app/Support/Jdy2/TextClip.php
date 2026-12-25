<?php

namespace App\Support\Jdy2;

/**
 * 用户填的字要写进更短的列时，先按字截短（MySQL 严格模式下超长会直接报错，整件事就做不成了）。
 * 长度和 MySQL varchar(n)、mb_strlen 一样算：汉字、生僻字、单个表情都算 1 个。
 * 截的位置不落在一个「看起来是一个字」的中间：带肤色、家庭这类由好几个码拼成的表情，放不下就整个不要。
 */
class TextClip
{
    public static function to(string $text, int $max): string
    {
        $text = trim($text);
        if ($max < 1 || mb_strlen($text, 'UTF-8') <= $max) {
            return $text;
        }
        $hard = mb_substr($text, 0, $max, 'UTF-8');
        // 多取一段再分字，才看得出第 max 个后面是不是还连着
        if (! preg_match_all('/\X/u', mb_substr($text, 0, $max + 32, 'UTF-8'), $m)) {
            return rtrim($hard);
        }
        $out = '';
        $used = 0;
        foreach ($m[0] as $char) {
            $used += mb_strlen($char, 'UTF-8');
            if ($used > $max) {
                break;
            }
            $out .= $char;
        }
        $out = rtrim($out);

        return $out !== '' ? $out : rtrim($hard);
    }
}
