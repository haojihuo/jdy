<?php

namespace App\SiteDomain\Dns;

use App\SiteDomain\Models\SiteDomain;
use App\SiteDomain\Support\DomainName;

/**
 * 至少两家公共 DNS 都看到同样的结果才算通过。结果：
 *   ok = true / false；null = 凑不够两家答复（DNS 本身有问题，不能算客户没配好）。
 */
class DnsChecker
{
    public function __construct(private readonly DnsClient $client) {}

    /** @return array{ok: ?bool, seen: list<string>} */
    public function txt(SiteDomain $d): array
    {
        if ($this->demo($d)) {
            $ok = $d->created_at === null || $d->created_at->lte(now()->subSeconds((int) config('site_domain.simulate_delay', 30)));

            return ['ok' => $ok, 'seen' => $ok ? [$d->txtValue()] : []];
        }

        return $this->both($d->txtHost(), 'TXT', static fn (array $v): bool => in_array($d->txtValue(), array_map('trim', $v), true));
    }

    /** @return array{ok: ?bool, seen: list<string>} */
    public function cname(SiteDomain $d): array
    {
        $target = strtolower(rtrim((string) $d->cname_target, '.'));
        if ($target === '') {
            return ['ok' => null, 'seen' => []];
        }
        if ($this->demo($d)) {
            $ok = $d->cname_since === null || $d->cname_since->lte(now()->subSeconds((int) config('site_domain.simulate_delay', 30)));

            return ['ok' => $ok, 'seen' => $ok ? [$target] : []];
        }

        return $this->both($d->domain, 'CNAME', static fn (array $v): bool => in_array($target, $v, true));
    }

    /**
     * 这个域名现在指向哪（先看 CNAME，再看 A）。只问两家、只作提醒，查不到就是空。
     *
     * @return list<string>
     */
    public function now(SiteDomain $d): array
    {
        if ($this->demo($d)) {
            return [];
        }
        foreach (array_slice((array) config('site_domain.dns_servers', []), 0, 2) as $server) {
            foreach (['CNAME', 'A'] as $type) {
                $v = $this->client->query((string) $server, $d->domain, $type);
                if ($v === null) {
                    continue 2;
                }
                if ($v !== []) {
                    return array_slice(array_map(static fn ($x): string => mb_substr((string) $x, 0, 255), $v), 0, 5);
                }
            }
        }

        return [];
    }

    /**
     * 申请证书前用：把每一家公共 DNS 都问一遍，答复的都指到 CDN 才算好。CDN 和签发机构问到哪一家都有可能，只看两家会过早申请。
     * 根域名常被服务商把 CNAME 换成 A：地址全是 CDN 节点也算。mixed = 有的新、有的旧，还在等旧记录过期。
     *
     * @param  list<string>  $nodes  已知的 CDN 节点地址
     * @return array{ok: ?bool, mixed: bool, flat: bool, seen: list<string>}
     */
    public function ready(SiteDomain $d, array $nodes = []): array
    {
        $target = strtolower(rtrim((string) $d->cname_target, '.'));
        if ($target === '' || $this->demo($d)) {
            return $this->cname($d) + ['mixed' => false, 'flat' => false];
        }
        $good = 0;
        $flat = 0;
        $answers = 0;
        $as = [];
        $seen = [];
        foreach ((array) config('site_domain.dns_servers', []) as $server) {
            $c = $this->client->query((string) $server, $d->domain, 'CNAME');
            if ($c === null) {
                continue;
            }
            if ($c !== []) {
                $answers++;
                $good += in_array($target, $c, true) ? 1 : 0;
                $seen = [...$seen, ...$c];

                continue;
            }
            $a = $this->client->query((string) $server, $d->domain, 'A');
            if ($a === null) {
                continue;
            }
            $answers++;
            $flat += $a !== [] ? 1 : 0;
            $a !== [] && $as[] = $a;
            $seen = [...$seen, ...$a];
            $nodes = [...$nodes, ...($a !== [] ? $this->client->query((string) $server, $target, 'A') ?? [] : [])];
        }
        foreach ($as as $a) {
            $good += array_diff($a, $nodes) === [] ? 1 : 0;
        }

        return ['ok' => $answers < 2 ? null : $good === $answers, 'mixed' => $good > 0 && $good < $answers, 'flat' => $answers >= 2 && $flat === $answers,
            'seen' => array_slice(array_values(array_unique(array_map(static fn ($x): string => mb_substr((string) $x, 0, 255), $seen))), 0, 5)];
    }

    /** @return array{ok: ?bool, seen: list<string>} */
    public function txtValue(string $host, string $value): array
    {
        return $this->both($host, 'TXT', static fn (array $v): bool => in_array($value, array_map('trim', $v), true));
    }

    /** @return array{ok: ?bool, seen: list<string>} */
    private function both(string $name, string $type, \Closure $match): array
    {
        $answers = 0;
        $pass = 0;
        $seen = [];
        foreach ((array) config('site_domain.dns_servers', []) as $server) {
            $v = $this->client->query((string) $server, $name, $type);
            if ($v === null) {
                continue;
            }
            $answers++;
            $pass += $match($v) ? 1 : 0;
            foreach ($v as $x) {
                $seen[mb_substr((string) $x, 0, 255)] = true;
            }
            if ($answers >= 2) {
                break;
            }
        }

        return ['ok' => $answers < 2 ? null : $pass === $answers, 'seen' => array_slice(array_map('strval', array_keys($seen)), 0, 5)];
    }

    private function demo(SiteDomain $d): bool
    {
        return $d->simulated() && (bool) config('site_domain.simulate_dns') && DomainName::isDemo($d->domain);
    }
}
