<?php

namespace App\Page\Query;

use App\Page\Platform\CompanyClient;
use App\Page\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Cache;

/**
 * 两道门：
 *   canOpen    这个人能不能打开这个栏目（栏目发布时选的人里有没有他）。看页面、取数，每一次都先过这道门。
 *   canDesign  这个人能不能做这个页面（企业管理员，有这个系统的设计权限，而且有「表单设计器维护/发布」权限，和保存看板要的一样）。建页面、存版本、发布、预览没发布的版本要过。
 *   R1：canDesign 另要「管理员权限配置 → AI 应用权限 → 自定义页面」（CompanyClient::canUseCustomPage，超管天然有）。
 * 结果只记很短的时间（page.access_cache_seconds）：权限收回最多晚这么久生效；记的键里带企业号，不会串到别的企业。
 */
class AccessGate
{
    public function __construct(
        private readonly CompanyClient $company,
        private readonly CompanyContext $context,
    ) {}

    public function canOpen(int $userId, int $systemId, int $columnId): bool
    {
        return $this->remember("open:{$userId}:{$systemId}:{$columnId}", fn (): bool => $this->company->canOpen($userId, $systemId, $columnId));
    }

    public function canDesign(int $userId, bool $isAdmin, int $systemId, int $columnId): bool
    {
        // R1：还要有「AI 应用权限 → 自定义页面」（超管天然有）；页面助手 AI、模板、发布都走这道门
        if (! $isAdmin || ! $this->company->canUseCustomPage($userId)) {
            return false;
        }

        return $this->remember("design:{$userId}:{$systemId}:{$columnId}", fn (): bool => $this->company->canDesign($userId, $systemId, $columnId) && $this->company->canMaintain($userId));
    }

    private function remember(string $key, callable $ask): bool
    {
        $ttl = (int) config('page.access_cache_seconds');
        if ($ttl <= 0) {
            return (bool) $ask();
        }
        $key = 'page:gate:'.$this->context->id().':'.$key;
        $cached = Cache::get($key);
        if ($cached === 'y' || $cached === 'n') {
            return $cached === 'y';
        }
        $answer = (bool) $ask();
        Cache::put($key, $answer ? 'y' : 'n', $ttl);

        return $answer;
    }
}
