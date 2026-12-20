<?php

namespace App\Page\Tenancy;

use LogicException;

/**
 * 带企业号的模型都用它：
 *  - 查询自动限定在当前企业（CompanyScope）；
 *  - 新建时自动填当前企业号；想写成别的企业号直接抛错；
 *  - company_id 建好以后不许改。
 * 这个服务里没有跨企业的查询：没有 worker，所有读写都在一次网关请求里、在那家企业的上下文里做。
 * 以后要加跨企业的（比如清理过期的分享链接），照 docgen-service 的做法单写一个方法并写明为什么。
 */
trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope(new CompanyScope);

        static::creating(function ($model): void {
            $current = app(CompanyContext::class)->id();
            if ($model->company_id === null) {
                $model->company_id = $current;
            } elseif ((int) $model->company_id !== $current) {
                throw new LogicException('company_id does not match current company context');
            }
        });

        static::updating(function ($model): void {
            if ($model->isDirty('company_id')) {
                throw new LogicException('company_id is immutable');
            }
        });
    }
}
