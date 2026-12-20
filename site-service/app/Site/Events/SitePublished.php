<?php

namespace App\Site\Events;

use App\Site\Models\Site;
use App\Site\Models\SiteVersion;

/** 某个版本上线了（发布、回滚、审核通过都发） */
final class SitePublished
{
    public function __construct(public readonly Site $site, public readonly SiteVersion $version, public readonly string $how = 'publish') {}
}
