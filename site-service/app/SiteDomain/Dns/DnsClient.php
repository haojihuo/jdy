<?php

namespace App\SiteDomain\Dns;

/** 问一台 DNS 服务器。测试里绑定替身。 */
interface DnsClient
{
    /**
     * @param  'TXT'|'CNAME'|'A'  $type
     * @return list<string>|null 查到的值（小写域名不带末尾点；TXT 原样）；没有记录 = []；超时 / 服务器出错 = null
     */
    public function query(string $server, string $name, string $type): ?array;
}
