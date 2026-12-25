<?php

namespace App\Extensions\Build;

use App\Tools\Capabilities\TencentOcr;
use App\Tools\Templates\TemplateRegistry;

/**
 * 平台证照识别：按关键词认是哪种证照，按名字认要哪几项、加减哪几项。都不调模型。
 * 能给哪些项以 TencentOcr::TEMPLATES 为准，模板给不出的直接说给不出。
 */
class CertFields
{
    private const KEYWORDS = [
        'biz_license' => ['营业执照', '工商执照', '企业执照', '公司执照'],
        'vat_invoice' => ['发票'],
        'vehicle_license' => ['行驶证', '行车证'],
        'driver_license' => ['驾驶证', '驾照'],
        'bank_card' => ['银行卡'],
    ];

    private const ALIASES = [
        'biz_license' => [
            'company_name' => ['公司名称', '公司名', '企业名', '单位名称', '单位名', '名称'],
            'credit_code' => ['信用代码', '社会信用代码', '税号', '注册号', '代码'],
            'legal_representative' => ['法人代表', '法人', '代表人', '负责人'],
            'register_address' => ['公司地址', '企业地址', '经营场所', '住所', '地址'],
            'register_date' => ['成立时间', '注册日期', '注册时间'],
            'registered_capital' => ['注册资金'],
            'company_type' => ['公司类型'],
            'business_term' => ['经营期限', '有效期', '到期日期', '到期日'],
        ],
        'vat_invoice' => [
            'invoice_no' => ['发票号'],
            'date' => ['开票时间', '发票日期', '日期'],
            'seller' => ['销售方', '卖方', '开票方', '销方'],
            'seller_tax_no' => ['卖方税号', '销方税号'],
            'buyer' => ['购买方', '买方', '购方', '发票抬头', '抬头'],
            'buyer_tax_no' => ['买方税号', '购方税号'],
            'amount' => ['不含税金额', '金额'],
            'total' => ['含税金额', '总金额', '合计金额', '合计'],
            'items' => ['明细', '货物明细', '商品明细'],
        ],
        'bank_card' => ['card_no' => ['银行卡号'], 'bank_name' => ['开户银行', '银行名称']],
        'vehicle_license' => [
            'plate_no' => ['车牌号码', '车牌'], 'vin' => ['车辆识别代号', '车辆识别码'], 'owner' => ['车主'],
            'vehicle_type' => ['车型'], 'model' => ['品牌', '型号'], 'engine_no' => ['发动机号码'], 'address' => ['地址'],
        ],
        'driver_license' => [
            'license_no' => ['驾驶证号', '证件号'], 'class' => ['驾驶证类型', '车型'], 'end_date' => ['有效期至', '到期日期', '到期日', '有效期'],
            'start_date' => ['有效期起'], 'first_issue_date' => ['初次领证', '领证日期'], 'address' => ['地址'],
        ],
    ];

    private const REMOVE = ['不需要', '不要', '不用', '不认', '去掉', '去除', '删掉', '删除', '删', '除了', '取消'];

    private const ONLY = ['只需要', '只要', '只留', '只认', '只保留', '就要'];

    private const ADD = ['增加', '添加', '加上', '新增', '还要', '再加', '需要', '包括', '保留', '识别', '读出', '认出', '加', '要', '读', '认'];

    public function __construct(private readonly TencentOcr $ocr, private readonly TemplateRegistry $templates) {}

    /** 这种证照平台现在能不能认 */
    public function available(string $template): bool
    {
        return $template !== 'id_card' && isset(TencentOcr::TEMPLATES[$template]) && $this->ocr->isConfigured() && $this->templates->get($template) !== null;
    }

    /** @return list<string> 话里要认的证照，按出现先后；「不要发票了」这种不算 */
    public function mentioned(string $text): array
    {
        $at = [];
        foreach (self::KEYWORDS as $template => $words) {
            preg_match_all('/'.implode('|', $words).'/u', $text, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[0] as [, $p]) {
                if (preg_match('/(不要|不是|不认|(?<![识区分类级性])别|不用|去掉)[^，。；,;\n]{0,4}$/u', substr($text, 0, $p)) !== 1) {
                    $at[$template] = min($at[$template] ?? PHP_INT_MAX, $p);
                }
            }
        }
        asort($at);

        return array_keys($at);
    }

    public static function label(string $template): string
    {
        return TencentOcr::TEMPLATES[$template]['label'] ?? $template;
    }

    /** @return list<string> 现在能认的证照 */
    public function catalog(): array
    {
        return array_values(array_filter(array_keys(self::KEYWORDS), $this->available(...)));
    }

