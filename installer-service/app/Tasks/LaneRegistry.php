<?php

namespace App\Tasks;

/**
 * 给应用市场（MI）注册通道的接口（W1；市场契约 15 §5.3）。实现：TaskRegistry（容器单例，按本接口名也能解析）。
 *
 *   app(LaneRegistry::class)->register('market', 2, ['install', 'upgrade', ...]);
 *   app(LaneRegistry::class)->register('review', 1, ['package_verify', ...], false);
 *
 * - $workers：该通道同时最多几个 worker（installer:work --lane=<通道> 的名额，见 LaneLocks）；覆盖 config installer.lanes 同名项。
 * - $taskKinds：归入该通道的任务类型。处理器照旧用 TaskRegistry::set(kind, class) 或 registerKind(kind, class, lane) 注册，先后顺序无所谓。
 * - $companyWriteLock：true（默认）= 这些任务按「写哪家企业」加企业锁（installer_company_locks，同一企业同时只跑 1 个写任务）；
 *   企业号取处理器的 WritesCompany::writeCompanyId()，没实现则取 payload.origin_company_id，再没有取 payload.company_id。
 *   false = 不加企业锁（只读 / 只动审核沙箱的任务）。
 */
interface LaneRegistry
{
    public function register(string $lane, int $workers, array $taskKinds, bool $companyWriteLock = true): void;
}
