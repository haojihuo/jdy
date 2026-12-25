<?php

namespace App\Market\Ports;

use App\Market\Support\ServiceHttp;
use App\Support\InstallerException;
use App\Tenant\OssClient;
use Jdy2\TenantKit\Adapters\AdapterRegistry;
use Jdy2\TenantKit\Adapters\AiTool;
use Jdy2\TenantKit\Adapters\DataFactory;
use Jdy2\TenantKit\Adapters\DemoData;
use Jdy2\TenantKit\Adapters\Docgen;
use Jdy2\TenantKit\Adapters\Message;
use Jdy2\TenantKit\Adapters\Ports\AssetPort;
use Jdy2\TenantKit\Adapters\Ports\MigrationPort;
use Jdy2\TenantKit\Adapters\QrCode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * 按「企业 + 操作人 + 任务」造 kit 的适配器登记表与各 Port（MK.md §4「适配器注册」）。
 * 二批对象（二维码、示例数据、数据迁移）受 MARKET_OBJECTS_BATCH2_ENABLED 控制：关时 withoutBatch2()，且不跑 MigrationExecutor。
 * 测试里整体换成内存实现（容器 instance）。
 */
class PortFactory
{
    public function __construct(private readonly OssClient $oss) {}

    public function registry(PortContext $c, bool $mirror = false): AdapterRegistry
    {
        $r = new AdapterRegistry([
            new AiTool(new HttpAiToolPort($c, $mirror)),
            new DataFactory(new HttpDataFactoryPort($c)),
            new Message(new HttpMessagePort($c)),
            new Docgen(new HttpDocgenPort($c)),
            new QrCode(new HttpQrCodePort($c)),
            new DemoData(new HttpFormsPorts($c)),
        ]);

        return $this->batch2() ? $r : $r->withoutBatch2();
    }

    public function assets(PortContext $c): AssetPort
    {
        return new OssAssetPort($this->oss, $c);
    }

    public function migration(PortContext $c, string $suffix = ''): MigrationPort
    {
        return new HttpFormsPorts($c, $suffix);
    }

    /** 数据导出用的整行分页读 */
    public function forms(PortContext $c): object
    {
        return new HttpFormsPorts($c);
    }

    /**
     * license_enforce 的停用 / 还原口：object 类型 → [suspend(ids, sys), resume(items)]。
     *
     * @return array{suspend: callable(list<int>, int): array, resume: callable(list<array>): array}
     */
    public function enforcer(PortContext $c, string $object): array
    {
        return match ($object) {
            'dataflow' => ['suspend' => fn (array $ids, int $sys) => (new HttpDataFactoryPort($c))->suspend($sys, $ids), 'resume' => fn (array $items) => (new HttpDataFactoryPort($c))->resume($items)],
            'message' => ['suspend' => fn (array $ids, int $sys) => (new HttpMessagePort($c))->suspend($ids), 'resume' => fn (array $items) => (new HttpMessagePort($c))->resume($items)],
            'docgen' => ['suspend' => fn (array $ids, int $sys) => (new HttpDocgenPort($c))->suspend($ids), 'resume' => fn (array $items) => (new HttpDocgenPort($c))->resume($items)],
            'qrcode' => ['suspend' => fn (array $ids, int $sys) => (new HttpQrCodePort($c))->suspend($ids), 'resume' => fn (array $items) => (new HttpQrCodePort($c))->resume($items)],
            'ai_tool' => [
                'suspend' => function (array $ids, int $sys) use ($c) {
                    $p = new HttpAiToolPort($c);
                    $out = [];
                    foreach ($ids as $id) {
                        $out = array_merge($out, (array) ($p->suspend((int) $id)['suspended'] ?? []));
                    }

                    return ['suspended' => $out];
                },
                'resume' => function (array $items) use ($c) {
                    $p = new HttpAiToolPort($c);
                    foreach ($items as $it) {
                        $p->resume((int) $it['id']);
                    }

                    return ['resumed' => array_column($items, 'id')];
                },
            ],
            default => throw new \InvalidArgumentException('不支持停用的对象 '.$object),
        };
    }

