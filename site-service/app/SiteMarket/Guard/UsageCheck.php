<?php

namespace App\SiteMarket\Guard;

use App\SiteMarket\Catalog\Ownership;
use App\SiteMarket\Market\LicenseBook;
use App\SiteMarket\Support\SiteCore;

/**
 * 一份站点配置里用到的「要授权」的主题 / 区块，逐个查本企业授权（J4）。编辑器提示与发布闸门共用。
 */
class UsageCheck
{
    public function __construct(private LicenseBook $licenses, private Ownership $ownership) {}

    /**
     * @return list<array{kind: string, key: string, title: string, state: string, expires_at: ?string, product_code: ?string, pages: list<string>, message: string}>
     */
    public function problems(int $companyId, array $config, bool $fresh = false): array
    {
        $out = [];
        $theme = is_string($config['theme'] ?? null) ? $config['theme'] : '';
        if ($theme !== '' && $this->ownership->requiresLicense('theme', $theme)) {
            $c = $this->licenses->check($companyId, 'theme', $theme, $fresh);
            if (! $c['ok']) {
                $title = $this->title('theme', $theme);
                $out[] = $this->row('theme', $theme, $title, $c, [], "主题「{$title}」".self::stateText($c['state']).'，请续费或更换主题后再发布');
            }
        }
        $pages = SiteCore::sectionPages($config);
        foreach (SiteCore::usedSectionTypes($config) as $type) {
            if (! $this->ownership->requiresLicense('section', $type)) {
                continue;
            }
            $c = $this->licenses->check($companyId, 'section', $type, $fresh);
            if (! $c['ok']) {
                $title = $this->title('section', $type);
                $where = $pages[$type] ?? [];
                $out[] = $this->row('section', $type, $title, $c, $where,
                    "区块「{$title}」".self::stateText($c['state']).($where !== [] ? '（用在：'.implode('、', array_slice($where, 0, 5)).'）' : '').'，请续费或删除该区块后再发布');
            }
        }

        return $out;
    }

    public static function stateText(string $state): string
    {
        return match ($state) {
            'EXPIRED' => '授权已过期',
            'REVOKED' => '授权已撤销',
            'SUSPENDED' => '授权已暂停',
            default => '未购买或未领取',
        };
    }

    private function title(string $kind, string $key): string
    {
        if ($kind === 'theme') {
            return (string) ($this->ownership->themes()[$key]['name'] ?? $key);
        }

        return (string) ($this->ownership->sections()[$key]['title'] ?? $key);
    }

    private function row(string $kind, string $key, string $title, array $c, array $pages, string $message): array
    {
        return [
            'kind' => $kind, 'key' => $key, 'title' => $title, 'state' => $c['state'], 'expires_at' => $c['expires_at'],
            'product_code' => $c['product_code'], 'pages' => array_values($pages), 'message' => $message,
        ];
    }
}
