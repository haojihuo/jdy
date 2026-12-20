<?php

namespace App\Support\Jdy2;

use App\Models\User;

/**
 * jdy2 overlay 新增文件（FD8 修复 F2 / E01 P2-2）：建企业时「联系人」的缺省值 = 创建人的姓名。
 *
 * company-service 给创建人建成员行时，显示名取企业的 contact，没有就写死「企业管理员」，
 * 于是创建人在顶栏、首页问候、成员列表里都叫「企业管理员」。前端建企业表单不填联系人，所以几乎所有企业都是这样。
 * 由 patches.d/99m-f2-account.mjs 把 CreateEnterpriseService 里 contact 那一项换成 contact()：
 * 填了联系人就用填的；没填就用创建人账号的姓名（像手机号 / 自动生成的串不用，仍回落到上游的「企业管理员」）。
 * 已建好的企业不改；本人可以在个人中心改自己的姓名（company-service PATCH /org/me/display-name）。
 */
final class CreatorName
{
    public static function contact(mixed $given, User $user): ?string
    {
        $given = is_string($given) ? trim($given) : '';
        if ($given !== '') {
            return $given;
        }
        $name = trim((string) ($user->name ?? ''));
        if ($name === '' || mb_strlen($name) > 32 || preg_match('/\d{7,}/', $name) === 1 || preg_match('/[\x00-\x1F\x7F<>]/u', $name) === 1) {
            return null;
        }

        return $name;
    }
}
