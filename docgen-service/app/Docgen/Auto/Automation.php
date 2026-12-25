<?php

namespace App\Docgen\Auto;

/**
 * 「自动化」第一期（普通表单首次提交后自动生成单据、发通知）的总开关和几个上限。
 * 关着时：不去取提交记录、不处理已经排队的「提交后」触发、不让保存或启用这类规则；审批结束触发的规则不受影响。
 */
final class Automation
{
    public static function on(): bool
    {
        return config('docgen.automation_enabled') === true;
    }

    public static function enabledFor(int $companyId): bool
    {
        $only = self::companies();

        return $companyId > 0 && self::on() && ($only === [] || in_array($companyId, $only, true));
    }

    /** 暂停：规则照样能看、能改，表单服务照样留提交记录，只是先不取、不执行；恢复以后接着做，不会漏 */
    public static function paused(): bool
    {
        return config('docgen.automation_paused') === true;
    }

    /** 现在要不要取提交记录、执行「提交后」的触发 */
    public static function running(): bool
    {
        return self::on() && ! self::paused();
    }

    /** @return list<int>  只对这几家开；空 = 全部 */
    public static function companies(): array
    {
        return array_values(array_map('intval', (array) config('docgen.automation_companies', [])));
    }
}
