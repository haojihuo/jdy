<?php

namespace App\SiteDelegate\Services;

use Illuminate\Support\Facades\DB;

/**
 * 代建不能新接「数据来源」（安全重点：防止借官网读客户的任意表单数据）。
 *
 * site-service 读区块数据来源（H8）用的是站点 owner 的身份，能读到这家企业的**任何**表单；如果服务商能随手把区块的 source
 * 指到工资表、客户表，再点预览，就等于拿到了客户数据。所以代建身份的写请求（保存配置、加 / 改区块、改站点设置、预览未保存的草稿、
 * 开通时带配置……）里出现的每一个 {system_id, column_id}，都必须是这个站点**当前草稿里已经有的**（客户自己在「内容」里选过的），
 * 留言表单 lead_form 同理（防止把留言改写进别的表单）。新来源 → 403 SITE_DELEGATE_SOURCE_FORBIDDEN。
 * 「试读数据来源」接口（POST sources/preview）对代建直接关闭（PathPolicy）。
 * 不按请求体结构写死：递归扫整个请求体里同时带 system_id 与 column_id 的对象，S1 / S3 以后改请求形状也拦得住。
 */
final class SourceLock
{
    /** @return list<string> 请求里出现、但站点草稿里没有的 "system:column" */
    public static function violations(array $body, int $companyId): array
    {
        $want = [];
        self::collect($body, $want, 0);
        if ($want === []) {
            return [];
        }
        $have = self::existing($companyId);

        return array_values(array_diff(array_keys($want), $have));
    }

    /** @return list<string> */
    public static function existing(int $companyId): array
    {
        $site = DB::table('sites')->where('company_id', $companyId)->first(['id', 'settings']);
        if ($site === null) {
            return [];
        }
        $out = [];
        $settings = json_decode((string) $site->settings, true);
        if (is_array($settings)) {
            self::collect($settings, $out, 0);
        }
        foreach (DB::table('site_pages')->where('site_id', $site->id)->pluck('sections') as $json) {
            $sections = json_decode((string) $json, true);
            if (is_array($sections)) {
                self::collect($sections, $out, 0);
            }
        }

        return array_keys($out);
    }

    /** @param  array<string, true>  $out */
    private static function collect(mixed $v, array &$out, int $depth): void
    {
        if (! is_array($v)) {
            return;
        }
        if ($depth > 16) {
            $out['deep:deep'] = true; // 套得异常深的请求体按「有新来源」处理（fail-closed）

            return;
        }
        if (array_key_exists('system_id', $v) || array_key_exists('column_id', $v)) {
            $out[self::key($v['system_id'] ?? null).':'.self::key($v['column_id'] ?? null)] = true;
        }
        foreach ($v as $child) {
            if (is_array($child)) {
                self::collect($child, $out, $depth + 1);
            }
        }
    }

    private static function key(mixed $v): string
    {
        return is_scalar($v) && preg_match('/^\d{1,18}$/', trim((string) $v)) === 1 ? (string) (int) $v : 'x';
    }
}
