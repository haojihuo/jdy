<?php

namespace Tests\Feature\SiteDomain;

use App\SiteDomain\Cdn\CdnManager;
use App\SiteDomain\Models\DomainEvent;
use App\SiteDomain\Models\SiteDomain;
use App\SiteDomain\Services\DomainService;
use Tests\TestCase;

/** 2026-12-23 正式上的两件事：旧解析没过期就申请证书、过白查不回结果 */
class CertReadyTest extends TestCase
{
    use SiteDomainKit;

    private const D = 'www.haichuan.cn';

    private const LE = 'POST /open/user/certificates/letsencrypt';

    /** 走到等 CNAME */
    private function waiting(): SiteDomain
    {
        $this->liveSite();
        $this->startStub();
        $r = $this->addDomain(self::D)->assertCreated();
        $id = $r->json('data.id');
        $this->dnsFake->set($r->json('data.records.0.host'), 'TXT', [$r->json('data.records.0.value')]);
        $this->tick();
        $this->admin('POST', "domains/$id/approve")->assertOk();
        $this->tick();
        $d = $this->dom($id);
        $this->assertSame('pending_cname', $d->status);

        return $d;
    }

    private function match(?bool $v): void
    {
        file_put_contents($this->stub.'/dns_match.json', json_encode($v));
    }

    /** 第一家看到新的、最后一家还是旧 A；CDN 说好了也不申请 */
    public function test_waits_until_every_public_dns_sees_the_new_record(): void
    {
        $d = $this->waiting();
        $all = config('site_domain.dns_servers');
        $last = $all[array_key_last($all)];
        $this->match(true);
        $this->dnsFake->set(self::D, 'CNAME', [$d->cname_target]);
        $this->dnsFake->set(self::D, 'CNAME', [], $last);
        $this->dnsFake->set(self::D, 'A', ['198.51.100.200'], $last);
        $this->tick();
        $this->tick();
        $this->assertSame(['pending_cname', 'DNS_SPREADING', 0], [$this->dom($d->id)->status, $this->dom($d->id)->error_code, (int) $this->dom($d->id)->cert_requests]);
        $this->assertSame([], $this->stubLog(self::LE));
        $this->getJson('/api/v1/website/domains', $this->gatewayHeaders())->assertOk()->assertSee('旧记录');
        $this->dnsFake->set(self::D, 'CNAME', [$d->cname_target], $last);
        $this->tick();
        $this->assertSame('active', $this->dom($d->id)->status, (string) $this->dom($d->id)->error_code);
        $this->assertCount(1, $this->stubLog(self::LE));
    }

    /** 有的不答复不算数，但至少要两家 */
    public function test_silent_servers(): void
    {
        $d = $this->waiting();
        $all = config('site_domain.dns_servers');
        $this->dnsFake->set(self::D, 'CNAME', [$d->cname_target]);
        $this->dnsFake->down = array_slice($all, 1);
        $this->tick();
        $this->assertSame(['pending_cname', 'DNS_UNAVAILABLE'], [$this->dom($d->id)->status, $this->dom($d->id)->error_code]);
        $this->dnsFake->down = array_slice($all, 2);
        $this->tick();
        $this->assertSame('active', $this->dom($d->id)->status);
    }

    /** 我们看都好了，CDN 自己还看到旧的：也等 */
    public function test_cdn_still_sees_old_record(): void
    {
        $d = $this->waiting();
        $this->match(false);
        $this->dnsFake->set(self::D, 'CNAME', [$d->cname_target]);
        $this->tick();
        $this->assertSame(['pending_cname', 'DNS_SPREADING'], [$this->dom($d->id)->status, $this->dom($d->id)->error_code]);
        $this->assertSame([], $this->stubLog(self::LE));
        $this->match(true);
        $this->tick();
        $this->assertSame('active', $this->dom($d->id)->status);
    }

    /** 全是旧记录 = 客户没加好；根域名换成 CDN 节点的 A 算好 */
    public function test_old_only_and_flattened(): void
    {
        $d = $this->waiting();
        $this->dnsFake->set(self::D, 'A', ['198.51.100.200']);
        $this->tick();
        $this->assertSame(['pending_cname', 'CNAME_NOT_FOUND'], [$this->dom($d->id)->status, $this->dom($d->id)->error_code]);
        $this->dnsFake->set($d->cname_target, 'A', ['203.0.113.9', '203.0.113.10']);
        $this->dnsFake->set(self::D, 'A', ['203.0.113.9']);
        $this->tick();
        $this->assertSame('active', $this->dom($d->id)->status, (string) $this->dom($d->id)->error_code);
    }

