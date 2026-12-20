<?php

namespace App\Support\Jdy2;

use App\Domain\Auth\CompanyServiceClient;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件（审计修复 Z-121）：建企业最后一步「开通租户库」超时的处理。
 *
 * 上游 CreateEnterpriseService 走到这一步时，企业行和创建人的成员关系都已经写好了；
 * 开通（建库 + 跑租户迁移 + 建部门 + 菜单）一旦比 HTTP 超时久，异常直接抛出去：
 * 用户看到「创建失败」、拿不到新企业的 token，但企业其实已经存在、开通还在 company-service 里继续跑，
 * 用户重试就会建出第二家。
 * 这里把「调用超时 / 连接中断」当成「还在开通」：照常签发 token，返回 provision_status=creating，
 * 前端按已有的轮询逻辑等它变成 ready；真没开通成功的由 company-service 的 jdy2:retry-provision 定时重试。
 * 由 20-identity.mjs 把 CreateEnterpriseService 里的那一处调用换成 run()。
 */
final class ProvisionCall
{
    /**
     * @return array<string, mixed>
     */
    public static function run(CompanyServiceClient $client, int $companyId): array
    {
        try {
            return $client->provisionCompany($companyId);
        } catch (Throwable $e) {
            Log::warning('jdy2.create_enterprise.provision_pending', [
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);

            return [
                'company_id' => $companyId,
                'status' => 'creating',
                'message' => '企业正在开通中，请稍候刷新',
            ];
        }
    }
}
