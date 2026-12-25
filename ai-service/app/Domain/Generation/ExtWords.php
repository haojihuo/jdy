<?php

namespace App\Domain\Generation;

use App\Extensions\ExtName;
use Throwable;

/** 对话、菜单、教程里现成的整段文字：总开关开着时把旧叫法换成「扩展」，关着原样返回 */
final class ExtWords
{
    private const NEW_NAME = [
        'AI小工具设置' => '扩展中心', 'AI 小工具设置' => '扩展中心',
        '「AI 小工具 →' => '「扩展中心 →', '「AI小工具 →' => '「扩展中心 →',
        'AI 小工具' => '扩展', 'AI小工具' => '扩展', '小工具' => '扩展',
    ];

    /** 纯单元测试里没有容器（拿不到 config）：当关着 */
    public static function on(): bool
    {
        try {
            return ExtName::enabled();
        } catch (Throwable) {
            return false;
        }
    }

    /** 给用户看的报错里单说「工具」的地方 */
    public static function tool(): string
    {
        return self::on() ? '扩展' : '工具';
    }

    public static function of(string $text): string
    {
        if (! self::on()) {
            return $text;
        }

        // 「用 AI 小工具」换成「用扩展」，中文之间不留空格
        return strtr((string) preg_replace("/(?<=\\p{Han}) (?=AI ?小工具)/u", "", $text), self::NEW_NAME);
    }

    /**
     * 教程的一段文字。「」里是页面上的按钮和名字，只写新的；「原来叫」写在「」外面，$noted 之后不再写。
     */
    public static function guide(string $text, bool &$noted = false): string
    {
        if (! self::on() || ! str_contains($text, '小工具')) {
            return $text;
        }
        $text = (string) preg_replace('/(?<=\p{Han}) (?=AI ?小工具)/u', '', $text);

        return (string) preg_replace_callback('/「[^「」]*」|AI ?小工具设置|AI ?小工具|小工具/u', static function (array $m) use (&$noted): string {
            $say = self::of($m[0]);
            if ($say === $m[0] || $noted) {
                return $say;
            }
            $noted = true;

            return $say.'（原来叫 AI 小工具）';
        }, $text);
    }

    /** 教程一条的整个内容：「原来叫」整条只说一次，菜单路径不说；问法和关键词是拿来找的，每句都带旧名字 */
    public static function guideEntry(mixed $v, string $key = '', bool &$noted = false): mixed
    {
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                $v[$k] = in_array($k, ['images', 'sources'], true) ? $x : self::guideEntry($x, $key === 'nav' || ! is_string($k) ? $key : $k, $noted);
            }

            return $v;
        }
        if (! is_string($v)) {
            return $v;
        }

        return match (true) {
            $key === 'nav' => self::of($v),
            in_array($key, ['questions', 'keywords'], true) => self::guide($v),
            default => self::guide($v, $noted),
        };
    }
}
