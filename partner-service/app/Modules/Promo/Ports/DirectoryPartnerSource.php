<?php

namespace App\Modules\Promo\Ports;

use App\Support\PartnerException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * PartnerSource 的生产实现：只读 Core 的 pt_subjects / pt_memberships 与 Coop 的 pd_profiles / pd_profile_versions；
 * Logo 文件经 oss-service 内部读取（与 Core PartnerFiles 同一个接口与口令）。
 */
class DirectoryPartnerSource implements PartnerSource
{
    /** 契约 D2：有效会员 */
    public const WORKING = ['ACTIVE', 'GRACE'];

    /** 被平台冻结的身份不能对外推广 */
    public const BLOCK_FLAGS = ['PLATFORM_FROZEN'];

    public function subjectForCompany(int $companyId): ?array
    {
        $row = $companyId > 0 ? DB::table('pt_subjects')->where('company_id', $companyId)->first() : null;

        return $row ? $this->shape($row) : null;
    }

    public function subject(int $subjectId): ?array
    {
        $row = DB::table('pt_subjects')->where('id', $subjectId)->first();

        return $row ? $this->shape($row) : null;
    }

    public function workingRoles(int $subjectId): array
    {
        $status = DB::table('pt_subjects')->where('id', $subjectId)->value('status');
        if ($status === null || $status === 'BLACKLISTED') {
            return [];
        }
        $out = [];
        foreach (DB::table('pt_memberships')->where('subject_id', $subjectId)->whereIn('status', self::WORKING)->get(['role_type_code', 'hold_flags']) as $m) {
            $flags = json_decode((string) $m->hold_flags, true) ?: [];
            if (array_intersect(self::BLOCK_FLAGS, (array) $flags) !== []) {
                continue;
            }
            $out[] = (string) $m->role_type_code;
        }

        return array_values(array_unique($out));
    }

    public function workingSubjectIds(): array
    {
        return DB::table('pt_memberships as m')->join('pt_subjects as s', 's.id', '=', 'm.subject_id')
            ->whereIn('m.status', self::WORKING)->where('s.status', '!=', 'BLACKLISTED')
            ->distinct()->orderBy('m.subject_id')->pluck('m.subject_id')->map(fn ($v) => (int) $v)->all();
    }

    public function approvedProfile(int $subjectId): ?array
    {
        $live = DB::table('pd_profiles')->where('subject_id', $subjectId)->value('live_version_id');
        if (! $live) {
            return null;
        }
        $v = DB::table('pd_profile_versions')->where('id', $live)->where('status', 'approved')->first();
        if (! $v) {
            return null;
        }

        return [
            'version_id' => (int) $v->id,
            'brand_name' => $v->brand_name !== null ? (string) $v->brand_name : null,
            'logo_file_id' => $v->logo_file_id !== null && $v->logo_file_id !== '' ? (string) $v->logo_file_id : null,
            'slogan' => $v->slogan !== null ? (string) $v->slogan : null,
        ];
    }

    public function fileBytes(int $subjectId, string $fileId): array
    {
        if (! ctype_digit($fileId) || (int) $fileId <= 0) {
            throw new PartnerException('PROMO_LOGO_UNREADABLE', 'Logo 文件编号不对', 422);
        }
        $companyId = (int) (DB::table('pt_subjects')->where('id', $subjectId)->value('company_id') ?? 0);
        try {
            $res = Http::timeout((int) config('partner.oss.timeout', 10))->acceptJson()->withHeaders([
                'X-Internal-Service-Token' => (string) config('partner.oss.internal_service_token'),
                'X-Company-Id' => (string) $companyId,
                'X-Service-Name' => 'partner-service',
            ])->get(config('partner.oss.url').'/api/v1/oss/files/'.$fileId.'/content');
        } catch (ConnectionException $e) {
            Log::warning('promo.oss_unreachable', ['file_id' => $fileId, 'error' => $e->getMessage()]);
            throw PartnerException::upstream('oss-service');
        }
        if (! $res->successful()) {
            throw new PartnerException('PROMO_LOGO_UNREADABLE', 'Logo 文件读取失败', 502, ['status' => $res->status()]);
        }
        $bytes = base64_decode((string) $res->json('content_base64'), true);
        if ($bytes === false || $bytes === '') {
            throw new PartnerException('PROMO_LOGO_UNREADABLE', 'Logo 文件读取失败', 502);
        }

        return [$bytes, (string) ($res->json('mime_type') ?: 'application/octet-stream')];
    }

    private function shape(object $row): array
    {
        return ['id' => (int) $row->id, 'company_id' => $row->company_id !== null ? (int) $row->company_id : null,
            'name' => (string) $row->display_name, 'status' => (string) $row->status];
    }
}
