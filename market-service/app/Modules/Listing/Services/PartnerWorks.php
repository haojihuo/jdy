<?php

namespace App\Modules\Listing\Services;

use App\Modules\Core\Services\PartnerClient;
use App\Modules\Core\Support\HttpJson;

/**
 * partner P4 作品与同意 / 主营类目白名单的调用封装（路径在 /api/v1/internal/partner/market 下，partner-service MarketListing 模块提供）。
 * PartnerClient 只有 GET / POST，PUT 在这里用 HttpJson 按同样的头发。伙伴主体 id 一律由 market 从可信头推导后传，不收前端值。
 */
final class PartnerWorks
{
    public function __construct(private readonly PartnerClient $partner) {}

    public function list(int $subjectId): array
    {
        return $this->partner->get('/market/works?subject_id='.$subjectId)['items'] ?? [];
    }

    public function show(int $workId, int $subjectId): array
    {
        return $this->partner->get('/market/works/'.$workId.'?subject_id='.$subjectId);
    }

    public function create(int $subjectId, array $in): array
    {
        return $this->partner->post('/market/works', ['subject_id' => $subjectId] + array_intersect_key($in, array_flip(['source_delegation_id', 'title'])));
    }

    public function requestConsent(int $workId, int $subjectId): array
    {
        return $this->partner->post('/market/works/'.$workId.'/consent-requests', ['subject_id' => $subjectId]);
    }

    public function setPackage(int $workId, int $subjectId, string $hash): array
    {
        return $this->put('/market/works/'.$workId.'/package', ['subject_id' => $subjectId, 'package_hash' => $hash]);
    }

    public function verify(int $workId, int $subjectId, string $hash): array
    {
        return $this->partner->get('/market/works/'.$workId.'/verify?subject_id='.$subjectId.'&package_hash='.$hash);
    }

    public function categories(int $subjectId): array
    {
        return $this->partner->get('/market/category-whitelist?subject_id='.$subjectId)['category_ids'] ?? [];
    }

    public function setCategories(int $subjectId, array $ids, int $operatorId): array
    {
        return $this->put('/market/category-whitelist', ['subject_id' => $subjectId, 'category_ids' => array_values(array_map('intval', $ids)), 'operator_id' => $operatorId])['category_ids'] ?? [];
    }

    private function put(string $path, array $body): array
    {
        return HttpJson::send('partner', 'PUT', config('market.partner.url').'/api/v1/internal/partner'.$path, [
            'X-Partner-Internal-Token' => (string) config('market.partner.token'), 'X-Service-Name' => 'market-service', 'X-Company-Id' => '0', 'X-User-Id' => '0',
        ], $body, (int) config('market.partner.timeout', 5));
    }
}
