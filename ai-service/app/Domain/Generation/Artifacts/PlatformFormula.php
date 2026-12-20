<?php

namespace App\Domain\Generation\Artifacts;

/**
 * 数据工厂清洗节点能算的公式写法（照 datafactory-service CleanFormulaEvaluator）。
 *
 * 平台的公式求值器只认 CONCAT / ROUND / ABS / CEIL / FLOOR / LENGTH / SUBSTRING / DATE_FORMAT / YEAR / MONTH / DAY / NOW
 * 和逻辑、算术函数，**没有 DATEDIFF、TODAY、WEEKNUM、QUARTER**：不认识的函数整段按 0 算，不报错。
 * 知识包里所有到期预警写的都是 DATEDIFF([到期日],TODAY())，开发服实跑出来「剩余天数」全是 0、预警级别全是「紧急」
 * （jdy2_company_1.df_rt_1_16_out_*：2027-09-14 到期的物资也标「紧急」）。
 *
 * 这里把「距今多少天」「按周 / 季度分组」换成求值器真能算的写法：
 *  - 天数用「日序号」相减（儒略日公式，只用 YEAR / MONTH / DAY / FLOOR），精确到天，跨月、跨年、闰年都对，
 *    已在开发服真实求值器上逐条核对（今天、明天、昨天、跨月、跨年、闰年 2 月 28 / 29 日、平年 2 月、已过期、空值）；
 *  - 日期为空时给一个很大的天数（99999），不会被当成「已过期」；F5（HK5 H9）：写成 INT(99999)，求值结果是数，
 *    和有日期时的天数同一类型（以前是字符串 '99999'，靠清洗节点按列类型转回整数）；INT 走求值器的数学函数，不碰裸数字分支那条坏正则；
 *  - IF 分支上的数字一律带引号（求值器对裸数字分支会走进一条写坏的正则，见 DataFlowBuilder::quoteBareNumericBranches）。
 */
final class PlatformFormula
{
    /** 日期为空时的天数：比任何预警窗口都大，筛选「N 天内」时自然被排除 */
    public const EMPTY_DAYS = 99999;

    /**
     * 日期的「日序号」：公历日期换成连续的整数天（儒略日公式去掉常数项），两个序号相减就是精确的相差天数，
     * 跨月、跨年、闰年 2 月都对。求值器没有 DATEDIFF / 时间戳函数，但 YEAR / MONTH / DAY / FLOOR 和四则运算都认。
     *   a = FLOOR((14-月)/12)（1、2 月为 1，其余 0）；y = 年 - a；m = 月 + 12a - 3（3 月为 0 … 2 月为 11）
     *   序号 = 日 + FLOOR((153m+2)/5) + 365y + FLOOR(y/4) - FLOOR(y/100) + FLOOR(y/400)
     * 只取日期部分：NOW() 带时分秒也按当天算（求值器的 NOW() 已按业务时区 Asia/Shanghai）。
     */
    public static function serial(string $ref): string
    {
        $a = "FLOOR((14-MONTH({$ref}))/12)";
        $y = "(YEAR({$ref})-{$a})";

        return "(DAY({$ref})+FLOOR((153*(MONTH({$ref})+12*{$a}-3)+2)/5)+365*{$y}+FLOOR({$y}/4)-FLOOR({$y}/100)+FLOOR({$y}/400))";
    }

    /**
     * 到期日距今天还有多少天（今天到期是 0，过了期是负数），精确到天。$ref 是 [字段code] 形式的引用。
     */
    public static function daysUntil(string $ref): string
    {
        return "IF(YEAR({$ref})>0,".self::serial($ref).'-'.self::serial('NOW()').','.self::emptyDays().')';
    }

    /** 从某天到今天过了多少天（今天之前是正数），精确到天 */
    public static function daysSince(string $ref): string
    {
        return "IF(YEAR({$ref})>0,".self::serial('NOW()').'-'.self::serial($ref).','.self::emptyDays().')';
    }

    /** 日期为空时的天数，写成求值器算得出数的样子（不是字符串） */
    private static function emptyDays(): string
    {
        return 'INT('.self::EMPTY_DAYS.')';
    }

    /** 两个日期之间隔了多少天（$to - $from），精确到天；任一为空给 0 */
    public static function daysBetween(string $from, string $to): string
    {
        return "IF(AND(YEAR({$from})>0,YEAR({$to})>0),".self::serial($to).'-'.self::serial($from).',INT(0))';
    }

