<?php

namespace App\Extensions;

/** 是不是涉及个人信息：由程序按项的名字认，模型说「不涉及」不算数 */
final class PersonalData
{
    /** 这些证照照片本身就印着个人信息，不管最后要哪几项 */
    private const OCR = ['biz_license', 'id_card', 'bank_card', 'vehicle_license', 'driver_license'];

    private const LABEL = '/姓名|法定代表人|法人|负责人|联系人|持证人|驾驶员|司机|当事人|经办人|投保人|身份证|护照|证件号|手机|电话|联系方式|微信|邮箱|住址|家庭地址|户籍|出生|性别|民族|籍贯|年龄|学历|婚姻|银行卡|卡号|银行账号|车牌|车架号|人脸|指纹|签名|病历|病史|工资|薪资/u';

    /** @param  array<string, mixed>  $definition */
    public static function in(array $definition): bool
    {
        $logic = is_array($definition['logic'] ?? null) ? $definition['logic'] : [];
        if (($logic['mode'] ?? '') === 'ocr' && in_array($logic['ocr_template'] ?? '', self::OCR, true)) {
            return true;
        }

        return self::inParams($definition['inputs'] ?? []) || self::inParams($definition['outputs'] ?? []);
    }

    private static function inParams(mixed $params): bool
    {
        foreach (is_array($params) ? $params : [] as $p) {
            if (is_array($p) && (preg_match(self::LABEL, (string) ($p['label'] ?? '')) === 1 || self::inParams($p['item'] ?? []))) {
                return true;
            }
        }

        return false;
    }
}