    /** 正式上那句原话：退回等解析，10 分钟后自动再来，不占次数 */
    public function test_dns_rejection_is_not_counted_and_heals(): void
    {
        $d = $this->waiting();
        $this->dnsFake->set(self::D, 'CNAME', [$d->cname_target]);
        $msg = '本次 DNS 检查：域名 '.self::D.' 解析到 198.51.100.200，未指向本网站集群的 CDN 接入节点，暂不能使用 HTTP 验证。';
        $this->fault(self::LE, ['status' => 200, 'body' => ['code' => 400, 'message' => $msg]], 4);
        for ($i = 1; $i <= 4; $i++) {
            $this->tick(601);
            $x = $this->dom($d->id);
            $this->assertSame(['pending_cname', 'DNS_SPREADING', 0], [$x->status, $x->error_code, (int) $x->cert_requests], "第 $i 次");
            $this->tick(61);
            $this->assertCount($i, $this->stubLog(self::LE));   // 不到 10 分钟不再去问
        }
        $this->tick(601);
        $this->assertSame(['active', 1], [$this->dom($d->id)->status, (int) $this->dom($d->id)->cert_requests]);
        $this->assertCount(5, $this->stubLog(self::LE));
    }

    /** 别的原因被当场拒绝：照旧转失败，同样不占次数；不确定的仍占 */
    public function test_other_rejections(): void
    {
        $d = $this->waiting();
        $this->dnsFake->set(self::D, 'CNAME', [$d->cname_target]);
        $this->fault(self::LE, ['status' => 200, 'body' => ['code' => 400, 'message' => 'bad request']]);
        $this->tick();
        $this->assertSame(['failed', 'CDN_REJECTED', 0], [$this->dom($d->id)->status, $this->dom($d->id)->error_code, (int) $this->dom($d->id)->cert_requests]);
        $this->fault(self::LE, ['status' => 500]);
        $this->admin('POST', "domains/{$d->id}/recheck")->assertOk();
        $this->tick();
        $this->assertSame(1, (int) $this->dom($d->id)->cert_requests);
    }

    /** 正式上现在的样子：停在 failed，解析又没好。重查不能直接去申请 */
    public function test_retry_checks_dns_again(): void
    {
        $d = $this->waiting();
        SiteDomain::query()->whereKey($d->id)->update(['status' => 'failed', 'failed_step' => 'cert_issuing', 'error_code' => 'CDN_REJECTED', 'error_retryable' => true, 'cert_requests' => 2, 'cert_requested_at' => now(), 'next_run_at' => null]);
        $this->dnsFake->set(self::D, 'CNAME', []);
        $this->admin('POST', "domains/{$d->id}/recheck")->assertOk();
        $this->tick();
        $this->assertSame(['pending_cname', 2], [$this->dom($d->id)->status, (int) $this->dom($d->id)->cert_requests]);
        $this->assertSame([], $this->stubLog(self::LE));
        $this->dnsFake->set(self::D, 'CNAME', [$d->cname_target]);
        $this->tick();
        $this->assertSame('active', $this->dom($d->id)->status);
    }

    /** 用户看到的那句「查到了，但内容不对，请改成上面的记录值」：值其实是对的 */
    public function test_page_does_not_say_wrong_while_spreading_or_live(): void
    {
        $d = $this->waiting();
        $rec = fn (int $i = 1): array => app(DomainService::class)->present($this->dom($d->id))['records'][$i];
        $this->assertNotTrue($rec()['ok']);
        $put = static fn (array $c): int => SiteDomain::query()->whereKey($d->id)->update($c + ['dns_seen' => json_encode(['txt' => ['ok' => true, 'seen' => []], 'cname' => ['ok' => false, 'seen' => [$d->cname_target]]])]);
        $put([]);
        $this->assertTrue($rec()['ok']);
        $this->assertStringContainsString('已经改对了，正在各地生效', $rec()['note']);
        $this->assertTrue($rec(0)['ok']);
        // 正式上现在的样子：已生效，但记着上次一家没查到
        $put(['status' => 'active']);
        $this->assertSame([true, null], [$rec()['ok'], $rec()['note']]);
        // 真的不对、真的失效：照旧说不对
        $put(['status' => 'pending_cname']);
        SiteDomain::query()->whereKey($d->id)->update(['dns_seen' => json_encode(['cname' => ['ok' => false, 'seen' => ['elsewhere.net']]])]);
        $this->assertFalse($rec()['ok']);
        SiteDomain::query()->whereKey($d->id)->update(['status' => 'active', 'dns_fail_days' => 2]);
        $this->assertFalse($rec()['ok']);
    }

    // ------------------------------------------------------------------ 过白

    private function wl(array $set): void
    {
        $s = $this->stubState();
        $s['wl'][0] = $set + $s['wl'][0];
        $this->stubState($s);
    }

