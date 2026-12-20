<?php

namespace App\Modules\Coop\Support;

use App\Modules\Coop\Ports\PartnerPort;

/**
 * 向 A 的文件代理登记可见范围（A 的 PartnerFiles：文件按 oss 的 enterprise_id 定归属，归属企业总能看自己的文件；
 * 别的企业要看，必须有 PROFILE（主页公开，带水印）或 SHARED（共享给指定企业，带水印）登记）。
 *
 * 为什么由后端登记而不是前端上传后自己登记：A 的 POST /files 不允许前端登记 SHARED，且主页文件要等审核通过才公开。
 * 登记时 owner 用业务上的上传方企业；如果有人填了别人的文件 id，A 判定时按 oss 真实归属匹配，登记不会生效，不会越权。
 * A 未交付（类不存在）或登记失败时只记日志，不影响业务（文件暂时只有上传方能看）。
 */
final class CoopFiles
{
    private const CLS = 'App\\Modules\\Core\\Services\\PartnerFiles';

    /** 共享给对方企业（需求附件、补充材料、方案附件、合同、对话文件） */
    public static function share(array $fileIds, int $ownerCompanyId, int $sharedCompanyId, string $refType, int|string $refId, ?int $subjectId = null, ?int $by = null): void
    {
        if ($sharedCompanyId <= 0 || $ownerCompanyId <= 0) {
            return;
        }
        self::each($fileIds, fn ($svc, int $fid) => $svc->register($fid, $ownerCompanyId, 'SHARED', $refType, (string) $refId, $sharedCompanyId, $subjectId, $by));
    }

    /** 主页审核通过：logo、资质、案例图片设为 PROFILE（名录可见，带水印） */
    public static function publish(array $fileIds, int $ownerCompanyId, int $subjectId, string $refType, int|string $refId): void
    {
        if ($ownerCompanyId <= 0) {
            return;
        }
        self::each($fileIds, fn ($svc, int $fid) => $svc->register($fid, $ownerCompanyId, 'PROFILE', $refType, (string) $refId, null, $subjectId, null));
    }

    /** 伙伴主体所属企业 id（自然人主体没有企业，返回 0） */
    public static function partnerCompany(int $subjectId): int
    {
        return (int) (app(PartnerPort::class)->subject($subjectId)['company_id'] ?? 0);
    }

    private static function each(array $fileIds, callable $fn): void
    {
        if (! class_exists(self::CLS) || ! method_exists(self::CLS, 'register')) {
            return;
        }
        try {
            $svc = app(self::CLS);
        } catch (\Throwable $e) {
            report($e);

            return;
        }
        foreach (array_unique(array_map('strval', $fileIds)) as $id) {
            // A 的代理只认整数 oss 文件 id；别的格式（老数据 / 外链）跳过
            if (! ctype_digit($id) || (int) $id <= 0) {
                continue;
            }
            try {
                $fn($svc, (int) $id);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
