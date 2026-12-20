<?php

namespace App\Domain\Forms;

/**
 * 数据管理列表的百分比显示文本。
 *
 * 与前端 formatNumberDisplayText / number-text 同一套文本规则：
 * 先把小数点右移两位，再归一化；开启保留小数时按指定精度逢五进一、远离零，并补零。
 * 科学计数法只改指数，不展开，含 e 时不再按小数位取整。百分比不加千分符，最后加 %。
 * 数值 BSON 先改写成与 JavaScript String() 相同的十进制/科学计数法分界，再走上述文本规则。
 * 已经是字符串的存量值不重新解析。空值显示空串。精度在显示时上限 100，与当前列表函数一致。
 */
class PercentDisplayText
{
    private const NUMBER_PATTERN = '^([+-]?)(\d+(?:\.\d*)?|\.\d+)(?:[eE]([+-]?\d+))?$';

    /**
     * @param  array<string, mixed>  $specialSettings
     * @return array{formatType: string, decimalEnabled: bool, precision: int}
     */
    public static function readSettings(array $specialSettings): array
    {
        $format = $specialSettings['formatType'] ?? '';
        if ($format === '' || $format === null || $format === false) {
            $format = $specialSettings['numberFormat'] ?? 'number';
        }
        $precisionRaw = $specialSettings['precision'] ?? null;
        if ($precisionRaw === null || $precisionRaw === '') {
            $precision = 0;
        } else {
            $precisionNumber = is_numeric($precisionRaw) ? (float) $precisionRaw : NAN;
            $precision = is_finite($precisionNumber) ? max(0, (int) $precisionNumber) : 0;
        }
        $decimalEnabled = is_bool($specialSettings['decimalEnabled'] ?? null)
            ? $specialSettings['decimalEnabled']
            : (bool) ($specialSettings['keepDecimalDigits'] ?? false);

        return [
            'formatType' => (string) $format === 'percent' ? 'percent' : 'number',
            'decimalEnabled' => $decimalEnabled,
            'precision' => $precision,
        ];
    }

    /**
     * 字段键与列表一致：code 为空时用 id。只收录 type=number 且格式为百分比的字段。
     *
     * @param  array<int, mixed>  $fieldSchema
     * @return array<string, array{formatType: string, decimalEnabled: bool, precision: int}>
     */
    public static function indexFromFieldSchema(array $fieldSchema): array
    {
        $indexed = [];
        foreach ($fieldSchema as $field) {
            if (! is_array($field) || (string) ($field['type'] ?? '') !== 'number') {
                continue;
            }
            $settings = self::readSettings(is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : []);
            if ($settings['formatType'] !== 'percent') {
                continue;
            }
            $code = trim((string) ($field['code'] ?? ''));
            $id = trim((string) ($field['id'] ?? ''));
            $key = $code !== '' ? $code : $id;
            if ($key !== '') {
                $indexed[$key] = $settings;
            }
        }

        return $indexed;
    }

    /**
     * @param  array{formatType?: string, decimalEnabled?: bool, precision?: int}  $settings
     */
    public static function format(mixed $value, array $settings): string
    {
        if ($value === '' || $value === null) {
            return '';
        }
        $text = self::valueToText($value);
        if (($settings['formatType'] ?? 'number') === 'percent') {
            $text = self::shiftNumberText($text, 2);
        }
        $text = self::normalizeNumberText($text);
        if (($settings['decimalEnabled'] ?? false) === true) {
            $text = self::fixNumberTextDecimals($text, min(100, (int) ($settings['precision'] ?? 0)));
        }
        if (($settings['formatType'] ?? 'number') === 'percent') {
            return $text.'%';
        }

        return $text;
    }

