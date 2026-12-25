<?php

namespace App\Jdy2SystemTrash\Purge;

use App\Jdy2Billing\BillingClient;
use App\Support\PlatformCompany;
use Jdy2\Release\Companies;
use Jdy2\Release\Site;

/** 这家企业的东西现在能不能清。名单写死在共用包 jdy-release 里，包不在就谁都不清。
 * 企业整体被冻结、正在走到期释放的，单个系统不清。每次现问套餐服务，不用 60 秒缓存；问不到就不清。
 */
final class CompanyHold
{
    public function reason(int $companyId): ?string
    {
        if (PlatformCompany::matches($companyId)) {
            return '平台自己的企业不清';
        }
        $package = dirname(base_path(), 3).'/packages/jdy-release/load.php';
        if (! is_file($package)) {
            return '不可清理名单还没装上（packages/jdy-release）';
        }
        require_once $package;
        if (Companies::isProtected(Site::detect((string) config('jdy2_system_trash_purge.site', '')), $companyId)) {
            return '在不可清理名单里';
        }
        BillingClient::forget($companyId);
        $e = BillingClient::entitlements($companyId);
        if ($e === null) {
            return '套餐服务问不到，不知道企业有没有被冻结';
        }

        // 套餐服务还没有这个字段 = 没有冻结这回事
        return empty($e['data_hold']) ? null : '企业数据已冻结';
    }
}
