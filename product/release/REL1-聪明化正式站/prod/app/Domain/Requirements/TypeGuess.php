<?php

namespace App\Domain\Requirements;

/**
 * 看列名和取值，猜这一列在表单里该用什么控件（契约 30 · 第 3 节第 4 条）。
 *
 * 只在用户没有明说的时候用；用户说了就以用户为准。
 */
final class TypeGuess
{
    public const ENUM = 'enum';

    public const DATE = 'date';

    public const DATETIME = 'datetime';

    public const MONEY = 'money';

    public const NUMBER = 'number';

    public const PHONE = 'phone';

    public const IDCARD = 'idcard';

    public const EMAIL = 'email';

    public const MEMBER = 'member';

    public const PERSON = 'person';

    public const DEPARTMENT = 'department';

    public const ATTACHMENT = 'attachment';

    public const IMAGE = 'image';

    public const LONG_TEXT = 'long_text';

    public const TEXT = 'text';

    /** 去重后不超过这么多、而且明显重复，才当成单选 */
    private const ENUM_MAX = 20;

    /**
     * @param  list<string>  $distinct
     * @param  bool  $listed  取值是用户列举出来的（「状态：在用、停用」），不需要靠重复判断
     */
    public static function guess(string $name, array $distinct, int $distinctCount, int $filled, bool $listed = false): string
    {
        if ($listed) {
            return $distinctCount >= 2 && $distinctCount <= 200 ? self::ENUM : self::TEXT;
        }

        $has = static fn (string $pattern): bool => preg_match($pattern, $name) === 1;
        $share = static function (callable $test) use ($distinct): float {
            $sample = array_slice($distinct, 0, 200);

            return $sample === [] ? 0.0 : count(array_filter($sample, $test)) / count($sample);
        };

        if ($share(static fn (string $v): bool => preg_match('/^\+?(86)?[\s-]?1[3-9]\d{9}$/', $v) === 1) >= 0.7 || $has('/手机|电话|联系方式/u')) {
            return self::PHONE;
        }
        if ($share(static fn (string $v): bool => preg_match('/^\d{17}[\dXx]$/', $v) === 1) >= 0.7 || $has('/身份证/u')) {
            return self::IDCARD;
        }
        if ($share(static fn (string $v): bool => filter_var($v, FILTER_VALIDATE_EMAIL) !== false) >= 0.7) {
            return self::EMAIL;
        }
        if ($has('/(照片|图片|相片|截图)$/u')) {
            return self::IMAGE;
        }
        if ($has('/(附件|文件|扫描件)$/u')) {
            return self::ATTACHMENT;
        }
        if ($share(self::isDate(...)) >= 0.8 || ($distinct === [] && $has('/(日期|时间)$/u'))) {
            return $share(static fn (string $v): bool => preg_match('/\d:\d{2}/', $v) === 1) >= 0.5 ? self::DATETIME : self::DATE;
        }

        $numeric = $share(static fn (string $v): bool => self::isNumber($v));

        if ($numeric >= 0.8 || $distinct === []) {
            if ($has('/金额|单价|总价|价格|费用|工资|薪|货款|成本|预算|余额|收入|支出|(款|费)$/u')) {
                return self::MONEY;
            }
            if ($numeric >= 0.8 && ! $has('/编号|编码|代码|单号|序号|工号|批号/u')) {
                return self::NUMBER;
            }
        }
        if ($has('/部门$/u')) {
            return self::DEPARTMENT;
        }
        if ($has('/(负责人|经办人|申请人|审批人|责任人|审核人|登记人|操作人|填报人|检查人|巡检人|保管人|领用人|制单人)$/u')) {
            return self::MEMBER;
        }
        if ($has('/(姓名|联系人|客户经理)$/u')) {
            return self::PERSON;
        }
        // 「明显重复」：平均每个取值出现两次以上
        if ($distinctCount >= 2 && $distinctCount <= self::ENUM_MAX && $filled >= max(4, $distinctCount * 2)
            && $share(static fn (string $v): bool => mb_strlen($v) <= 20) >= 0.95) {
            return self::ENUM;
        }
        if ($share(static fn (string $v): bool => mb_strlen($v) > 40) >= 0.3) {
            return self::LONG_TEXT;
        }

        return self::TEXT;
    }

    /**
     * 对应的表单字段写法（模型契约里的写法，交给 FieldNormalizer）。
     *
     * @return array<string, mixed>
     */
    public static function fieldSpec(string $guess): array
    {
        return match ($guess) {
            self::ENUM => ['type' => 'select'],
            self::DATE => ['type' => 'date_time', 'format' => 'YYYY-MM-DD'],
            self::DATETIME => ['type' => 'date_time', 'format' => 'YYYY-MM-DD HH:mm'],
            self::MONEY => ['type' => 'number', 'semantic' => 'money', 'precision' => 2],
            self::NUMBER => ['type' => 'number'],
            self::MEMBER => ['type' => 'member_picker'],
            self::DEPARTMENT => ['type' => 'department_picker'],
            self::ATTACHMENT => ['type' => 'attachment'],
            self::IMAGE => ['type' => 'image_upload'],
            self::LONG_TEXT => ['type' => 'textarea'],
            default => ['type' => 'input_text'],
        };
    }

    /** 给人看的叫法 */
    public static function label(string $guess): string
    {
        return match ($guess) {
            self::ENUM => '单选下拉',
            self::DATE => '日期',
            self::DATETIME => '日期时间',
            self::MONEY => '金额',
            self::NUMBER => '数字',
            self::PHONE => '手机号（单行文本）',
            self::MEMBER => '选人员',
            self::DEPARTMENT => '选部门',
            self::ATTACHMENT => '附件上传',
            self::IMAGE => '图片上传',
            self::LONG_TEXT => '多行文本',
            default => '单行文本',
        };
    }

    /** 个人信息列：提示词里不放样例（选项仍由程序在本地取） */
    public static function isPersonal(string $guess): bool
    {
        return in_array($guess, [self::PHONE, self::IDCARD, self::EMAIL, self::PERSON, self::MEMBER], true);
    }

    public static function isDate(string $v): bool
    {
        return preg_match('#^(19|20)\d{2}\s*[-/.年]\s*(0?[1-9]|1[0-2])\s*([-/.月]\s*(0?[1-9]|[12]\d|3[01])\s*日?)?(\s+\d{1,2}:\d{2}(:\d{2})?)?$#u', trim($v)) === 1;
    }

    public static function isNumber(string $v): bool
    {
        return preg_match('/^[¥￥$]?\s*-?\d{1,3}(,\d{3})*(\.\d+)?\s*(元|%)?$|^-?\d+(\.\d+)?\s*(元|%)?$/u', trim($v)) === 1;
    }

    /** 像列名而不像数据。「部门」是列名，「生产部」不是 */
    public static function isColumnName(string $v): bool
    {
        return preg_match('/(名称|名字|姓名|类型|类别|种类|分类|编号|编码|代码|状态|等级|级别|清单|列表|目录|单位|部门|科室|岗位|职务|职位|地区|区域|城市|省份|项目|品牌|型号|规格|选项|来源|渠道|方式|阶段|原因|结果|日期|时间|金额|备注)$/u', trim($v)) === 1
            || preg_match('/^(name|type|category|department|status|option|value|code)s?$/i', trim($v)) === 1;
    }
}
