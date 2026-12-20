<?php

namespace App\Docgen\Tenancy;

use LogicException;

/**
 * 「现在是在替哪家企业干活」。请求里由 RequireGatewayContext 设，worker 里每个任务开头设、结尾清。
 * 所有带企业号的模型（BelongsToCompany）查库时都从这里取企业号；没设就抛错，不会查出全部企业的数据。
 */
final class CompanyContext
{
    private ?int $companyId = null;

    public function set(int $companyId): void
    {
        if ($companyId <= 0) {
            throw new LogicException('company id must be positive');
        }
        $this->companyId = $companyId;
    }

    public function clear(): void
    {
        $this->companyId = null;
    }

    public function has(): bool
    {
        return $this->companyId !== null;
    }

    public function id(): int
    {
        if ($this->companyId === null) {
            throw new LogicException('no company context: refusing to touch tenant data');
        }

        return $this->companyId;
    }

    /** 在指定企业下执行一段代码，执行完恢复原来的企业（worker、命令行用） */
    public function run(int $companyId, callable $fn): mixed
    {
        $previous = $this->companyId;
        $this->set($companyId);
        try {
            return $fn();
        } finally {
            $this->companyId = $previous;
        }
    }
}
