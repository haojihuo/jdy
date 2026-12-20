<?php

namespace App\Market\Ports;

use Jdy2\TenantKit\Support\Canonical;

/**
 * 一次任务里各 Port 共用的上下文：企业、操作人、任务号（幂等键前缀）。
 *
 * 幂等键（MG 注意项）：kit 的 Port 签名里没有包内键，所以用「安装任务 id + 对象内容哈希（+ 同内容第几个）」——
 * 对象内容来自包内对象，同一任务重试时重建的内容逐字相同，效果等同「任务 id + 包内键」；不同任务（重装）不会撞键。
 * forms 要求键 8–120 位、只含 [A-Za-z0-9:_\-.]，这里的格式 mk<任务>:<类型>:<哈希16>:<序号> 满足。
 */
final class PortContext
{
    /** @var array<string, int> */
    private array $seen = [];

    public function __construct(
        public readonly int $companyId,
        public readonly int $userId,
        public readonly int $taskId,
        public readonly ?int $installationId = null,
        public readonly bool $sandbox = false,
    ) {}

    public function idem(string $type, mixed $content): string
    {
        $h = substr(hash('sha256', Canonical::json($content)), 0, 16);
        $base = 'mk'.$this->taskId.':'.$type.':'.$h;
        $n = $this->seen[$base] = ($this->seen[$base] ?? 0) + 1;

        return $base.':'.$n;
    }

    /** 数据迁移批号（forms bulk-patch 的 migration_id 由 MI 补，MG 注意项） */
    public function migrationId(string $suffix = ''): string
    {
        return substr('mig'.($this->installationId ?? 0).'-t'.$this->taskId.($suffix !== '' ? '-'.preg_replace('/[^A-Za-z0-9_.-]+/', '_', $suffix) : ''), 0, 64);
    }

    /** 示例数据标签（forms demo-seed 的 tag） */
    public function demoTag(): string
    {
        return 'market-demo-'.($this->installationId ?? ('t'.$this->taskId));
    }
}
