<?php

namespace App\Docgen\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** 每个查询自动带上 company_id = 当前企业。没有当前企业时 CompanyContext::id() 抛错。 */
final class CompanyScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->getTable().'.company_id', app(CompanyContext::class)->id());
    }
}