    /**
     * 日期按粒度变成分组用的文字。
     *
     * @param  string  $grain  day / week / month / quarter / year
     */
    public static function grain(string $ref, string $grain): string
    {
        return match ($grain) {
            'day' => "DATE_FORMAT({$ref},'%Y-%m-%d')",
            'year' => "DATE_FORMAT({$ref},'%Y')",
            'quarter' => "IF(YEAR({$ref})>0,CONCAT(YEAR({$ref}),'-Q',IFS(MONTH({$ref})<=3,'1',MONTH({$ref})<=6,'2',MONTH({$ref})<=9,'3',TRUE(),'4')),'未填')",
            // 求值器没有 WEEKNUM：按「年内第几天 ÷ 7」近似成年内第几周，两位数补零好排序
            'week' => "IF(YEAR({$ref})>0,CONCAT(YEAR({$ref}),'-W',IF(FLOOR(((MONTH({$ref})-1)*30.44+DAY({$ref})-1)/7)<9,'0',''),FLOOR(((MONTH({$ref})-1)*30.44+DAY({$ref})-1)/7)+1),'未填')",
            default => "DATE_FORMAT({$ref},'%Y-%m')",
        };
    }

    /** 粒度的中文后缀：「发现日期」按月 →「发现月份」 */
    public static function grainLabel(string $grain): string
    {
        return match ($grain) {
            'day' => '日期',
            'week' => '周次',
            'quarter' => '季度',
            'year' => '年份',
            default => '月份',
        };
    }

    /**
     * 「某一项等于某个值」记 1，否则记 0。$values 给多个时任一相等就算。
     *
     * @param  list<string>  $values
     */
    public static function flag(string $ref, array $values, bool $negate = false): string
    {
        $values = array_values(array_filter(array_map(static fn ($v): string => str_replace("'", '', trim((string) $v)), $values), static fn (string $v): bool => $v !== ''));

        if ($values === []) {
            return "IF(YEAR(NOW())>0,'0','0')";
        }

        $tests = array_map(static fn (string $v): string => "{$ref}='{$v}'", $values);
        $cond = count($tests) === 1 ? $tests[0] : 'OR('.implode(',', $tests).')';
        [$yes, $no] = $negate ? ["'0'", "'1'"] : ["'1'", "'0'"];

        return "IF({$cond},{$yes},{$no})";
    }

    /** 「某个算式满足比较」记 1，否则 0（例：剩余天数 < 0 → 已过期） */
    public static function flagWhen(string $expression, string $operator, float|int $value): string
    {
        $operator = in_array($operator, ['<', '<=', '>', '>=', '=', '!='], true) ? $operator : '<';

        return "IF(({$expression}){$operator}".self::number($value).",'1','0')";
    }

    /**
     * 知识包、旧蓝图里写的 DATEDIFF 换成求值器真能算的写法，方向同 Excel / MySQL：DATEDIFF(A, B) = A − B（天）。
     *  - DATEDIFF([x],TODAY()) → 距今还有几天（daysUntil，空日期给 99999）；
     *  - DATEDIFF(TODAY(),[x]) → 已过几天（daysSince，空日期给 99999）；
     *  - jdy2-g6：DATEDIFF([a],[b]) 两个日期相减 → daysBetween（任一为空给 0）。以前不改写，整段按 0 算，
     *    项目管理「任务排期明细」的工期天数全是 0。
     * 别的写法原样留着。
     */
    public static function rewrite(string $expression): string
    {
        if (stripos($expression, 'DATEDIFF') === false && stripos($expression, 'TODAY') === false) {
            return $expression;
        }

        $out = (string) preg_replace_callback(
            '/DATEDIFF\(\s*(\[[^\]]+\])\s*,\s*(?:TODAY|NOW)\(\s*\)\s*\)/i',
            static fn (array $m): string => '('.self::daysUntil($m[1]).')',
            $expression,
        );

        $out = (string) preg_replace_callback(
            '/DATEDIFF\(\s*(?:TODAY|NOW)\(\s*\)\s*,\s*(\[[^\]]+\])\s*\)/i',
            static fn (array $m): string => '('.self::daysSince($m[1]).')',
            $out,
        );

        $out = (string) preg_replace_callback(
            '/DATEDIFF\(\s*(\[[^\]]+\])\s*,\s*(\[[^\]]+\])\s*\)/i',
            static fn (array $m): string => '('.self::daysBetween($m[2], $m[1]).')',
            $out,
        );

        // 剩下单独出现的 TODAY() 当成 NOW()：DATE_FORMAT(NOW(),...) / YEAR(NOW()) 求值器都认
        return (string) preg_replace('/TODAY\(\s*\)/i', 'NOW()', $out);
    }

    private static function number(float|int $value): string
    {
        return is_int($value) || floor($value) === $value ? (string) (int) $value : rtrim(rtrim(sprintf('%.4F', $value), '0'), '.');
    }
}