    /**
     * 从话里认出点了哪几项。
     *
     * @return array{add: list<string>, remove: list<string>, only: bool, unsupported: list<string>}
     */
    public function parse(string $template, string $text): array
    {
        $names = [];
        foreach (TencentOcr::TEMPLATES[$template]['outputs'] ?? [] as $key => [$label]) {
            foreach ([$label, ...(self::ALIASES[$template][$key] ?? [])] as $w) {
                $names[$w] = $key;
            }
        }
        $verbs = array_fill_keys(self::REMOVE, 'remove') + array_fill_keys(self::ONLY, 'only') + array_fill_keys(self::ADD, 'add');
        $subjects = array_fill_keys(self::KEYWORDS[$template] ?? [], true);
        // 长的先认：「不要」在「要」前，「驾驶证号」在「驾驶证」前
        $words = [...array_keys($names), ...array_keys($verbs), ...array_keys($subjects)];
        usort($words, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $pattern = '/'.implode('|', array_map(static fn (string $w): string => preg_quote($w, '/'), $words)).'|[。；;！!\n]/u';

        $state = []; // 项 → true 要 / false 不要，后说的算
        $only = false;
        $mode = 'add';
        $last = [];  // 动词前面那几项：「注册资本不要了」「把地址去掉」
        $rest = preg_replace_callback($pattern, static function (array $m) use ($text, $names, $verbs, $subjects, &$state, &$only, &$mode, &$last): string {
            [$w, $at] = $m[0];
            if (isset($names[$w])) {
                $state[$names[$w]] = $mode !== 'remove';
                $only = $only || $mode === 'only';
                $last[] = $names[$w];
            } elseif (isset($verbs[$w])) {
                $tail = preg_match('/^\s*(了|吧|掉|上|$|[，,。；;！!\n])/u', substr($text, $at + strlen($w))) === 1;
                if ($tail && $last !== []) {
                    foreach ($last as $k) {
                        $state[$k] = $verbs[$w] !== 'remove';
                    }
                    $mode = 'add';
                } else {
                    $mode = $verbs[$w];
                    $last = [];
                }
            } elseif (! isset($subjects[$w])) {
                $mode = 'add'; // 一句说完，重新开始
                $last = [];
            }

            return '、';
        }, $text, -1, $count, PREG_OFFSET_CAPTURE) ?? $text;
        $add = array_filter($state);
        $remove = array_diff_key($state, $add);

        return [
            'add' => array_keys($add),
            'remove' => array_keys($remove),
            'only' => $only,
            'unsupported' => $this->unsupported($rest),
        ];
    }

    /** 剩下的字里，看着像一项内容、但这种证照给不出的 @return list<string> */
    private function unsupported(string $rest): array
    {
        $out = [];
        foreach (preg_split('/[\s\p{P}\p{S}]+|和|与|及|还有|以及|跟|把/u', $rest) ?: [] as $w) {
            $w = preg_replace('/^(这|那|再|也|上面|里面|的)+|(也|都|吧|了|一下)+$/u', '', $w) ?? '';
            if (preg_match('/^[\x{4e00}-\x{9fa5}A-Za-z0-9]{2,10}$/u', $w) === 1
                && preg_match('/(日期|时间|编号|号码|号|金额|地址|机关|状态|期限|电话|手机|邮箱|代码|等级|备注|情况|记录|人数)$/u', $w) === 1) {
                $out[$w] = true;
            }
        }

        return array_slice(array_map('strval', array_keys($out)), 0, 5);
    }

    /**
     * 出一份定义：按点名的项，没点名用模板默认项。
     *
     * @param  list<string>  $keys  空 = 模板默认
     * @param  list<string>  $without
     * @return array<string, mixed>
     */
    public function definition(string $template, array $keys = [], array $without = []): array
    {
        $def = (array) ($this->templates->get($template)['definition'] ?? []);
        $default = array_column((array) ($def['outputs'] ?? []), null, 'key');
        $want = $keys !== [] ? $keys : array_keys($default);
        $def['outputs'] = $this->rows($template, array_values(array_diff($want, $without)), $default);

        return $def;
    }

    /**
     * 在现有定义上加减项。
     *
     * @param  array<string, mixed>  $def
     * @param  list<string>  $add
     * @param  list<string>  $remove
     * @return array<string, mixed>
     */
    public function edit(string $template, array $def, array $add, array $remove, bool $only = false): array
    {
        $have = array_column((array) ($def['outputs'] ?? []), null, 'key');
        $keys = $only ? $add : [...array_keys($have), ...$add];
        $known = $have + array_column((array) ($this->templates->get($template)['definition']['outputs'] ?? []), null, 'key');
        $def['outputs'] = $this->rows($template, array_values(array_diff($keys, $remove)), $known);

        return $def;
    }

    /**
     * 顺序跟着证照上的先后，不跟说话的先后。
     *
     * @param  list<string>  $keys
     * @param  array<string, array<string, mixed>>  $known
     * @return list<array<string, mixed>>
     */
    private function rows(string $template, array $keys, array $known): array
    {
        $out = [];
        foreach (TencentOcr::TEMPLATES[$template]['outputs'] ?? [] as $key => [$label, $type]) {
            if (in_array($key, $keys, true)) {
                $out[] = $known[$key] ?? ['key' => $key, 'label' => $label, 'type' => $type];
            }
        }

        return $out;
    }

    /** @return array<string, string> 这种证照能给的全部项：键 → 名字 */
    public static function options(string $template): array
    {
        return array_map(static fn (array $o): string => $o[0], TencentOcr::TEMPLATES[$template]['outputs'] ?? []);
    }
}
