<?php

namespace App\Modules\Referral\Codes;

use App\Modules\Core\Services\PartnerFiles;
use Illuminate\Support\Facades\Cache;

/**
 * 落地页（匿名）上的服务商 Logo：只给「已审核通过的主页版本」里的 Logo（D6），且文件确实属于该服务商企业；只回图片。
 * 复用 A 的 oss 读取（PartnerFiles::content / owner 是 protected，这里继承来用，不改 A 的代码），结果缓存 10 分钟。
 */
class ReferralLogo extends PartnerFiles
{
    /** @return array{0:string, 1:string}|null [bytes, mime] */
    public function forSubject(int $subjectId): ?array
    {
        $p = SubjectGate::profile($subjectId);
        $fid = (int) ($p['logo_file_id'] ?? 0);
        if ($fid <= 0) {
            return null;
        }
        $hit = Cache::remember('pr:logo:'.$subjectId.':'.$fid, 600, function () use ($fid, $p) {
            try {
                $owner = $this->owner($fid);
                if ($owner === null || ($p['company_id'] !== null && $owner !== $p['company_id'])) {
                    return false;
                }
                [$bytes, $mime] = $this->content($fid, $owner);
                if (! preg_match('#^image/(png|jpe?g|gif|webp)$#i', $mime)) {
                    return false;
                }

                return ['b' => base64_encode($bytes), 'm' => $mime];
            } catch (\Throwable) {
                return false;
            }
        });

        return is_array($hit) ? [base64_decode($hit['b']), $hit['m']] : null;
    }
}
