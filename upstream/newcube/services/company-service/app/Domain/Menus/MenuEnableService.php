<?php

namespace App\Domain\Menus;

use App\Models\Company;
use App\Models\Tenant\CompanyMenuEnable;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\Log;

/**
 * 租户 company_menu_enable：开户灌入、补齐缺失行、查询启用映射。
 */
class MenuEnableService
{
    public function __construct(
        private readonly TenantConnectionManager $tenantConnections,
        private readonly PlatformMenuTemplateClient $platformMenus
    ) {}

    public function seedIfNeeded(Company $company): void
    {
        $companyId = (int) $company->id;
        if ($companyId <= 0) {
            return;
        }

        $templates = $this->platformMenus->listActiveTemplates();
        if ($templates === []) {
            Log::warning('menu_enable.seed_skipped_empty_templates', [
                'company_id' => $companyId,
            ]);

            return;
        }

        $this->syncMissing($companyId, $templates);
    }

    /**
     * 只 INSERT 缺失 route_key，不 UPDATE 已有 is_enabled。
     *
     * @param  list<array{route_key: string, audience: string, status?: int}>  $templates
     * @return int 新插入行数
     */
    public function syncMissing(int $companyId, array $templates, int $defaultEnabled = 1): int
    {
        if ($companyId <= 0 || $templates === []) {
            return 0;
        }

        $this->tenantConnections->configureMysql($companyId);

        $existing = CompanyMenuEnable::query()
            ->where('company_id', $companyId)
            ->pluck('route_key')
            ->all();
        $existingSet = array_fill_keys($existing, true);

        $now = now();
        $inserted = 0;

        foreach ($templates as $tpl) {
            $routeKey = (string) ($tpl['route_key'] ?? '');
            if ($routeKey === '' || isset($existingSet[$routeKey])) {
                continue;
            }
            if ((int) ($tpl['status'] ?? 1) !== 1) {
                continue;
            }

            $audience = (string) ($tpl['audience'] ?? 'all');
            $enabled = $audience === 'platform_operator' ? 0 : $defaultEnabled;

            CompanyMenuEnable::query()->create([
                'company_id' => $companyId,
                'route_key' => $routeKey,
                'is_enabled' => $enabled,
                'updated_at' => $now,
            ]);
            $inserted++;
        }

        if ($inserted > 0) {
            Log::info('menu_enable.synced', [
                'company_id' => $companyId,
                'inserted' => $inserted,
            ]);
        }

        return $inserted;
    }

    /**
     * @return array<string, bool> route_key => is_enabled
     */
    public function enableMap(int $companyId, bool $seedIfEmpty = true): array
    {
        if ($companyId <= 0) {
            return [];
        }

        $this->tenantConnections->configureMysql($companyId);

        $rows = CompanyMenuEnable::query()
            ->where('company_id', $companyId)
            ->get(['route_key', 'is_enabled']);

        if ($rows->isEmpty() && $seedIfEmpty) {
            $company = Company::query()->find($companyId);
            if ($company !== null) {
                $this->seedIfNeeded($company);
                $rows = CompanyMenuEnable::query()
                    ->where('company_id', $companyId)
                    ->get(['route_key', 'is_enabled']);
            }
        }

        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row->route_key] = (int) $row->is_enabled === 1;
        }

        return $map;
    }

    /**
     * @return list<array{route_key: string, is_enabled: int}>
     */
    public function listItems(int $companyId, bool $seedIfEmpty = true): array
    {
        $map = $this->enableMap($companyId, $seedIfEmpty);
        $items = [];
        foreach ($map as $routeKey => $enabled) {
            $items[] = [
                'route_key' => $routeKey,
                'is_enabled' => $enabled ? 1 : 0,
            ];
        }

        return $items;
    }
}
