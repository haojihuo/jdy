<?php

namespace App\Site\Events;

use App\Site\Models\Site;

/** 公开可见性变了：$what = unpublish / offline / restore / maintenance_on / maintenance_off / slug */
final class SiteStatusChanged
{
    public function __construct(public readonly Site $site, public readonly string $what) {}
}
