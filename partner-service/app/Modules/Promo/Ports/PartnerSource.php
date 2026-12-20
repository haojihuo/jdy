<?php

namespace App\Modules\Promo\Ports;

/**
 * PV 读服务商资料的唯一入口（测试用假实现替换）。只读，不改 Core / Coop 的表。
 * 视频变量只取「已审核」的品牌名、Logo、slogan（契约 D6），其余来自 pv_partner_settings。
 */
interface PartnerSource
{
    /** 当前企业的服务商主体：{id, company_id, name}；不是服务商返回 null */
    public function subjectForCompany(int $companyId): ?array;

    /** {id, company_id, name, status}；不存在返回 null */
    public function subject(int $subjectId): ?array;

    /**
     * 有效会员身份（ACTIVE / GRACE，且主体没被拉黑）的角色类型编码；空数组 = 不能生成（契约 D2）。
     *
     * @return list<string>
     */
    public function workingRoles(int $subjectId): array;

    /** @return list<int> 全部有效会员主体（夜间批量预生成用） */
    public function workingSubjectIds(): array;

    /** 最新已审核的主页版本：{version_id, brand_name, logo_file_id, slogan}；没有返回 null */
    public function approvedProfile(int $subjectId): ?array;

    /** 读 Logo 文件内容：[bytes, mime]。读不到抛 PartnerException */
    public function fileBytes(int $subjectId, string $fileId): array;
}
