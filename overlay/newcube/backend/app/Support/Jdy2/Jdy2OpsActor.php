<?php

namespace App\Support\Jdy2;

use Illuminate\Http\Request;

/**
 * 平台后台 Y5：当前操作的平台员工（overlay 新增文件；契约 product/24 F1 / F2；Y1 发布稿 §4.1 / §6）。
 *
 * 员工 id 来源（第一个有效的）：
 *   1. Y1 ops.perm 放行后写的请求属性 jdy2_ops_staff['staff_id']（off 模式没有）；
 *   2. 兼容旧桩属性 ops_staff_id；
 *   3. Y1 的 App\Support\Jdy2\OpsStaff（读 ops-service 写的 staff-map.json）按登录用户换算；
 *   4. 都没有 → 退回登录用户 id（ops_staff 与平台企业用户 1:1 关联，结论一致）。
 * 单子里两种 id 都记（requested_by = 员工，requested_user = 用户）；「是不是同一人」用 same()。
 */
final class Jdy2OpsActor
{
    public const STAFF_CLASS = 'App\\Support\\Jdy2\\OpsStaff';

    /** @return array{staff_id: int, user_id: int, name: string} */
    public static function of(Request $request): array
    {
        $uid = GatewayIdentity::userId($request);
        $staffId = 0;
        $ops = $request->attributes->get('jdy2_ops_staff');
        if (is_array($ops)) {
            $staffId = self::int($ops['staff_id'] ?? null);
        }
        if ($staffId <= 0) {
            $staffId = self::int($request->attributes->get('ops_staff_id'));
        }
        if ($staffId <= 0 && $uid > 0 && class_exists(self::STAFF_CLASS) && is_callable([self::STAFF_CLASS, 'staffOf'])) {
            try {
                $staffId = self::int(call_user_func([self::STAFF_CLASS, 'staffOf'], $uid));
            } catch (\Throwable) {
                $staffId = 0;
            }
        }
        $name = $request->attributes->get('ops_staff_name');
        if (! is_string($name) || $name === '') {
            $me = $request->attributes->get('jdy2_me');
            $name = is_array($me) ? (string) ($me['nickname'] ?? $me['name'] ?? $me['username'] ?? '') : '';
        }
        $name = trim(preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? '');

        return [
            'staff_id' => $staffId > 0 ? $staffId : $uid,
            'user_id' => $uid,
            'name' => mb_substr($name !== '' ? $name : ('用户 '.$uid), 0, 64),
        ];
    }

    /**
     * 单子上记的 (员工 id, 用户 id) 与当前操作人是不是同一人：员工 id 相同、或用户 id 相同、
     * 或 Y1 的 OpsStaff::sameStaff(用户 A, 用户 B) 认为是同一员工（换过关联账号）。0 与任何人都不算同一人。
     *
     * @param  array{staff_id: int, user_id: int}  $actor
     */
    public static function same(int $staffId, int $userId, array $actor): bool
    {
        if ($staffId > 0 && $staffId === $actor['staff_id']) {
            return true;
        }
        if ($userId > 0 && $userId === $actor['user_id']) {
            return true;
        }
        if ($userId > 0 && $actor['user_id'] > 0 && class_exists(self::STAFF_CLASS) && is_callable([self::STAFF_CLASS, 'sameStaff'])) {
            try {
                return call_user_func([self::STAFF_CLASS, 'sameStaff'], $userId, $actor['user_id']) === true;
            } catch (\Throwable) {
                return false;
            }
        }

        return false;
    }

    private static function int(mixed $v): int
    {
        return is_int($v) || (is_string($v) && ctype_digit($v) && strlen($v) <= 18) ? (int) $v : 0;
    }
}
