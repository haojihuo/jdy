<?php

namespace App\SiteDomain\Console;

use App\SiteDomain\Cdn\Cdn007Client;
use App\SiteDomain\Cdn\Cdn007Driver;
use App\SiteDomain\Cdn\CdnError;
use App\SiteDomain\Cdn\CdnLock;
use App\SiteDomain\Models\CdnResource;
use App\SiteDomain\Models\SiteDomain;
use App\SiteDomain\Services\CdnSettings;
use App\SiteDomain\Support\DomainName;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * 真实密钥联调（交接 product/sitedom-handoff/D1.md）。密钥只从平台设置 / 环境变量读，命令行不收。
 *   第一段（只读）  site-domain:live-check --stage=read
 *   第二段（会写）  site-domain:live-check --stage=write --domain=X --confirm=X --icp-confirmed   可以反复跑，从停下的地方接着做
 *   清理            site-domain:live-check --stage=cleanup --domain=X --confirm=X
 * 第二段单独建一个登记为 livecheck 的 CDN 网站，不碰客户的；清理只删自己登记的。返回内容只打印字段名和类型，不打印账号信息。
 */
class LiveCheck extends Command
{
    protected $signature = 'site-domain:live-check {--stage=read : read / write / cleanup} {--domain= : 测试域名} {--confirm= : 再写一遍域名，表示确认会真的改 CDN}
        {--icp-confirmed : 已确认该域名在大陆备案并在接入商办好接入备案}';

    protected $description = '007CDN 真实密钥联调：先只读，后用一个测试域名走一遍';

    private const SCOPE = 'livecheck';

    public function handle(CdnSettings $settings): int
    {
        [$id, $secret] = $settings->credentials();
        try {
            $http = new Cdn007Client($id, $secret);

            return match ($this->option('stage')) {
                'read' => $this->read($http),
                'write' => $this->guarded() ?? $this->write($http, $settings->data()),
                'cleanup' => $this->guarded(false) ?? $this->cleanup($http),
                default => $this->bad('--stage 只能是 read / write / cleanup'),
            };
        } catch (CdnError $e) {
            return $this->bad($e->errorCode.' '.$e->getMessage());
        }
    }

    private function bad(string $m): int
    {
        $this->error($m);

        return self::FAILURE;
    }

