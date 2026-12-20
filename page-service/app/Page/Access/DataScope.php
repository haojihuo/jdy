<?php

namespace App\Page\Access;

use App\Page\Platform\CompanyClient;
use App\Page\Platform\FormsClient;
use App\Page\Platform\PlatformUnavailable;
use App\Page\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Cache;

/**
 * 页面取数时「这个人能看到什么」（XJ，S08 的规则用到自定义页面上）。
 *
 * 一条一条的记录：永远只给这个人在来源表单里看得到的记录和字段，和他在表单的数据列表里看到的一样。
 * 总条数（total）按谁的范围算，存在数据清单的 data_scope：
 *   viewer = 按查看人（新页面缺省）；all = 按全部数据。
 *   没有这个键的是改造前就有的页面，按 all：总条数和以前一样。
 */
final class DataScope
{
    public const VIEWER = 'viewer';

    public const ALL = 'all';

    public function __construct(
        private readonly CompanyClient $company,
        private readonly FormsClient $forms,
        private readonly CompanyContext $context,
    ) {}

    /** @param  array<string, mixed>|null  $resolved */
    public static function of(?array $resolved): string
    {
        return ($resolved['data_scope'] ?? self::ALL) === self::ALL ? self::ALL : self::VIEWER;
    }

    /**
     * 存新版本时清单里的 data_scope：
     *   写了就用写的；没写的跟着上一版（上一版也没有设置的老页面，继续没有）；第一版缺省按查看人。
     * $choosable = false（页面助手、平台模板）：清单里写了也不算，只有人在设计器里能改这一项。
     *
     * @param  array<string, mixed>|null  $previous  上一版的清单
     */
    public static function onSave(mixed $manifest, bool $isFirst, ?array $previous, bool $choosable): mixed
    {
        if (! is_array($manifest) || ($manifest !== [] && array_is_list($manifest))) {
            return $manifest;   // 写法不对的交给 ManifestValidator 报
        }
        if (! $choosable) {
            unset($manifest['data_scope']);
        }
        if (array_key_exists('data_scope', $manifest)) {
            return $manifest;
        }
        $inherit = $isFirst ? self::VIEWER : ($previous['data_scope'] ?? null);

        return $inherit === null ? $manifest : ['data_scope' => $inherit] + $manifest;
    }

    /**
     * 这个人对来源表单的数据权限。creators 为 null 表示不限；headers 是查记录时带给表单服务的。
     *
     * @return array{can_read: bool, creators: list<int>|null, headers: array<string, string>}
     */
    public function form(int $userId, int $systemId, int $columnId): array
    {
        $access = $this->company->formAccess($userId, $systemId, $columnId);
        if ($access === null) {
            throw new PlatformUnavailable('现在核对不了数据权限，请稍后再试');
        }
        // 不限的人和改造前同一个请求：不带权限头，表单服务按整个栏目给
        $access['headers'] = $access['creators'] === null ? [] : [
            'X-User-Id' => (string) $userId,
            'X-Form-Access-Enforce' => '1',
            'X-Form-Data-Scope' => $access['data_scope'],
            'X-Form-Created-By-In' => implode(',', $access['creators']),
            'X-Form-Can-Create' => '0',
            'X-Form-Can-Read' => $access['can_read'] ? '1' : '0',
            'X-Form-Can-Mutate' => '0',
            'X-Form-Is-Super-Admin' => '0',
        ];
        unset($access['data_scope']);

        return $access;
    }

    /**
     * 数据流的结果不记录每一行是谁的，只能整张给或整张不给：对它用到的每一张表单都有全部数据权限才给。
     * 完全不来自表单的（外部数据库、导入文件）给。$sources 不是数组说明数据工厂那边还是旧版（发布中间那几分钟），只有超级管理员照常看。
     */
    public function flowIsOpen(int $userId, mixed $sources): bool
    {
        if (! is_array($sources)) {
            if ($this->company->permissionLevel($userId) === 'super_admin') {
                return true;   // 哪张表单都能看，不用核对
            }
            throw new PlatformUnavailable('数据流的权限信息还在更新，请过几分钟再试', 'updating');
        }
        foreach ($sources as $source) {
            [$sys, $col] = [(int) ($source['system_id'] ?? 0), (int) ($source['column_id'] ?? 0)];
            if ($sys <= 0 || $col <= 0) {
                // 登记信息不全，认不出是哪张表单：只有超级管理员能看
                if ($this->company->permissionLevel($userId) === 'super_admin') {
                    continue;
                }

                return false;
            }
            $access = $this->form($userId, $sys, $col);
            if (! $access['can_read'] || $access['creators'] !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * 来源表单里这个人看不到的字段（设计器里设成隐藏、员工页面上也用不着的），和员工读表单定义时去掉的是同一批。
     * 能设计这个系统的管理员不受限。
     *
     * @return array<string, true>  字段存储标识
     */
    public function hiddenFields(int $userId, int $systemId, int $columnId, int $definitionId): array
    {
        $schema = $this->forms->fieldSchema($systemId, $definitionId);
        if ($schema === null) {
            throw new PlatformUnavailable('现在核对不了字段权限，请稍后再试');
        }
        $ids = static fn (array $list): array => array_map('strval', array_filter(array_column($list, 'id'), static fn ($id): bool => is_string($id) || is_int($id)));
        $gone = array_flip(array_diff($ids($schema), $ids(RuntimeDefinitionFields::forEmployee($schema))));
        if ($gone === []) {
            return [];
        }
        $admin = in_array($this->company->permissionLevel($userId), ['super_admin', 'admin'], true);
        $key = 'page:designable:'.$this->context->id().":{$userId}:{$systemId}:{$columnId}";
        if ($admin && Cache::remember($key, (int) config('page.access_cache_seconds'), fn (): string => $this->company->canDesign($userId, $systemId, $columnId) ? 'y' : 'n') === 'y') {
            return [];
        }
        $out = [];
        foreach ($schema as $f) {
            if (isset($f['id'], $gone[(string) $f['id']])) {
                $out[trim((string) ($f['code'] ?? '')) !== '' ? trim((string) $f['code']) : (string) $f['id']] = true;
            }
        }

        return $out;
    }
}
