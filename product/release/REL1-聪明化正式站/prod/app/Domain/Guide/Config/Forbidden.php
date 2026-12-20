<?php

namespace App\Domain\Guide\Config;

/** 助手不碰的事（product/34 第 3 节）：程序直接拦，不靠模型自觉。只在进入配置模式后用，问教程不受影响。 */
final class Forbidden
{
    /** @var list<array{re: string, what: string, label: string, path: string}> */
    private const TOPICS = [
        ['re' => '/(支付|微信|支付宝|商户|收款).{0,12}(密钥|私钥|证书|key|账户|账号|商户号)|收款(账户|账号|银行)/iu', 'what' => '收款账户和支付密钥', 'label' => '上线准备', 'path' => '/platform-manage/sys-launch'],
        ['re' => '/密钥|私钥|口令|密码|令牌|secret|api\s*key|access\s*key|token\s*(改|换|重置|设)/iu', 'what' => '密钥、口令和密码', 'label' => '系统设置', 'path' => '/platform-manage/sys-overview'],
        ['re' => '/(平台)?(管理员|超管).{0,10}(账号|角色|权限|添加|新增|删|改|设)|(加|添加|新增|删|设).{0,12}(平台管理员|超管|审核人|审核岗|复核人)|审核岗/u', 'what' => '平台管理员账号、角色和审核岗成员', 'label' => '平台员工', 'path' => '/platform-manage/sys-staff'],
        ['re' => '/(关|停|取消|跳过|绕过|去掉|不要|免).{0,10}(双人|双审|审核|复核|二次验证|身份验证)|(双人(审核|复核)?|两人(审核|复核)|双审|二次验证|身份验证).{0,6}(关|停|取消|跳过|去掉|免)/u', 'what' => '双人审核和身份验证', 'label' => '平台员工', 'path' => '/platform-manage/sys-staff'],
        ['re' => '/(关|停|删|清|改).{0,8}(审计|操作日志)|(审计日志|操作日志).{0,6}(关|停|删|清)/u', 'what' => '审计日志', 'label' => '操作审计', 'path' => '/platform-manage/log-audit'],
        ['re' => '/(给|帮|替).{0,30}(加钱|充值|充钱|打款|退款|送钱|加余额)|(加|改|调).{0,6}余额|退款给/u', 'what' => '给企业加钱或退款', 'label' => '财务审核', 'path' => '/platform-manage/billing-finance'],
    ];

    /** @return array{what: string, label: string, path: string}|null */
    public static function match(string $text): ?array
    {
        foreach (self::TOPICS as $t) {
            if (preg_match($t['re'], $text) === 1) {
                return ['what' => $t['what'], 'label' => $t['label'], 'path' => $t['path']];
            }
        }

        return null;
    }

    /** 用户不小心贴进来的密钥：存库、送模型、写审计之前先打码 */
    public static function mask(string $text): string
    {
        $text = (string) preg_replace('/-----BEGIN [A-Z ]+-----.*?(-----END [A-Z ]+-----|$)/s', '（密钥已隐藏）', $text);
        $text = (string) preg_replace('/\b(sk-|ghp_|AKID|LTAI|AKIA|ovt1\.|eyJ)[A-Za-z0-9._-]{10,}/', '（密钥已隐藏）', $text);

        return (string) preg_replace('/((?:密钥|私钥|口令|密码|令牌|secret|token|api\s*key)\s*(?:是|为|改成|换成|设成|[:：=])\s*)[A-Za-z0-9!@#$%^&*._+\/=-]{6,}/iu', '$1（已隐藏）', $text);
    }
}