    private function titles(string $like): array
    {
        return array_values(array_filter(array_column($this->notes, 'title'), static fn ($t): bool => str_contains((string) $t, $like)));
    }

    public function test_whitelist_is_found_by_root_domain(): void
    {
        $d = $this->waiting();
        $this->admin('POST', "domains/{$d->id}/whitelist", ['confirm' => true])->assertOk();
        $this->assertSame('awaiting_confirmation', $this->dom($d->id)->whitelist_status);
        $drv = app(CdnManager::class)->driver('cdn007');
        $this->assertSame('awaiting_confirmation', $drv->whitelistFind(self::D)['status']);
        $this->assertNotNull($drv->whitelistFind('shop.haichuan.cn'));   // 按主域名过的，同主域名都算
        $this->assertNull($drv->whitelistFind('www.other.cn'));
        $this->assertNull($drv->whitelistFind('www.nothaichuan.cn'));
        $this->wl(['domain_mode' => 'exact', 'domain' => self::D]);
        $this->assertNotNull($drv->whitelistFind(self::D));
        $this->assertNull($drv->whitelistFind('shop.haichuan.cn'));
        // 库里的记录丢了也不会再交一次
        SiteDomain::query()->whereKey($d->id)->update(['whitelist_submitted_at' => null, 'whitelist_status' => null]);
        $this->admin('POST', "domains/{$d->id}/whitelist", ['confirm' => true])->assertOk();
        $this->assertCount(1, $this->stubLog('POST .*whitelist.*'));
    }

    public function test_certificate_waits_for_whitelist_then_continues(): void
    {
        $d = $this->waiting();
        $this->admin('POST', "domains/{$d->id}/whitelist", ['confirm' => true])->assertOk();
        $this->dnsFake->set(self::D, 'CNAME', [$d->cname_target]);
        $this->tick();
        $this->assertSame(['pending_cname', 'WHITELIST_WAITING'], [$this->dom($d->id)->status, $this->dom($d->id)->error_code]);
        $this->notes = [];
        $this->tick(86400);
        $this->tick(700);
        $this->tick(700);
        $this->assertCount(1, $this->titles('超过 1 天'));
        $this->wl(['status' => 'approved']);
        $this->tick(700);
        $this->tick();
        $this->assertSame('active', $this->dom($d->id)->status, (string) $this->dom($d->id)->error_code);
        $this->assertCount(1, $this->titles('有结果了'));
        $this->assertCount(1, $this->stubLog(self::LE));
        $this->assertCount(1, $this->stubLog('POST .*whitelist.*'));
    }

    public function test_whitelist_rejection_tells_the_platform_once(): void
    {
        $d = $this->waiting();
        $this->admin('POST', "domains/{$d->id}/whitelist", ['confirm' => true])->assertOk();
        $this->dnsFake->set(self::D, 'CNAME', [$d->cname_target]);
        $this->notes = [];
        $this->wl(['status' => 'rejected', 'review_note' => '备案主体不符']);
        for ($i = 0; $i < 4; $i++) {
            $this->tick(700);
        }
        $n = array_values(array_filter($this->notes, static fn ($n): bool => str_contains($n['title'], '过白没有通过')));
        $this->assertCount(1, $n);
        $this->assertSame(1, $n[0]['company_id']);
        $this->assertStringContainsString('襄阳电信 rejected：备案主体不符', json_encode($n[0], JSON_UNESCAPED_UNICODE));
        $this->assertSame(['pending_cname', 'WHITELIST_REJECTED'], [$this->dom($d->id)->status, $this->dom($d->id)->error_code]);
        $this->assertSame([], $this->stubLog(self::LE));
        $this->assertSame(1, DomainEvent::query()->where(['domain_id' => $d->id, 'action' => 'whitelist.status'])->count());
    }

    /** 几个机房：一个没过就算没过；不认识的状态不挡 */
    public function test_worst_zone_wins_and_unknown_does_not_block(): void
    {
        $d = $this->waiting();
        $this->admin('POST', "domains/{$d->id}/whitelist", ['confirm' => true])->assertOk();
        $s = $this->stubState();
        $s['wl'][0]['status'] = 'approved';
        $s['wl'][] = ['status' => 'failed', 'zone_name' => '乙机房'] + $s['wl'][0];
        $this->stubState($s);
        $r = app(CdnManager::class)->driver('cdn007')->whitelistFind(self::D);
        $this->assertSame('failed', $r['status']);
        $this->assertStringContainsString('襄阳电信 approved', $r['text']);
        foreach (['approved', 'completed', 'active', 'done'] as $x) {
            $this->assertFalse(SiteDomain::whitelistWaiting($x) || SiteDomain::whitelistRejected($x));
        }
    }
}
