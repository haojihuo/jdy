<?php

namespace App\Domain\Guide;

/**
 * 回答里的名称和数字，在资料里找不找得到。
 * 名称逐字找；数字按「数值 + 含义」找：资料写「成员 30」，回答说「30 人」是同一件事；写成「50 人」才提示。
 */
final class EvidenceMatch
{
    private const UNIT = '分钟|小时|个月|TB|GB|MB|KB|个|条|行|次|点|天|秒|张|%|人|名|位|列|层|级|年|月|分|项|元';

    /** 说法不同、意思一样的单位 */
    private const SAME = [['人', '名', '位', '个'], ['条', '行', '个'], ['张', '个'], ['项', '个'], ['分钟', '分'], ['个月', '月']];

    /** 资料里只写了数字没写单位时，前面出现这些词就算同一个单位 */
    private const NOUN = [
        '人' => '成员|管理员|员工|用户|账号|人数', '名' => '成员|管理员|员工|用户|账号|人数', '位' => '成员|管理员|员工|用户|账号|人数',
        '点' => '算力|点数', '条' => '记录|数据', '行' => '记录|数据', '张' => '表单|图片', '次' => '次数',
    ];

    private string $text;

    /** @var array<string, list<array{unit: string, before: string}>> 数值 → 出现过的地方 */
    private array $numbers = [];

    public function __construct(string $evidence)
    {
        $this->text = self::norm($evidence);
        $digits = strtr($evidence, ['两' => '二']);
        $digits = (string) preg_replace_callback('/[一二三四五六七八九十](?=\s*(?:'.self::UNIT.'))/u', static fn (array $m): string => (string) (mb_strpos('一二三四五六七八九十', $m[0]) + 1), $digits);
        foreach (self::scan($digits) as $n) {
            $this->numbers[$n['value']][] = $n;
        }
    }

    public function name(string $name): bool
    {
        return str_contains($this->text, self::norm($name));
    }

    /** @return list<string> 资料里找不到的数字（原样写法） */
    public function strangers(string $said): array
    {
        $out = [];
        foreach (self::scan($said) as $n) {
            if ($n['unit'] !== '' && ! $this->number($n)) {
                $out[] = $n['raw'];
            }
        }

        return $out;
    }

    /** @param array{value: string, unit: string, before: string, after: string, raw: string} $n */
    private function number(array $n): bool
    {
        if (str_contains($this->text, self::norm($n['raw']))) {
            return true;
        }
        foreach ($this->numbers[$n['value']] ?? [] as $e) {
            if ($e['unit'] === $n['unit']) {
                return true;
            }
            foreach (self::SAME as $same) {
                if (in_array($e['unit'], $same, true) && in_array($n['unit'], $same, true)) {
                    return true;
                }
            }
            if ($e['unit'] !== '' || $e['before'] === '') {
                continue;
            }
            // 「成员 30」「每月算力点 2000」：看数字前面那个词，和回答里这个数字旁边说的是不是同一样东西
            if (isset(self::NOUN[$n['unit']]) && preg_match('/(?:'.self::NOUN[$n['unit']].')[^，。；、]{0,3}$/u', $e['before']) === 1) {
                return true;
            }
            $noun = mb_substr((string) preg_replace('/[\p{P}\s]+$|(?:最多|上限|为|是|约)$/u', '', $e['before']), -2);
            if (mb_strlen($noun) === 2 && str_contains($n['before'].'|'.$n['after'], $noun)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{value: string, unit: string, before: string, after: string, raw: string}> */
    private static function scan(string $text): array
    {
        preg_match_all('/(?<![\d.])(\d+(?:,\d{3})*(?:\.\d+)?)\s*(万|千|百)?\s*('.self::UNIT.')?/iu', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $out = [];
        foreach ($m as $x) {
            $raw = $x[0][0];
            $value = (float) str_replace(',', '', $x[1][0]) * (['万' => 10000, '千' => 1000, '百' => 100][$x[2][0] ?? ''] ?? 1);
            // 往前看到上一个标点为止，别把隔壁那一项的名词算进来
            $before = mb_substr((string) preg_replace('/^[\x80-\xBF]+/', '', substr($text, max(0, $x[0][1] - 45), min(45, $x[0][1]))), -12);
            $before = (string) preg_replace('/^.*[，。；、\n|]/su', '', $before);
            $after = (string) preg_replace('/[，。；、\n|].*$/su', '', mb_substr(mb_strcut($text, $x[0][1] + strlen($raw), 30), 0, 8));
            $out[] = ['value' => (string) $value, 'unit' => mb_strtoupper($x[3][0] ?? ''), 'before' => $before, 'after' => $after, 'raw' => trim($raw)];
        }

        return $out;
    }

    private static function norm(string $s): string
    {
        return mb_strtolower((string) preg_replace('/[\s,，]+/u', '', $s));
    }
}
