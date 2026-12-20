<?php

namespace App\Modules\Promo\Ports;

/**
 * PV 用到的 PR 包接口（契约 product/19 §2「PR 提供给 PV」），签名与
 *   App\Modules\Referral\Contracts\ReferralLinks::url / activeCode
 *   App\Modules\Referral\Contracts\ReferralStats::funnel
 * 一致。PV 不往 Referral 目录里写文件（那是 PR 的白名单），所以在本模块镜像一份端口：
 * 默认实现 ReferralBridge 在 PR 交付后自动转调 PR 的契约类；PR 没交付时走「未就绪」的假实现（url 返回 null、漏斗全 0）。
 */
interface ReferralPort
{
    /** PR 的接口是否已接上（没接上时页面显示「邀请码即将开放」） */
    public function ready(): bool;

    public function activeCode(int $subjectId): ?string;

    /** 完整推广短链 https://<REFERRAL_PUBLIC_BASE>/r/<码>[?s=<s>]；没有可用码返回 null */
    public function url(int $subjectId, ?string $s = null): ?string;

    /** @return array{clicks:int, tickets:int, registered:int, companies:int, bound:int, effective:int} */
    public function funnel(int $subjectId, string $from, string $to, ?string $s = null): array;
}
