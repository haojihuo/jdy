<?php

namespace Tests\Feature\SiteDomain;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;
use App\Site\Config\ConfigValidator;
use App\Site\Models\Site;
use App\Site\Models\SiteVersion;
use App\Site\Publish\Publisher;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteException;
use App\SiteDomain\Models\DomainEvent;
use App\SiteDomain\Models\SiteDomain;
use App\SiteDomain\Services\CdnSettings;
use App\SiteDomain\Services\PlatformSite;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** 平台主域名（jdyclouds.com）只给官方企业绑：官方企业、保留名单、更严的内容要求、原网站提醒，以及个别企业的域名数量 */
class PlatformAllowTest extends TestCase
{
    use SiteDomainKit;

    private function on(array $settings = [], ?int $official = 101): void
    {
        $this->settings($settings + ['enabled' => true, 'plan_limits' => ['default' => 9]])->assertOk();
        $official !== null && $this->official($official)->assertOk();
    }

    private function refused(string $domain, string $reason, int $company = 101, int $user = 11): void
    {
        $n = SiteDomain::query()->count();
        $this->addDomain($domain, $company, $user)->assertStatus(422)->assertJsonPath('code', 'DOMAIN_NOT_ALLOWED')->assertJsonPath('data.reason', $reason);
        $this->assertSame($n, SiteDomain::query()->count());
    }

    // ------------------------------------------------------------------ 谁能绑

    public static function platformNames(): array
    {
        return array_map(static fn (string $x): array => [$x], ['jdyclouds.com', 'www.jdyclouds.com', 'new.jdyclouds.com', 'a.b.jdyclouds.com']);
    }

    #[DataProvider('platformNames')]
    public function test_nobody_may_bind_until_an_official_company_is_set(string $d): void
    {
        $this->openSite();
        $this->on([], null);
        $this->refused($d, 'platform_official');
    }

