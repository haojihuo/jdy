<?php

namespace App\Market\Ports;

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

    public function batch2(): bool
    {
        return (bool) config('installer_market.batch2', false);
    }
}