    /**
     * 挂在这个系统上的数据流、消息提醒、单据转换、二维码（按系统编号各问一次）。哪个问不到就抛异常。
     * 问不全的：数据流不挂在系统上、挂在公共编号下的；只发通知的单据规则；二维码功能没开时的二维码。
     *
     * @return array<string, list<int>>
     */
    public function links(PortContext $c, int $sys): array
    {
        $ids = static fn (array $rows): array => array_values(array_filter(array_map(static fn ($r) => (int) ($r['id'] ?? 0), $rows)));

        return ['数据流' => $ids(array_filter((new HttpDataFactoryPort($c))->listFlows($sys), static fn ($f) => (int) ($f['app_id'] ?? $sys) === $sys)),
            '消息提醒' => $ids((new HttpMessagePort($c))->listMessages($sys)), '单据转换' => $ids((new HttpDocgenPort($c))->listRules($sys)),
            '二维码' => $this->batch2() ? $ids((new HttpQrCodePort($c))->listConfigs($sys)) : []];
    }

    /**
     * 成员和账号状态，问企业服务（它发布表单时拦冻结的人，查的是同一处）。$sys 给了 = 能进这个系统的人；null = 企业的超级管理员。
     * status：active / frozen；null = 查不到，不能当成没冻结。整个问不到就抛异常
     *
     * @return array<int, array{user: int, name: string, status: ?string}> 按员工编号
     */
    public function members(PortContext $c, ?int $sys): array
    {
        $token = (string) config('installer.services.internal_service_token', '');
        $url = config('installer.services.company').'/api/v1/'.($sys !== null ? 'system-apps/'.$sys.'/access-members' : 'org/members');
        try {
            $r = Http::timeout((int) config('installer.services.timeout', 30))->acceptJson()->withHeaders(array_filter(['X-Company-Id' => (string) $c->companyId, 'X-User-Id' => (string) $c->userId,
                'X-Internal-Service-Token' => $token !== '' ? $token : null, 'X-Service-Name' => 'installer-service']))->get($url, $sys !== null ? [] : ['permission_level' => 'super_admin', 'page_size' => 100]);
        } catch (ConnectionException) {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', '企业服务连不上，查不到成员有没有被冻结', 503);
        }
        if (! $r->successful() || ! is_array($r->json('items'))) {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', '企业服务返回 '.$r->status().'，查不到成员有没有被冻结', 503);
        }
        $out = [];
        foreach ($r->json('items') as $m) {
            $out[(int) ($m['iam_user_id'] ?? $m['id'] ?? 0)] = ['user' => (int) ($m['user_id'] ?? 0), 'name' => (string) ($m['display_name'] ?? ''), 'status' => ((string) ($m['member_status'] ?? '')) ?: null];
        }

        return $out;
    }

    /** 企业现在有几条（和各服务自己的拦截同口径）：data_factory_cards / max_docgen_rules */
    public function usage(PortContext $c, string $meter): int
    {
        [$svc, $path] = match ($meter) {
            'data_factory_cards' => ['datafactory', '/api/v1/internal/market/datafactory/usage'],
            'max_docgen_rules' => ['docgen', '/api/v1/internal/market/docgen/usage'],
            default => throw new \InvalidArgumentException('不认识的用量 '.$meter),
        };
        $d = ServiceHttp::send($svc, 'GET', ServiceHttp::url($svc, $path), ServiceHttp::marketHeaders($svc, $c->companyId));
        if (! is_numeric($d['used'] ?? null)) {
            throw new \RuntimeException($svc.' 没有返回用量');
        }

        return (int) $d['used'];
    }

    public function batch2(): bool
    {
        return (bool) config('installer_market.batch2', false);
    }
}