    private function read(Cdn007Client $http): int
    {
        $fail = 0;
        foreach (['账号' => '/open/user/profile', '集群' => '/open/user/clusters/available', '已购套餐和权益' => '/open/user/packages/my', '已购流量包' => '/open/user/traffic-packages', '按量报价' => '/open/user/cluster-pricing',
            'WAF 模板' => '/open/user/waf/templates', '网站列表' => '/open/user/servers', '证书列表' => '/open/user/certificates', '过白申请' => '/open/user/domain-whitelist/requests'] as $label => $path) {
            try {
                $data = $http->get($path)['data'];
                $this->info($label.'：可用');
                $this->line('  '.self::shape($data));
                if ($path === '/open/user/packages/my' || $path === '/open/user/clusters/available') {
                    $this->line('  '.json_encode((new Cdn007Driver($http))->quota()[str_contains($path, 'packages') ? 'packages' : 'clusters'], JSON_UNESCAPED_UNICODE));
                }
            } catch (CdnError $e) {
                $fail++;
                $this->warn($label.'：'.$e->errorCode.' '.$e->getMessage());
            }
        }
        $this->line('回源出口 IP 要有网站后才能查，在第二段里看。');

        return $fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function guarded(bool $icp = true): ?int
    {
        $d = DomainName::parse((string) $this->option('domain'))->ascii;
        if ($this->option('confirm') !== $this->option('domain')) {
            return $this->bad('这一步会真的改 CDN。确认的话加 --confirm='.$d);
        }
        if ($icp && ! $this->option('icp-confirmed')) {
            return $this->bad('大陆节点只能接已备案的域名。确认已备案的话加 --icp-confirmed');
        }
        if (SiteDomain::query()->kept()->where('domain', $d)->exists()) {
            return $this->bad('这个域名有企业在用，不能拿来联调');
        }

        return null;
    }

    private function write(Cdn007Client $http, array $data): int
    {
        $domain = DomainName::parse((string) $this->option('domain'))->ascii;
        foreach (['cluster_id', 'billing_source_id'] as $k) {
            if ($data[$k] === '') {
                return $this->bad('平台设置里还没选 '.$k);
            }
        }
        if ($data['origin']['host'] === '') {
            return $this->bad('平台设置里还没填官网机地址');
        }

        return CdnLock::run('cdn007', self::SCOPE, function () use ($http, $data, $domain): int {
            $drv = new Cdn007Driver($http);
            $q = CdnResource::query()->where(['driver' => 'cdn007', 'scope' => self::SCOPE]);
            if ((clone $q)->where('kind', 'domain')->where('name', '<>', $domain)->exists()) {
                return $this->bad('上次联调用的是另一个域名，请先清理');
            }
            $srv = (clone $q)->where('kind', 'server')->first() ?? CdnResource::query()->create(['driver' => 'cdn007', 'kind' => 'server', 'scope' => self::SCOPE, 'name' => 'jdysite-livecheck-'.bin2hex(random_bytes(4)), 'secret_enc' => Str::random(48)]);
            $dom = CdnResource::query()->firstOrCreate(['driver' => 'cdn007', 'kind' => 'domain', 'name' => $domain], ['scope' => self::SCOPE]);
            $drv->ensureSite($srv, $domain, $data);
            $this->info('1 建网站：完成。接入地址 '.$srv->cname);
            $hh = $drv->applyOrigin($srv, $data['origin']);
            $this->line('1b 源站：'.$data['origin']['scheme'].' 端口 '.$data['origin']['port'].'；CDN 记录的回源 Host：'.($hh === '' ? '空' : $hh).'  结构 '.self::shape($http->get('/open/user/servers/'.$srv->remote_id.'/origins')['data']));
            $drv->addDomain($srv, $dom);
            $this->info('2 加域名：完成');
            try {
                $this->line('3 回源出口 IP：'.implode(' ', $drv->egressIps($srv)).'  结构 '.self::shape($http->get('/open/user/servers/'.$srv->remote_id.'/origin-egress')['data']));
            } catch (CdnError $e) {
                $this->warn('3 回源出口 IP：'.$e->getMessage());
            }
            $hdr = CdnResource::query()->firstOrCreate(['driver' => 'cdn007', 'kind' => 'header', 'name' => 'X-Jdy-Origin-Key@'.$srv->name], ['scope' => self::SCOPE]);
            try {
                $drv->setRequestHeader($srv, $hdr, 'X-Jdy-Origin-Key', (string) $srv->secret_enc);
                $this->info('4 回源请求头：套餐支持');
            } catch (CdnError $e) {
                $this->warn('4 回源请求头：'.$e->errorCode.'（正式接入时会退到只靠 IP 名单）'.$e->getMessage());
            }
            $dns = $drv->checkDns($srv, $domain);
            if ($dns['matches'] !== true) {
                $this->warn('5 解析：还没生效。请给 '.$domain.' 加 CNAME → '.$srv->cname.'，生效后再跑一次同样的命令。'.$dns['message']);

                return self::SUCCESS;
            }
            $this->info('5 解析：已生效');
            $cert = CdnResource::query()->firstOrCreate(['driver' => 'cdn007', 'kind' => 'certificate', 'name' => $domain], ['scope' => self::SCOPE]);
            $drv->requestCert($srv, $cert, $domain, $data['le_email']);
            $s = $drv->certStatus($cert);
            $this->line('6 证书：'.$s['status'].' '.$s['message'].'  结构 '.self::shape($http->get('/open/user/certificates/'.$cert->remote_id.'/detail')['data']));
            if ($s['status'] !== 'issued') {
                $this->warn('证书还没好，过几分钟再跑一次同样的命令。');

                return self::SUCCESS;
            }
            $drv->bindCert($srv, $cert);
            $drv->setRedirect($srv, true);
            $this->info('7 绑证书、开 https：完成。请在外网打开 https://'.$domain.'/ 检查（官网机日志里的域名必须是 '.$domain.'，不是 IP 或别的域名，才说明 CDN 保留了访客 Host）；完了用 --stage=cleanup 清理');
            $this->line('8 按域名流量：'.json_encode($drv->hostTraffic($srv, now()->toDateString())));

            return self::SUCCESS;
        });
    }

    private function cleanup(Cdn007Client $http): int
    {
        $domain = DomainName::parse((string) $this->option('domain'))->ascii;

        return CdnLock::run('cdn007', self::SCOPE, function () use ($http, $domain): int {
            $drv = new Cdn007Driver($http);
            $get = static fn (string $kind, ?string $name = null): ?CdnResource => CdnResource::query()->where(['driver' => 'cdn007', 'scope' => self::SCOPE, 'kind' => $kind])->when($name !== null, fn ($q) => $q->where('name', $name))->first();
            $srv = $get('server');
            $dom = $get('domain', $domain);
            $cert = $get('certificate', $domain);
            if ($srv === null) {
                $this->line('没有登记过的联调资源');

                return self::SUCCESS;
            }
            if ($drv->adoptSite($srv)) {
                if ($dom !== null) {
                    try {
                        $drv->removeDomain($srv, $dom);
                        $this->info('解绑域名：完成');
                    } catch (CdnError $e) {
                        $this->warn('解绑域名：'.$e->getMessage().'（多半是不让删最后一个，随网站一起删）');
                    }
                }
                if ($cert !== null) {
                    $drv->adoptCert($srv, $cert, $domain);
                    $drv->unbindCert($srv, $cert);
                }
            }
            if ($cert !== null) {
                $drv->deleteCert($cert);
                $this->info('删证书：完成');
            }
            $drv->deleteSite($srv);
            $this->info('删网站：完成');
            CdnResource::query()->where(['driver' => 'cdn007', 'scope' => self::SCOPE])->delete();

            return self::SUCCESS;
        });
    }

    /** 只留字段名和类型 */
    private static function shape(mixed $v, int $depth = 0): string
    {
        if (! is_array($v)) {
            return get_debug_type($v);
        }
        if ($v === [] || $depth >= 4) {
            return '[]';
        }
        if (array_is_list($v)) {
            return '['.self::shape($v[0], $depth + 1).' ×'.count($v).']';
        }
        $o = [];
        foreach (array_slice($v, 0, 60, true) as $k => $x) {
            $o[] = $k.':'.self::shape($x, $depth + 1);
        }

        return '{'.implode(', ', $o).'}';
    }
}
