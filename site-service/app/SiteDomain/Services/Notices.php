<?php

namespace App\SiteDomain\Services;

use App\SiteDomain\Models\DomainEvent;
use App\SiteDomain\Models\SiteDomain;
use App\Support\Jdy2Notify;

/** 通知。模拟驱动下只记流水、不真的发消息。 */
class Notices
{
    public function company(SiteDomain $d, string $key, string $title, string $text): void
    {
        DomainEvent::log($d, 'notice.company', $title.'：'.$text);
        if (! $d->simulated()) {
            Jdy2Notify::send($d->company_id, [], true, $title, $text, '/website/settings', 'sitedom:'.$d->id.':'.$key, '企业官网', 'important');
        }
    }

    public function platform(bool $simulated, string $key, string $title, string $text, ?SiteDomain $d = null): void
    {
        DomainEvent::log($d, 'notice.platform', $title.'：'.$text);
        if (! $simulated) {
            Jdy2Notify::send((int) (((array) config('site.platform_company_ids', [1]))[0] ?? 1), [], true, $title, $text, '', 'sitedom:p:'.$key, '企业官网', 'important');
        }
    }
}
