<?php

namespace Jdy2\TenantKit\Tests\Support;

/**
 * 找到企业服务真正在用的统计范围规则（不抄一份）。从本文件往上找 newcube/services/company-service，或 overlay/ 下的同一路径；
 * 单独拷出来跑的，用环境变量 JDY2_COMPANY_SERVICE 指过去。找不到就报错，不悄悄跳过。
 */
final class CompanyDashboardRule
{
    private const CLS = 'App\\Domain\\Dashboards\\DashboardDataScope';

    /** 企业服务真规则：onSave(看板内容, 上一版内容) */
    public static function onSave(array $schema, ?array $previous): array
    {
        if (! class_exists(self::CLS, false)) {
            require_once self::file();
        }

        return [self::CLS, 'onSave']($schema, $previous);
    }

    private static function file(): string
    {
        $rel = 'app/Domain/Dashboards/DashboardDataScope.php';
        $try = [(string) getenv('JDY2_COMPANY_SERVICE')];
        for ($d = __DIR__; $d !== dirname($d); $d = dirname($d)) {
            array_push($try, $d.'/newcube/services/company-service', $d.'/overlay/newcube/services/company-service');
        }
        foreach ($try as $t) {
            if ($t !== '' && is_file($t.'/'.$rel)) {
                return $t.'/'.$rel;
            }
        }
        throw new \RuntimeException('找不到企业服务的 '.$rel.'，请把环境变量 JDY2_COMPANY_SERVICE 设成 company-service 所在目录');
    }

    /** @return array<string, array{0: array<string, mixed>}> 用例名 => [用例] */
    public static function cases(): array
    {
        $out = [];
        foreach (json_decode((string) file_get_contents(__DIR__.'/../Contract/dashboard-data-scope.json'), true, 64, JSON_THROW_ON_ERROR)['cases'] as $c) {
            $out[$c['name']] = [$c];
        }

        return $out;
    }
}
