<?php

namespace App\Site\Events;

use App\Site\Models\Site;
use App\Site\Support\SiteActor;

/** 开通官网之后（S5 内容开通监听：建新闻 / 案例 / 公示 / 证书 / 线索表单） */
final class SiteCreated
{
    public function __construct(public readonly Site $site, public readonly SiteActor $actor) {}
}
