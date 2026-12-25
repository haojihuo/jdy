<?php

namespace Tests\Feature\SiteDomain;

use App\SiteDomain\Dns\DnsClient;

class FakeDns implements DnsClient
{
    /** @var array<string, list<string>|null> */
    public array $map = [];

    /** @var list<string> 不答复的服务器 */
    public array $down = [];

    public int $calls = 0;

    public function set(string $name, string $type, ?array $v, string $server = '*'): void
    {
        $this->map["$server|$name|$type"] = $v;
    }

    public function query(string $server, string $name, string $type): ?array
    {
        $this->calls++;
        if (in_array($server, $this->down, true)) {
            return null;
        }
        foreach (["$server|$name|$type", "*|$name|$type"] as $k) {
            if (array_key_exists($k, $this->map)) {
                return $this->map[$k];
            }
        }

        return [];
    }
}
