<?php

namespace App\Modules\Score\Support;

use App\Support\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** E 包小工具：JSON、时间、编号、平台企业 */
final class S
{
    public static function json(mixed $v): ?string
    {
        return $v === null ? null : json_encode($v, JSON_UNESCAPED_UNICODE);
    }

    /** @return array<mixed> */
    public static function arr(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        $v = json_decode($raw, true);

        return is_array($v) ? $v : [];
    }

    public static function now(): CarbonImmutable
    {
        return Clock::now();
    }

    public static function parse(mixed $v): ?CarbonImmutable
    {
        if ($v === null || $v === '') {
            return null;
        }

        return CarbonImmutable::parse((string) $v)->setTimezone(Clock::TZ);
    }

    public static function iso(mixed $v): ?string
    {
        return ($p = self::parse($v)) ? $p->toIso8601String() : null;
    }

    /** 业务单号：前缀 + 年月日 + 6 位随机 */
    public static function no(string $prefix): string
    {
        return $prefix.self::now()->format('ymd').strtoupper(Str::random(6));
    }

    /** @return list<int> 平台企业（平台待办发到这里） */
    public static function platformCompanies(): array
    {
        $ids = (array) config('partner.platform_company_ids', [1]);

        return $ids === [] ? [1] : array_values(array_map('intval', $ids));
    }

    public static function companyName(?int $companyId): string
    {
        if (! $companyId) {
            return '';
        }
        $name = DB::table('pt_subjects')->where('company_id', $companyId)->value('display_name');
        if ($name) {
            return (string) $name;
        }
        try {
            $c = app(\App\Modules\Core\Services\CompanyDirectory::class)->company($companyId);
            if (is_array($c) && ! empty($c['name'])) {
                return (string) $c['name'];
            }
        } catch (\Throwable) {
            // 只读库没配：只显示编号
        }

        return '企业 #'.$companyId;
    }

    public static function subjectName(int $subjectId): string
    {
        return (string) (DB::table('pt_subjects')->where('id', $subjectId)->value('display_name') ?: '伙伴 #'.$subjectId);
    }

    /** 工作日加法（周一到周五；节假日一期不处理，平台可人工延期） */
    public static function addWorkdays(CarbonImmutable $from, int $days): CarbonImmutable
    {
        $d = $from;
        $left = $days;
        while ($left > 0) {
            $d = $d->addDay();
            if (! $d->isWeekend()) {
                $left--;
            }
        }

        return $d;
    }

    public static function workdaysBetween(CarbonImmutable $from, CarbonImmutable $to): int
    {
        $n = 0;
        for ($d = $from->startOfDay(); $d < $to; $d = $d->addDay()) {
            if (! $d->isWeekend()) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * 证据附件登记进 A 的 pt_files（总控要求：上线时 PARTNER_FILES_ADMIN_ANY=false，平台管理员只能读登记过的文件）。
     * 只登记纯数字项（oss 文件 id）；链接等文本原样保存不登记。$shared 非空 = 对方企业也可看（投诉证据给被投诉方、申辩证据给投诉方）。
     * 登记失败不挡业务（文件仍在单据里，最坏只是对方 / 平台读不到），只记日志。
     */
    public static function registerFiles(array $items, ?int $owner, string $refType, string $refId, ?int $shared = null, ?int $sid = null, ?int $uid = null): void
    {
        if (! $owner || ! class_exists(\App\Modules\Core\Services\PartnerFiles::class)) {
            return;
        }
        foreach ($items as $it) {
            $it = trim((string) $it);
            if ($it === '' || ! ctype_digit($it)) {
                continue;
            }
            try {
                app(\App\Modules\Core\Services\PartnerFiles::class)->register((int) $it, $owner, $shared ? 'SHARED' : 'PRIVATE', $refType, $refId, $shared ?: null, $sid, $uid);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** 主体的企业 id（自然人伙伴可能没有） */
    public static function subjectCompany(int $sid): ?int
    {
        $c = DB::table('pt_subjects')->where('id', $sid)->value('company_id');

        return $c ? (int) $c : null;
    }

    /** 当前请求的企业（平台端操作人所在企业），没有则取第一个平台企业 */
    public static function requestCompany(): ?int
    {
        $c = request()?->attributes->get('company_id');
        if ($c) {
            return (int) $c;
        }
        $p = self::platformCompanies();

        return $p ? (int) $p[0] : null;
    }
}
