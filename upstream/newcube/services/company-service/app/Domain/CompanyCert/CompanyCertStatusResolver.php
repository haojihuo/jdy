<?php

namespace App\Domain\CompanyCert;

use App\Models\CompanyCertApplication;
use App\Models\CompanyCertProfile;

/**
 * 企业认证展示状态（certification_status）与申请单状态（application_status）分离。
 */
class CompanyCertStatusResolver
{
    public const CERT_UNCERTIFIED = '未认证';

    public const CERT_PENDING = '待审核';

    public const CERT_CHANGE_PENDING = '变更待审核';

    public const CERT_CERTIFIED = '已认证';

    public const CERT_REJECTED = '已驳回';

    public function resolve(
        ?CompanyCertProfile $profile,
        ?CompanyCertApplication $latestApplication
    ): string {
        if ($latestApplication !== null) {
            if ($latestApplication->status === CompanyCertApplication::STATUS_PENDING) {
                return self::CERT_PENDING;
            }

            if ($latestApplication->status === CompanyCertApplication::STATUS_CHANGE_PENDING) {
                return self::CERT_CHANGE_PENDING;
            }
        }

        if ($profile !== null) {
            return self::CERT_CERTIFIED;
        }

        if (
            $latestApplication !== null
            && $latestApplication->status === CompanyCertApplication::STATUS_REJECTED
        ) {
            return self::CERT_REJECTED;
        }

        return self::CERT_UNCERTIFIED;
    }

    public function toApplicationStatusLabel(string $status): string
    {
        return match ($status) {
            CompanyCertApplication::STATUS_PENDING => self::CERT_PENDING,
            CompanyCertApplication::STATUS_CHANGE_PENDING => self::CERT_CHANGE_PENDING,
            CompanyCertApplication::STATUS_APPROVED => '已通过',
            CompanyCertApplication::STATUS_REJECTED => self::CERT_REJECTED,
            default => $status,
        };
    }

    public function toActionLabel(string $action): string
    {
        return match ($action) {
            CompanyCertApplication::ACTION_FIRST_CERT => '首次认证',
            CompanyCertApplication::ACTION_UPDATE_INFO => '更新企业信息',
            default => $action,
        };
    }

    public function toSourceLabel(string $source): string
    {
        return match ($source) {
            CompanyCertApplication::SOURCE_RECOGNIZED => '营业执照识别',
            CompanyCertApplication::SOURCE_MANUAL => '手动填写',
            default => $source,
        };
    }
}