    public static function same(): array
    {
        $x = (string) idn_to_ascii('官网.jdyclouds.com', IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

        return [['www.jdyclouds.com', 'www.jdyclouds.com'], ['WWW.JdyClouds.com', 'www.jdyclouds.com'], ['www.jdyclouds.com.', 'www.jdyclouds.com'], ['ｗｗｗ.jdyclouds.com', 'www.jdyclouds.com'],
            ['jdyclouds.com', 'jdyclouds.com'], ['官网.jdyclouds.com', $x], ['new.jdyclouds.com', 'new.jdyclouds.com'], ['a.b.jdyclouds.com', 'a.b.jdyclouds.com'], ['jdy2.jdyclouds.com', 'jdy2.jdyclouds.com']];
    }

    #[DataProvider('same')]
    public function test_official_company_may_bind_and_others_may_not(string $in, string $ascii): void
    {
        $this->openSite();
        $this->openSite(202, 11);
        $this->on();
        $this->refused($in, 'platform_official', 202);
        $this->addDomain($in)->assertCreated()->assertJsonPath('data.domain', $ascii)->assertJsonPath('data.status', 'pending_txt');
        $this->refused($in, 'platform_official', 202);
    }

    public static function fixed(): array
    {
        return array_map(static fn (string $x): array => [$x], ['jdy.jdyclouds.com', 'JDY.jdyclouds.com.', 'ｊｄｙ.jdyclouds.com', 'jdy。jdyclouds。com', 'mp.jdyclouds.com', 'crontab.jdyclouds.com', 'snap.jdyclouds.com', 'cloud.jdyclouds.com',
            'qrcode.jdyclouds.com', 'jdy-cloud.jdyclouds.com', 'cube.jdyclouds.com', 'a.jdy.jdyclouds.com', 'x.y.snap.jdyclouds.com', 'x.007cdn.cn', '007cdn.cn',
            'origin.jdyclouds.com', 'hosthdr.jdyclouds.com', 'main.jdyclouds.com', 'extra.jdyclouds.com', 'sub.extra.jdyclouds.com']);
    }

    /** 写死的、主站、回源地址、回源主机头、补充清单：官方企业也不行，保留名单清空了也不行 */
    #[DataProvider('fixed')]
    public function test_names_in_use_are_refused_even_for_the_official_company(string $d): void
    {
        $this->openSite();
        config(['site.public_base' => 'https://main.jdyclouds.com', 'site_domain.allow_header_host' => true]);
        $this->on(['reserved_domains' => [], 'host_mode' => 'header', 'extra_blocked_domains' => ['extra.jdyclouds.com'], 'origin' => ['scheme' => 'https', 'host' => 'origin.jdyclouds.com', 'port' => 51101, 'host_header' => 'hosthdr.jdyclouds.com']]);
        $this->refused($d, 'platform_in_use');
    }

    /** 补充禁用名单里写着平台主域名：不影响官方企业 */
    public function test_root_in_blocked_list_does_not_lock_out_the_official_company(): void
    {
        $this->openSite();
        $this->on(['extra_blocked_domains' => ['jdyclouds.com']]);
        $this->addDomain('www.jdyclouds.com')->assertCreated();
        $this->refused('jdy.jdyclouds.com', 'platform_in_use');
    }

    /** 新程序配旧的配置缓存（切换那一会儿）：宁可都不能绑，不能放开 */
    public function test_missing_config_fails_closed(): void
    {
        $this->openSite();
        $this->on();
        config(['site_domain.platform_zone' => null, 'site_domain.platform_reserved' => null]);
        foreach (['jdyclouds.com', 'www.jdyclouds.com', 'jdy.jdyclouds.com'] as $d) {
            $this->refused($d, 'platform_in_use');
        }
    }

    public function test_other_checks_still_apply(): void
    {
        $this->openSite();
        $this->on(['plan_limits' => ['default' => 1]]);
        $this->addDomain('www.jdyclouds.com', 101, 11, ['icp' => ''])->assertStatus(422)->assertJsonPath('code', 'DOMAIN_ICP_INVALID');
        $this->addDomain('www.jdyclouds.com', 101, 11, ['icp_declared' => false])->assertStatus(422)->assertJsonPath('code', 'DOMAIN_ICP_DECLARE_REQUIRED');
        $this->addDomain('www.jdyclouds.com')->assertCreated();
        $this->addDomain('www.jdyclouds.com')->assertStatus(409)->assertJsonPath('code', 'DOMAIN_EXISTS');
        $this->addDomain('jdyclouds.com')->assertStatus(409)->assertJsonPath('code', 'DOMAIN_QUOTA_EXCEEDED');
    }

    // ------------------------------------------------------------------ 保留名单

    public function test_default_reserved_names_can_be_removed_and_added(): void
    {
        $this->openSite();
        $this->on();
        foreach (['m', 'files', 'iot', 'bbs', 'login', 'crm', 'flow', 'wiki', 'cos', 'api', 'admin', 'mail', 'static', 'x.api'] as $n) {
            $this->refused($n.'.jdyclouds.com', 'platform_in_use');
        }
        $v = app(CdnSettings::class)->view();
        $this->assertContains('m.jdyclouds.com', $v['reserved_domains']);
        $this->assertContains('jdy.jdyclouds.com', $v['reserved_fixed']);
        $this->assertNotContains('jdyclouds.com', $v['reserved_fixed']);
        $this->assertNotContains('jdy.jdyclouds.com', $v['reserved_domains']);
        $this->settings(['reserved_domains' => ['API', ' shop ', 'Mail.JdyClouds.com.', '官网', 'api']])->assertOk()
            ->assertJsonPath('data.reserved_domains', ['api.jdyclouds.com', 'shop.jdyclouds.com', 'mail.jdyclouds.com', (string) idn_to_ascii('官网.jdyclouds.com', IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46)]);
        $this->refused('shop.jdyclouds.com', 'platform_in_use');
        $this->refused('官网.jdyclouds.com', 'platform_in_use');
        $this->addDomain('m.jdyclouds.com')->assertCreated();
        // 改别的设置不会把保留名单变回默认
        $this->settings(['plan_limits' => ['default' => 8]])->assertOk()->assertJsonCount(4, 'data.reserved_domains');
    }

    public static function badReserved(): array
    {
        return [['x'], [['*']], [['jdyclouds.com']], [['www.haichuan.cn']], [['a b']], [['']], [[5]], [['a/b']], [['notjdyclouds.com']], [array_map(static fn (int $i): string => 'n'.$i, range(1, 201))]];
    }

    #[DataProvider('badReserved')]
    public function test_bad_reserved_names_are_refused(mixed $v): void
    {
        $this->on();
        $this->settings(['reserved_domains' => $v])->assertStatus(422)->assertJsonPath('data.errors.0.path', 'reserved_domains');
    }

    // ------------------------------------------------------------------ 官方企业

    public function test_official_company_is_checked_by_name_and_logged(): void
    {
        $this->plat['names'] = [101 => '津点科技', 202 => '海川'];
        $this->plat['company'] = [303 => 'suspended', 404 => 'missing'];
        $this->on([], null);
        $set = fn (mixed $v) => $this->settings(['official_company' => $v]);
        $set(['id' => 101, 'name' => '津点科技有限公司'])->assertStatus(409)->assertJsonPath('code', 'OFFICIAL_COMPANY_NAME')->assertJsonPath('data.name', '津点科技');
        foreach ([['id' => 303, 'name' => '企业303'], ['id' => 404, 'name' => '企业404'], ['id' => '101', 'name' => '津点科技'], ['id' => 101], ['id' => 0, 'name' => 'x'], 101, 'x', []] as $bad) {
            $set($bad)->assertStatus(422)->assertJsonPath('data.errors.0.path', 'official_company');
        }
        $this->assertSame(0, app(CdnSettings::class)->officialCompany());
        $this->assertSame(0, DomainEvent::query()->where('action', 'settings.official_company')->count());
        $set(['id' => 101, 'name' => '津点科技'])->assertOk()->assertJsonPath('data.official_company', ['id' => 101, 'name' => '津点科技']);
        $set(['id' => 101, 'name' => '津点科技'])->assertOk();   // 没变不记
        $set(['id' => 202, 'name' => '海川'])->assertOk();
        $set(null)->assertOk()->assertJsonPath('data.official_company', null);
        $this->assertSame(['官方企业：没有设 → 津点科技（编号 101）', '官方企业：津点科技（编号 101） → 海川（编号 202）', '官方企业：海川（编号 202） → 没有设'],
            DomainEvent::query()->where('action', 'settings.official_company')->orderBy('id')->pluck('message')->all());
    }

    public function test_only_platform_super_admin_can_change_it(): void
    {
        $this->on([], null);
        $rev = app(CdnSettings::class)->view()['revision'];
        $body = ['revision' => $rev, 'official_company' => ['id' => 101, 'name' => '企业101']];
        $this->putJson('/api/v1/website-admin/cdn/settings', $body, ['X-Company-Role' => 'admin'] + $this->platformHeaders())->assertStatus(403);
        $this->putJson('/api/v1/website-admin/cdn/settings', $body, $this->gatewayHeaders(101, 11))->assertStatus(403);
        $this->assertSame(0, app(CdnSettings::class)->officialCompany());
    }

    public function test_settings_cannot_orphan_a_bound_domain(): void
    {
        $this->openSite();
        $this->on();
        $this->addDomain('www.jdyclouds.com')->assertCreated();
        $this->official(202)->assertStatus(409)->assertJsonPath('code', 'OFFICIAL_COMPANY_IN_USE');
        $this->official(null)->assertStatus(409)->assertJsonPath('code', 'OFFICIAL_COMPANY_IN_USE');
        $this->settings(['reserved_domains' => ['www']])->assertStatus(409)->assertJsonPath('code', 'RESERVED_IN_USE');
        $this->settings(['reserved_domains' => ['api']])->assertOk();
        $this->assertSame(101, app(CdnSettings::class)->officialCompany());
    }

    /** 绕过设置页的检查直接改了库：没生效的域名走到下一步也会停住；和平台无关的域名照常 */
    public function test_engine_rechecks_before_going_further(): void
    {
        $this->openSite();
        $this->on();
        $a = $this->addDomain('www.jdyclouds.com')->assertCreated();
        $b = $this->addDomain('www.haichuan.cn')->assertCreated();
        foreach ([$a, $b] as $r) {
            $this->dnsFake->set($r->json('data.records.0.host'), 'TXT', [$r->json('data.records.0.value')]);
        }
        $row = \Illuminate\Support\Facades\DB::table('site_cdn_settings')->where('id', 1);
        $data = json_decode((string) $row->value('data'), true);
        \Illuminate\Support\Facades\DB::table('site_cdn_settings')->where('id', 1)->update(['data' => json_encode(['official_company' => null] + $data)]);
        $this->tick();
        $d = $this->dom($a->json('data.id'));
        $this->assertSame(['failed', 'DOMAIN_NOT_ALLOWED', null], [$d->status, $d->error_code, $d->claim_key]);
        $this->assertSame('verified', $this->dom($b->json('data.id'))->status);
    }

    // ------------------------------------------------------------------ 更严的内容要求

    private function partnerKits(): void
    {
        $root = $this->publishRoot.'/_kits';
        $kit = (string) file_get_contents(app_path('SitePartnerKit/Assets/kit.js'));
        foreach (['pk9_plain_1' => null, 'pk9_kit_1' => $kit, 'pk9_evil_1' => $kit."\nfetch('https://x.cn')"] as $type => $js) {
            File::copyDirectory(resource_path('sections/text_image'), "$root/sections/$type");
            $s = json_decode((string) file_get_contents("$root/sections/$type/schema.json"), true);
            $s['title'] = $type;
            $s['x-meta'] = ['owner' => 'partner:9', 'price_mode' => 'free', 'status' => 'listed'];
            file_put_contents("$root/sections/$type/schema.json", json_encode($s));
            $js === null ? File::delete("$root/sections/$type/script.js") : file_put_contents("$root/sections/$type/script.js", $js);
        }
        foreach (['pk9-calm-1' => '', 'pk9-evil-1' => '<script>1</script>'] as $k => $add) {
            File::copyDirectory(resource_path('themes/steady-blue'), "$root/themes/$k");
            $t = json_decode((string) file_get_contents("$root/themes/$k/theme.json"), true);
            file_put_contents("$root/themes/$k/theme.json", json_encode(['key' => $k, 'name' => $k, 'owner' => 'partner:9', 'is_default' => false] + $t));
            file_put_contents("$root/themes/$k/layout.blade.php", (string) file_get_contents("$root/themes/$k/layout.blade.php").$add);
        }
        $this->app->instance(ThemeRegistry::class, new ThemeRegistry([...(array) config('site.theme_paths'), resource_path('themes'), "$root/themes"]));
        $this->app->instance(SectionRegistry::class, new SectionRegistry([...(array) config('site.section_paths'), resource_path('sections'), "$root/sections"]));
        $this->app->forgetInstance(PlatformSite::class);
    }

    private static function cfg(string $theme, string ...$types): array
    {
        return ['theme' => $theme, 'pages' => [['key' => 'home', 'sections' => array_map(static fn (string $t): array => ['type' => $t], $types)]]];
    }

    public function test_only_partner_content_with_foreign_script_counts(): void
    {
        $this->partnerKits();
        $g = app(PlatformSite::class);
        $this->assertSame([], $g->scripted(self::cfg('steady-blue', 'hero', 'text_image', 'pk9_plain_1', 'pk9_kit_1')));
        $this->assertSame([], $g->scripted(self::cfg('pk9-calm-1')));
        $this->assertSame(['主题「pk9-evil-1」', '区块「pk9_evil_1」'], $g->scripted(self::cfg('pk9-evil-1', 'hero', 'pk9_evil_1')));
        // 平台自己的全部主题、区块都不算
        foreach (array_map('basename', glob(resource_path('themes').'/*', GLOB_ONLYDIR) ?: []) as $t) {
            $this->assertSame([], $g->scripted(self::cfg($t, ...array_map('basename', glob(resource_path('sections').'/*', GLOB_ONLYDIR) ?: []))), $t);
        }
    }

    public function test_partner_script_blocks_bind_publish_rollback_and_review_only_on_the_platform_domain(): void
    {
        $this->liveSite();
        $this->partnerKits();
        $this->on();
        $site = Site::query()->where('company_id', 101)->firstOrFail();
        $actor = new SiteActor('company', 101, 11);
        $evil = SiteVersion::query()->create(['site_id' => $site->id, 'version' => 7, 'status' => 'pending_review', 'config' => self::cfg('steady-blue', 'pk9_evil_1'), 'actor_type' => 'company', 'created_by' => 11]);
        $g = app(PlatformSite::class);
        // 别的域名不受影响
        $this->addDomain('www.haichuan.cn')->assertCreated();
        $this->assertSame('allow', $g->check($site, $evil->config, $actor)->decision);
        $g->assertVersion($site, $evil);
        // 有等审核的版本带脚本：不能绑
        $this->addDomain('www.jdyclouds.com')->assertStatus(422)->assertJsonPath('code', 'SITE_PARTNER_SCRIPT');
        $evil->update(['status' => 'superseded']);
        $this->addDomain('www.jdyclouds.com')->assertCreated();
        $this->assertSame('reject', $g->check($site, $evil->config, $actor)->decision);
        $this->assertSame('allow', $g->check($site, self::cfg('steady-blue', 'pk9_kit_1'), $actor)->decision);
        $p = $this->publish();
        $this->assertTrue($p->isSuccessful(), (string) $p->getContent());
        File::ensureDirectoryExists(app(\App\Site\Publish\PublishFs::class)->versionDir($site->id, 7));
        $live = $site->refresh()->published_version_id;
        foreach (['superseded' => fn () => app(Publisher::class)->rollback($site, 7, $actor), 'pending_review' => fn () => app(Publisher::class)->activate($evil->refresh(), $actor)] as $st => $go) {
            $evil->update(['status' => $st]);
            try {
                $go();
                $this->fail('应拒绝');
            } catch (SiteException $e) {
                $this->assertSame('SITE_PARTNER_SCRIPT', $e->errorCode);
            }
            $this->assertSame([$live, $st], [$site->refresh()->published_version_id, $evil->refresh()->status]);
        }
        $this->assertContains(PlatformSite::class, array_map(static fn ($x): string => $x::class, iterator_to_array(app()->tagged('site.publish_guards'))));
    }

    /** 统计只收两家 + 编号；配置里没有能填脚本的地方 */
    public function test_no_way_to_put_own_script_in_the_config(): void
    {
        [, $cfg] = $this->openSite();
        $ok = $this->richConfig($cfg);
        $this->saveConfig(['analytics' => ['provider' => 'baidu', 'id' => 'abc123def456']] + $ok)->assertOk();
        foreach ([['provider' => 'google', 'id' => 'abc123'], ['provider' => 'baidu', 'id' => 'a"><script>1</script>'], ['provider' => 'baidu', 'id' => 'abc123', 'code' => '<script>1</script>']] as $a) {
            $rev = $this->getJson('/api/v1/website/site', $this->gatewayHeaders(101, 11))->json('data.revision');
            $this->saveConfig(['analytics' => $a, 'revision' => $rev] + $ok)->assertStatus(422);
        }
        $this->assertSame([], array_values(array_filter(ConfigValidator::TOP_KEYS, static fn (string $k): bool => preg_match('/script|js|html|head_extra|code/i', $k) === 1)));
    }

    // ------------------------------------------------------------------ 原来的网站

    public function test_warns_when_the_name_still_points_elsewhere(): void
    {
        $this->liveSite();
        $this->startStub(['plan_limits' => ['default' => 9]]);
        $this->official()->assertOk();
        $this->dnsFake->set('www.jdyclouds.com', 'A', ['203.0.113.77']);
        $r = $this->addDomain('www.jdyclouds.com')->assertCreated()->assertJsonPath('data.old_site.points_to', ['203.0.113.77']);
        $this->assertStringContainsString('原来那里的网站会打不开', $r->json('data.old_site.message'));
        $this->addDomain('new.jdyclouds.com')->assertCreated()->assertJsonPath('data.old_site', null);
        $this->dnsFake->down = (array) config('site_domain.dns_servers');
        $this->addDomain('b.jdyclouds.com')->assertCreated()->assertJsonPath('data.old_site', null);   // 查不到就不提醒，不挡添加
        $this->dnsFake->down = [];
        $id = $r->json('data.id');
        $this->dnsFake->set($r->json('data.records.0.host'), 'TXT', [$r->json('data.records.0.value')]);
        $this->tick();
        $this->admin('POST', "domains/$id/approve")->assertOk();
        $this->tick();
        $this->assertSame('pending_cname', $this->dom($id)->status);
        $show = fn () => collect($this->getJson('/api/v1/website/domains', $this->gatewayHeaders(101, 11))->json('data.items'))->firstWhere('id', $id);
        $this->assertSame(['203.0.113.77'], $show()['old_site']['points_to']);
        $this->dnsFake->set('www.jdyclouds.com', 'CNAME', [(string) $this->dom($id)->cname_target]);
        $this->tick(301);
        $this->assertNull($show()['old_site']);
    }

    // ------------------------------------------------------------------ 数量、走到底

    public function test_company_limit_only_raises_that_company(): void
    {
        config(['site_domain.company_limits' => ['101:2', '303:5', 'bad', '404:x']]);
        $this->on(['plan_limits' => ['default' => 1, 'plans' => ['JDY3' => 3, 'JDY0' => 0]]], null);
        $s = app(CdnSettings::class);
        $this->assertSame([2, 3, 2, 1, 5, 1, 1], [$s->limitFor('', 101), $s->limitFor('JDY3', 101), $s->limitFor('JDY0', 101), $s->limitFor('', 102), $s->limitFor('', 303), $s->limitFor('', 404), $s->limitFor('', 1010)]);
    }

    /** 根域名 + www 走到底：CDN 网站、证书、官网机清单里只有这两个名字，没有泛域名 */
    public function test_apex_and_www_go_live_without_wildcards(): void
    {
        $this->liveSite();
        $this->startStub(['plan_limits' => ['default' => 1]]);
        $this->official()->assertOk();
        config(['site_domain.company_limits' => ['101:2']]);
        $r = $this->addDomain('jdyclouds.com')->assertCreated()->assertJsonPath('data.is_apex', true)
            ->assertJsonPath('data.records.0.host_record', '_jdy-site')->assertJsonPath('data.records.0.host', '_jdy-site.jdyclouds.com')->assertJsonPath('data.records.1.host_record', '@');
        $w = $this->addDomain('www.jdyclouds.com')->assertCreated()->assertJsonPath('data.records.0.host_record', '_jdy-site.www')->assertJsonPath('data.records.1.host_record', 'www');
        $ids = [$r->json('data.id'), $w->json('data.id')];
        foreach ([$r, $w] as $x) {
            $this->dnsFake->set($x->json('data.records.0.host'), 'TXT', [$x->json('data.records.0.value')]);
        }
        $this->tick();
        foreach ($ids as $id) {
            $this->admin('POST', "domains/$id/approve")->assertOk();
        }
        $this->tick();
        $this->tick();
        foreach ($ids as $id) {
            $d = $this->dom($id);
            $this->assertSame('pending_cname', $d->status);
            $this->dnsFake->set($d->domain, 'CNAME', [(string) $d->cname_target]);   // DNSPod 根域名直接答 CNAME
        }
        for ($i = 0; $i < 8; $i++) {
            $this->tick(301);
        }
        foreach ($ids as $id) {
            $this->assertSame('active', $this->dom($id)->status, (string) $this->dom($id)->error_code);
        }
        $hosts = array_merge(...array_map(static fn (array $s): array => array_column($s['domains'], 'host'), $this->manifest()['sites']));
        sort($hosts);
        $this->assertSame(['jdyclouds.com', 'www.jdyclouds.com'], $hosts);
        $this->assertStringNotContainsString('*.', json_encode($this->manifest()['sites'], JSON_UNESCAPED_SLASHES));
        $sent = '';
        foreach ($this->stubLog() as $l) {
            $sent .= json_encode($l, JSON_UNESCAPED_SLASHES);
        }
        $this->assertStringContainsString('jdyclouds.com', $sent);
        $this->assertStringNotContainsString('*.jdyclouds.com', $sent);
        $this->tick(90000);
        $this->assertSame('active', $this->dom($ids[0])->status);
    }

    /** 根域名的 CNAME 被服务商换成了 A：自己看不出来时以 CDN 的检查为准 */
    public function test_flattened_apex_is_accepted_when_the_cdn_confirms(): void
    {
        $this->liveSite();
        $this->startStub(['plan_limits' => ['default' => 1]]);
        $this->official()->assertOk();
        $r = $this->addDomain('jdyclouds.com')->assertCreated();
        $id = $r->json('data.id');
        $this->dnsFake->set($r->json('data.records.0.host'), 'TXT', [$r->json('data.records.0.value')]);
        $this->tick();
        $this->admin('POST', "domains/$id/approve")->assertOk();
        $this->tick();
        $this->assertSame('pending_cname', $this->dom($id)->status);
        $this->dnsFake->set('jdyclouds.com', 'A', ['203.0.113.9']);
        $this->tick(301);
        $this->assertSame('pending_cname', $this->dom($id)->status);
        $this->fault('POST .*/check-dns', ['status' => 200, 'body' => ['code' => 0, 'data' => ['matches' => true]]], 2);
        for ($i = 0; $i < 6; $i++) {
            $this->tick(301);
        }
        $this->assertSame('active', $this->dom($id)->status, (string) $this->dom($id)->error_code);
    }
}