    /**
     * 百分比显示文本的聚合表达式。舍入在数字字符串上进位，不使用 $round。
     *
     * @param  array{formatType?: string, decimalEnabled?: bool, precision?: int}  $settings
     * @return array<string, mixed>
     */
    public static function mongoExpr(string $path, array $settings): array
    {
        $precision = min(100, max(0, (int) ($settings['precision'] ?? 0)));
        $decimalEnabled = ($settings['decimalEnabled'] ?? false) === true;

        return ['$let' => [
            'vars' => ['stored' => self::storedTextExpr($path)],
            'in' => ['$cond' => [
                ['$eq' => ['$$stored', '']],
                '',
                ['$concat' => [
                    self::finalizeExpr('$$stored', $decimalEnabled, $precision),
                    '%',
                ]],
            ]],
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function storedTextExpr(string $path): array
    {
        return ['$let' => [
            'vars' => ['raw' => '$'.$path],
            'in' => ['$switch' => [
                'branches' => [
                    [
                        'case' => ['$in' => [['$type' => '$$raw'], ['missing', 'null', 'undefined']]],
                        'then' => '',
                    ],
                    [
                        'case' => ['$eq' => [['$type' => '$$raw'], 'string']],
                        'then' => '$$raw',
                    ],
                    [
                        'case' => ['$in' => [['$type' => '$$raw'], ['double', 'int', 'long', 'decimal']]],
                        'then' => self::jsNumberTextExpr(['$convert' => [
                            'input' => '$$raw',
                            'to' => 'string',
                            'onError' => '',
                            'onNull' => '',
                        ]]),
                    ],
                ],
                'default' => '',
            ]],
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function finalizeExpr(string $input, bool $decimalEnabled, int $precision): array
    {
        $shifted = self::shiftExpr($input, 2);
        $normalized = self::normalizeExpr($shifted);
        if (! $decimalEnabled) {
            return $normalized;
        }

        return self::fixDecimalsExpr($normalized, $precision);
    }

    /**
     * @return array<string, mixed>
     */
    private static function shiftExpr(string $input, int $places): array
    {
        return ['$let' => [
            'vars' => ['found' => ['$regexFind' => ['input' => $input, 'regex' => self::NUMBER_PATTERN]]],
            'in' => ['$cond' => [
                ['$eq' => ['$$found', null]],
                $input,
                ['$let' => [
                    'vars' => [
                        'sign' => ['$ifNull' => [['$arrayElemAt' => ['$$found.captures', 0]], '']],
                        'body' => ['$ifNull' => [['$arrayElemAt' => ['$$found.captures', 1]], '']],
                        'exp' => ['$arrayElemAt' => ['$$found.captures', 2]],
                    ],
                    'in' => ['$cond' => [
                        ['$and' => [
                            ['$ne' => ['$$exp', null]],
                            ['$ne' => ['$$exp', '']],
                        ]],
                        ['$concat' => ['$$sign', '$$body', 'e', self::addToExponentExpr('$$exp', $places)]],
                        ['$concat' => ['$$sign', self::shiftPlainBodyExpr('$$body', $places)]],
                    ]],
                ]],
            ]],
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function addToExponentExpr(string $exponent, int $places): array
    {
        return ['$toString' => ['$add' => [
            ['$convert' => [
                'input' => ['$replaceAll' => ['input' => $exponent, 'find' => '+', 'replacement' => '']],
                'to' => 'int',
                'onError' => 0,
                'onNull' => 0,
            ]],
            $places,
        ]]];
    }

    /**
     * Mongo $convert 的 double 文本和 JavaScript String() 的分界不同：
     * 1e-6、1e20 在 Mongo 里是科学计数法，在列表里是普通小数。
     * 指数落在 -6 到 20 时展开成小数；更极端的指数保留科学计数法，只由后续移位改指数。
     * 调用方只把数值类型的转换结果传进来，存成字符串的值不走这里。
     *
     * @param  string|array<string, mixed>  $text
     * @return array<string, mixed>
     */
    private static function jsNumberTextExpr(string|array $text): array
    {
        return ['$let' => [
            'vars' => ['found' => ['$regexFind' => [
                'input' => $text,
                'regex' => '^([+-]?)(\\d+(?:\\.\\d+)?)[eE]([+-]?\\d+)$',
            ]]],
            'in' => ['$cond' => [
                ['$eq' => ['$$found', null]],
                $text,
                ['$let' => [
                    'vars' => [
                        'sign' => ['$ifNull' => [['$arrayElemAt' => ['$$found.captures', 0]], '']],
                        'body' => ['$ifNull' => [['$arrayElemAt' => ['$$found.captures', 1]], '']],
                        'exp' => ['$convert' => [
                            'input' => ['$replaceAll' => [
                                'input' => ['$ifNull' => [['$arrayElemAt' => ['$$found.captures', 2]], '0']],
                                'find' => '+',
                                'replacement' => '',
                            ]],
                            'to' => 'int',
                            'onError' => 0,
                            'onNull' => 0,
                        ]],
                    ],
                    'in' => ['$cond' => [
                        ['$and' => [
                            ['$gte' => ['$$exp', -6]],
                            ['$lte' => ['$$exp', 20]],
                        ]],
                        ['$concat' => [
                            ['$cond' => [['$eq' => ['$$sign', '-']], '-', '']],
                            self::shiftPlainBodyExpr('$$body', '$$exp'),
                        ]],
                        $text,
                    ]],
                ]],
            ]],
        ]];
    }

    /**
     * @param  int|string|array<string, mixed>  $places
     * @return array<string, mixed>
     */
    private static function shiftPlainBodyExpr(string $body, int|string|array $places): array
    {
        return ['$let' => [
            'vars' => ['dot' => ['$indexOfCP' => [$body, '.']]],
            'in' => ['$let' => [
                'vars' => [
                    'integer' => ['$cond' => [
                        ['$lt' => ['$$dot', 0]],
                        $body,
                        ['$substrCP' => [$body, 0, '$$dot']],
                    ]],
                    'fraction' => ['$cond' => [
                        ['$lt' => ['$$dot', 0]],
                        '',
                        ['$substrCP' => [$body, ['$add' => ['$$dot', 1]], ['$strLenCP' => $body]]],
                    ]],
                ],
                'in' => self::shiftDigitsExpr('$$integer', '$$fraction', $places),
            ]],
        ]];
    }

    /**
     * @param  int|string|array<string, mixed>  $places
     * @return array<string, mixed>
     */
    private static function shiftDigitsExpr(string $integer, string $fraction, int|string|array $places): array
    {
        // 百分比固定右移 2 位；把 Mongo 科学计数法展开成 JavaScript 小数时最多补 20 个零。
        $zeros = str_repeat('0', 24);

        return ['$let' => [
            'vars' => [
                'digits' => ['$concat' => [$integer, $fraction]],
                'point' => ['$add' => [['$strLenCP' => $integer], $places]],
            ],
            'in' => ['$let' => [
                'vars' => ['moved' => ['$let' => [
                    'vars' => ['digitLen' => ['$strLenCP' => '$$digits']],
                    'in' => ['$cond' => [
                        ['$lte' => ['$$point', 0]],
                        ['$concat' => [
                            '0.',
                            ['$substrCP' => [$zeros, 0, ['$subtract' => [0, '$$point']]]],
                            '$$digits',
                        ]],
                        ['$cond' => [
                            ['$gte' => ['$$point', '$$digitLen']],
                            ['$concat' => [
                                '$$digits',
                                ['$substrCP' => [$zeros, 0, ['$subtract' => ['$$point', '$$digitLen']]]],
                            ]],
                            ['$concat' => [
                                ['$substrCP' => ['$$digits', 0, '$$point']],
                                '.',
                                ['$substrCP' => ['$$digits', '$$point', '$$digitLen']],
                            ]],
                        ]],
                    ]],
                ]]],
                'in' => self::stripLeadingZerosExpr('$$moved'),
            ]],
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function stripLeadingZerosExpr(string $text): array
    {
        return ['$let' => [
            'vars' => ['hit' => ['$regexFind' => ['input' => $text, 'regex' => '^(0+)(\d.*)$']]],
            'in' => ['$cond' => [
                ['$eq' => ['$$hit', null]],
                $text,
                ['$ifNull' => [['$arrayElemAt' => ['$$hit.captures', 1]], $text]],
            ]],
        ]];
    }

    /**
     * @param  string|array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function normalizeExpr(string|array $input): array
    {
        return ['$let' => [
            'vars' => [
                'lower' => ['$toLower' => $input],
            ],
            'in' => ['$let' => [
                'vars' => ['found' => ['$regexFind' => ['input' => '$$lower', 'regex' => self::NUMBER_PATTERN]]],
                'in' => ['$cond' => [
                    ['$eq' => ['$$found', null]],
                    $input,
                    ['$let' => [
                        'vars' => [
                            'sign' => ['$ifNull' => [['$arrayElemAt' => ['$$found.captures', 0]], '']],
                            'body' => ['$ifNull' => [['$arrayElemAt' => ['$$found.captures', 1]], '']],
                            'exp' => ['$arrayElemAt' => ['$$found.captures', 2]],
                        ],
                        'in' => ['$let' => [
                            'vars' => ['dot' => ['$indexOfCP' => ['$$body', '.']]],
                            'in' => ['$let' => [
                                'vars' => [
                                    'whole' => self::trimIntegerZerosExpr(['$cond' => [
                                        ['$lt' => ['$$dot', 0]],
                                        '$$body',
                                        ['$substrCP' => ['$$body', 0, '$$dot']],
                                    ]]),
                                    'decimal' => self::trimFractionZerosExpr(['$cond' => [
                                        ['$lt' => ['$$dot', 0]],
                                        '',
                                        ['$substrCP' => ['$$body', ['$add' => ['$$dot', 1]], ['$strLenCP' => '$$body']]],
                                    ]]),
                                ],
                                'in' => ['$cond' => [
                                    ['$and' => [
                                        ['$eq' => ['$$whole', '0']],
                                        ['$eq' => ['$$decimal', '']],
                                    ]],
                                    '0',
                                    ['$let' => [
                                        'vars' => ['mantissa' => ['$concat' => [
                                            ['$cond' => [['$eq' => ['$$sign', '-']], '-', '']],
                                            '$$whole',
                                            ['$cond' => [
                                                ['$eq' => ['$$decimal', '']],
                                                '',
                                                ['$concat' => ['.', '$$decimal']],
                                            ]],
                                        ]]],
                                        'in' => ['$cond' => [
                                            ['$or' => [
                                                ['$eq' => ['$$exp', null]],
                                                ['$eq' => ['$$exp', '']],
                                            ]],
                                            '$$mantissa',
                                            ['$concat' => ['$$mantissa', 'e', self::addToExponentExpr('$$exp', 0)]],
                                        ]],
                                    ]],
                                ]],
                            ]],
                        ]],
                    ]],
                ]],
            ]],
        ]];
    }

    /**
     * @param  array<string, mixed>  $integer
     * @return array<string, mixed>
     */
    private static function trimIntegerZerosExpr(array $integer): array
    {
        return ['$let' => [
            'vars' => ['hit' => ['$regexFind' => ['input' => $integer, 'regex' => '^0*([1-9]\d*)?$']]],
            'in' => ['$let' => [
                'vars' => ['whole' => ['$ifNull' => [['$arrayElemAt' => ['$$hit.captures', 0]], '']]],
                'in' => ['$cond' => [
                    ['$in' => ['$$whole', [null, '']]],
                    '0',
                    '$$whole',
                ]],
            ]],
        ]];
    }

    /**
     * @param  array<string, mixed>  $fraction
     * @return array<string, mixed>
     */
    private static function trimFractionZerosExpr(array $fraction): array
    {
        return ['$let' => [
            'vars' => ['hit' => ['$regexFind' => ['input' => $fraction, 'regex' => '^(\d+?)0*$']]],
            'in' => ['$cond' => [
                ['$or' => [
                    ['$eq' => ['$$hit', null]],
                    ['$eq' => [$fraction, '']],
                ]],
                '',
                ['$let' => [
                    'vars' => ['head' => ['$ifNull' => [['$arrayElemAt' => ['$$hit.captures', 0]], '']]],
                    'in' => ['$cond' => [
                        ['$regexMatch' => ['input' => '$$head', 'regex' => '^0+$']],
                        '',
                        '$$head',
                    ]],
                ]],
            ]],
        ]];
    }

    /**
     * @param  string|array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function fixDecimalsExpr(string|array $input, int $digits): array
    {
        return ['$let' => [
            'vars' => ['rounded' => self::roundExpr($input, $digits)],
            'in' => ['$cond' => [
                ['$or' => [
                    ['$eq' => [$digits, 0]],
                    ['$regexMatch' => ['input' => '$$rounded', 'regex' => 'e']],
                    ['$not' => [['$regexMatch' => ['input' => '$$rounded', 'regex' => self::NUMBER_PATTERN]]]],
                ]],
                '$$rounded',
                ['$let' => [
                    'vars' => ['dot' => ['$indexOfCP' => ['$$rounded', '.']]],
                    'in' => ['$let' => [
                        'vars' => [
                            'integer' => ['$cond' => [
                                ['$lt' => ['$$dot', 0]],
                                '$$rounded',
                                ['$substrCP' => ['$$rounded', 0, '$$dot']],
                            ]],
                            'fraction' => ['$cond' => [
                                ['$lt' => ['$$dot', 0]],
                                '',
                                ['$substrCP' => ['$$rounded', ['$add' => ['$$dot', 1]], ['$strLenCP' => '$$rounded']]],
                            ]],
                        ],
                        'in' => ['$concat' => [
                            '$$integer',
                            '.',
                            '$$fraction',
                            ['$substrCP' => [str_repeat('0', 100), 0, ['$max' => [0, ['$subtract' => [$digits, ['$strLenCP' => '$$fraction']]]]]]],
                        ]],
                    ]],
                ]],
            ]],
        ]];
    }

    /**
     * @param  string|array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function roundExpr(string|array $input, int $digits): array
    {
        return ['$let' => [
            'vars' => ['source' => $input],
            'in' => ['$cond' => [
                ['$or' => [
                    ['$regexMatch' => ['input' => '$$source', 'regex' => 'e']],
                    ['$not' => [['$regexMatch' => ['input' => '$$source', 'regex' => self::NUMBER_PATTERN]]]],
                ]],
                '$$source',
                ['$let' => [
                    'vars' => [
                        'negative' => ['$eq' => [['$substrCP' => ['$$source', 0, 1]], '-']],
                    ],
                    'in' => ['$let' => [
                        'vars' => ['abs' => ['$cond' => [
                            ['$or' => [
                                '$$negative',
                                ['$eq' => [['$substrCP' => ['$$source', 0, 1]], '+']],
                            ]],
                            ['$substrCP' => ['$$source', 1, ['$strLenCP' => '$$source']]],
                            '$$source',
                        ]]],
                        'in' => ['$let' => [
                            'vars' => ['dot' => ['$indexOfCP' => ['$$abs', '.']]],
                            'in' => ['$let' => [
                                'vars' => [
                                    'integer' => ['$cond' => [
                                        ['$lt' => ['$$dot', 0]],
                                        '$$abs',
                                        ['$substrCP' => ['$$abs', 0, '$$dot']],
                                    ]],
                                    'fraction' => ['$cond' => [
                                        ['$lt' => ['$$dot', 0]],
                                        '',
                                        ['$substrCP' => ['$$abs', ['$add' => ['$$dot', 1]], ['$strLenCP' => '$$abs']]],
                                    ]],
                                ],
                                'in' => ['$cond' => [
                                    ['$lte' => [['$strLenCP' => '$$fraction'], $digits]],
                                    '$$source',
                                    self::roundCutExpr('$$negative', '$$integer', '$$fraction', $digits),
                                ]],
                            ]],
                        ]],
                    ]],
                ]],
            ]],
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function roundCutExpr(string $negative, string $integer, string $fraction, int $digits): array
    {
        return ['$let' => [
            'vars' => [
                'kept' => ['$let' => [
                    'vars' => ['raw' => ['$concat' => [
                        $integer,
                        ['$substrCP' => [$fraction, 0, $digits]],
                    ]]],
                    'in' => ['$cond' => [['$eq' => ['$$raw', '']], '0', '$$raw']],
                ]],
                'mark' => ['$substrCP' => [$fraction, $digits, 1]],
            ],
            'in' => ['$let' => [
                'vars' => ['next' => ['$cond' => [
                    ['$gte' => ['$$mark', '5']],
                    self::incrementDigitStringExpr('$$kept'),
                    '$$kept',
                ]]],
                'in' => self::normalizeExpr(['$concat' => [
                    ['$cond' => [$negative, '-', '']],
                    ['$cond' => [
                        ['$gt' => [$digits, 0]],
                        ['$let' => [
                            'vars' => ['point' => ['$subtract' => [['$strLenCP' => '$$next'], $digits]]],
                            'in' => ['$concat' => [
                                ['$substrCP' => ['$$next', 0, '$$point']],
                                '.',
                                ['$substrCP' => ['$$next', '$$point', $digits]],
                            ]],
                        ]],
                        '$$next',
                    ]],
                ]]),
            ]],
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function incrementDigitStringExpr(string $digits): array
    {
        return ['$let' => [
            'vars' => ['chars' => ['$map' => [
                'input' => ['$range' => [0, ['$strLenCP' => $digits]]],
                'as' => 'i',
                'in' => ['$substrCP' => [$digits, '$$i', 1]],
            ]]],
            'in' => ['$let' => [
                'vars' => ['reduced' => ['$reduce' => [
                    'input' => ['$reverseArray' => '$$chars'],
                    'initialValue' => ['out' => [], 'carry' => 1],
                    'in' => ['$let' => [
                        'vars' => ['sum' => ['$add' => [['$toInt' => '$$this'], '$$value.carry']]],
                        'in' => [
                            'out' => ['$concatArrays' => [
                                [['$toString' => ['$mod' => ['$$sum', 10]]]],
                                '$$value.out',
                            ]],
                            'carry' => ['$floor' => ['$divide' => ['$$sum', 10]]],
                        ],
                    ]],
                ]]],
                'in' => ['$concat' => [
                    ['$cond' => [['$eq' => ['$$reduced.carry', 1]], '1', '']],
                    ['$reduce' => [
                        'input' => '$$reduced.out',
                        'initialValue' => '',
                        'in' => ['$concat' => ['$$value', '$$this']],
                    ]],
                ]],
            ]],
        ]];
    }

    private static function valueToText(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (! is_finite($value)) {
                return '';
            }
            $encoded = json_encode($value);

            return is_string($encoded) ? $encoded : '';
        }
        if (is_string($value)) {
            return $value;
        }

        return '';
    }

    private static function isNumberText(string $value): bool
    {
        return preg_match('/'.self::NUMBER_PATTERN.'/i', $value) === 1;
    }

    private static function shiftNumberText(string $value, int $places): string
    {
        if (! self::isNumberText($value)) {
            return $value;
        }
        if (preg_match('/^(.+?)[eE]([+-]?\d+)$/', $value, $matched) === 1) {
            return $matched[1].'e'.((int) $matched[2] + $places);
        }
        $sign = preg_match('/^[+-]/', $value) === 1 ? $value[0] : '';
        $unsigned = $sign !== '' ? substr($value, 1) : $value;
        [$integer, $fraction] = array_pad(explode('.', $unsigned, 2), 2, '');
        $digits = $integer.$fraction;
        $point = strlen($integer) + $places;
        if ($point <= 0) {
            $result = '0.'.str_repeat('0', -$point).$digits;
        } elseif ($point >= strlen($digits)) {
            $result = $digits.str_repeat('0', $point - strlen($digits));
        } else {
            $result = substr($digits, 0, $point).'.'.substr($digits, $point);
        }

        $stripped = preg_replace('/^0+(?=\d)/', '', $result);

        return $sign.(is_string($stripped) ? $stripped : $result);
    }

    private static function normalizeNumberText(string $value): string
    {
        if (! self::isNumberText($value)) {
            return $value;
        }
        $parts = explode('e', strtolower($value), 2);
        $mantissa = $parts[0];
        $exponent = $parts[1] ?? null;
        $negative = str_starts_with($mantissa, '-');
        [$integer, $fraction] = array_pad(explode('.', ltrim($mantissa, '+-'), 2), 2, '');
        $whole = ltrim($integer, '0');
        if ($whole === '') {
            $whole = '0';
        }
        $decimal = rtrim($fraction, '0');
        if ($whole === '0' && $decimal === '') {
            return '0';
        }
        $normalized = ($negative ? '-' : '').$whole.($decimal !== '' ? '.'.$decimal : '');
        if ($exponent === null) {
            return $normalized;
        }

        return $normalized.'e'.(string) (int) $exponent;
    }

    private static function roundNumberText(string $value, int $digits): string
    {
        if (! self::isNumberText($value) || str_contains(strtolower($value), 'e')) {
            return $value;
        }
        $negative = str_starts_with($value, '-');
        [$integer, $fraction] = array_pad(explode('.', ltrim($value, '+-'), 2), 2, '');
        if (strlen($fraction) <= $digits) {
            return $value;
        }
        $kept = $integer.substr($fraction, 0, $digits);
        if ($kept === '') {
            $kept = '0';
        }
        if (($fraction[$digits] ?? '0') >= '5') {
            $bumped = self::incrementDigitString($kept);
            if (strlen($bumped) < strlen($kept)) {
                $bumped = str_pad($bumped, strlen($kept), '0', STR_PAD_LEFT);
            }
            $kept = $bumped;
        }
        $text = $digits > 0
            ? substr($kept, 0, strlen($kept) - $digits).'.'.substr($kept, strlen($kept) - $digits)
            : $kept;

        return self::normalizeNumberText(($negative ? '-' : '').$text);
    }

    private static function fixNumberTextDecimals(string $value, int $digits): string
    {
        if (! self::isNumberText($value) || str_contains(strtolower($value), 'e')) {
            return $value;
        }
        [$integer, $fraction] = array_pad(explode('.', self::roundNumberText($value, $digits), 2), 2, '');
        if ($digits <= 0) {
            return $integer;
        }

        return $integer.'.'.str_pad($fraction, $digits, '0');
    }

    private static function incrementDigitString(string $digits): string
    {
        $chars = str_split($digits);
        $carry = 1;
        for ($index = count($chars) - 1; $index >= 0 && $carry === 1; $index--) {
            $sum = (int) $chars[$index] + $carry;
            $chars[$index] = (string) ($sum % 10);
            $carry = intdiv($sum, 10);
        }
        if ($carry === 1) {
            array_unshift($chars, '1');
        }

        return implode('', $chars);
    }
}
