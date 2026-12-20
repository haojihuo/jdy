<?php

namespace App\Modules\Core\Services;

use App\Modules\Score\Services\Complaints;
use App\Support\PartnerException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * 文件代理（12 §2：绕开 oss 按 id 跨企业读文件的老问题）。浏览器只经 GET /api/v1/partner/files/{ossFileId} 读伙伴体系里的文件。
 *
 * 能不能看：
 *   - 文件属于请求企业（oss 的 enterprise_id = X-Company-Id）→ 可以，默认不加水印；
 *   - 审核人（平台企业里 B 审核岗的成员，或平台管理员）：文件属于其**经手审核任务**的申请实例（实例企业 = 文件归属企业，
 *     且文件出现在该实例的节点提交数据里，或以 ref_type=flow_instance / ref_id=实例号 登记过）→ 可以，加水印，记审计；
 *   - 平台管理员读其他文件（E 的投诉证据等未登记文件）→ 可以，加水印，记审计；PARTNER_FILES_ADMIN_ANY=false 时收紧为只能读 pt_files 登记过的文件；
 *   - 合同模板（B 的 pf_contract_templates.file_id，ACTIVE）：只对「有进行中 / 已通过的申请实例、且流程快照引用了该模板」的企业或申请人开放，强制下载，记审计；
 *   - pt_files 里登记过：scope=PROFILE（伙伴主页公开素材，主体有未终结身份且没被冻结 / 清退）→ 任何登录企业可看，加水印；
 *     scope=SHARED 且 shared_company_id = 请求企业（例如投诉证据给对方看）→ 可以，加水印；投诉附件还要平台已受理、伙伴一方本人能看投诉；
 *   - 其他一律 403 FILE_FORBIDDEN。
 * 其他模块登记文件用 register()（D 的主页、E 的证据、B 的资质上传都应登记）。
 * 水印：图片（png / jpeg / gif / webp）右下角写「jdy2 · 查看企业 · 日期」；其他类型原样返回（PDF 水印后续再做）。
 */
class PartnerFiles
{
    public const SCOPES = ['PRIVATE', 'PROFILE', 'SHARED'];

    /** 登记（幂等） */
    public function register(int $ossFileId, int $ownerCompanyId, string $scope, ?string $refType = null, ?string $refId = null, ?int $sharedCompanyId = null, ?int $subjectId = null, ?int $createdBy = null): void
    {
        if (! in_array($scope, self::SCOPES, true)) {
            throw PartnerException::validation(['scope' => ['只能是 '.implode(' / ', self::SCOPES)]]);
        }
        $exists = DB::table('pt_files')->where('oss_file_id', $ossFileId)->where('scope', $scope)->where('shared_company_id', $sharedCompanyId)
            ->where('ref_type', $refType)->where('ref_id', $refId)->exists();
        if (! $exists) {
            DB::table('pt_files')->insert([
                'oss_file_id' => $ossFileId, 'owner_company_id' => $ownerCompanyId, 'subject_id' => $subjectId, 'scope' => $scope,
                'shared_company_id' => $sharedCompanyId, 'ref_type' => $refType, 'ref_id' => $refId, 'created_by' => $createdBy,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function unregister(int $ossFileId, ?string $refType = null, ?string $refId = null): void
    {
        DB::table('pt_files')->where('oss_file_id', $ossFileId)->when($refType !== null, fn ($q) => $q->where('ref_type', $refType)->where('ref_id', $refId))->delete();
    }

    /** @return array{allowed:bool, watermark:bool, owner_company_id:?int, basis?:string, download?:bool} basis 非空 = 需要记审计 */
    public function decide(int $ossFileId, int $viewerCompanyId, bool $platformAdmin, int $viewerUserId = 0): array
    {
        $owner = $this->owner($ossFileId);
        if ($owner === null) {
            throw new PartnerException('NOT_FOUND', '文件不存在', 404);
        }
        if ($owner === $viewerCompanyId) {
            return ['allowed' => true, 'watermark' => false, 'owner_company_id' => $owner];
        }
        $platformViewer = $platformAdmin || in_array($viewerCompanyId, array_map('intval', (array) config('partner.platform_company_ids', [])), true);
        if ($platformViewer && $viewerUserId > 0 && ($inst = $this->reviewInstance($ossFileId, $owner, $viewerUserId)) !== null) {
            return ['allowed' => true, 'watermark' => true, 'owner_company_id' => $owner, 'basis' => 'REVIEW_TASK:'.$inst];
        }
        if ($platformAdmin && (config('partner.files.admin_any', true) || DB::table('pt_files')->where('oss_file_id', $ossFileId)->where('owner_company_id', $owner)->exists())) {
            return ['allowed' => true, 'watermark' => true, 'owner_company_id' => $owner, 'basis' => 'PLATFORM_ADMIN'];
        }
        if (($tpl = $this->templateFor($ossFileId, $viewerCompanyId, $viewerUserId)) !== null) {
            return ['allowed' => true, 'watermark' => false, 'owner_company_id' => $owner, 'basis' => 'CONTRACT_TEMPLATE:'.$tpl, 'download' => true];
        }
        foreach (DB::table('pt_files')->where('oss_file_id', $ossFileId)->where('owner_company_id', $owner)->get() as $f) {
            if ($f->scope === 'SHARED' && (int) $f->shared_company_id === $viewerCompanyId
                && ($f->ref_type !== 'complaint' || Complaints::canReadSharedFile((string) $f->ref_id, $viewerCompanyId, $viewerUserId))) {
                return ['allowed' => true, 'watermark' => true, 'owner_company_id' => $owner];
            }
            if ($f->scope === 'PROFILE' && $this->profileVisible((int) $owner)) {
                return ['allowed' => true, 'watermark' => true, 'owner_company_id' => $owner];
            }
        }

        return ['allowed' => false, 'watermark' => false, 'owner_company_id' => $owner];
    }

    public function serve(int $ossFileId, int $viewerCompanyId, bool $platformAdmin, bool $forceWatermark = false, bool $download = false, int $viewerUserId = 0, ?string $ip = null): Response
    {
        $d = $this->decide($ossFileId, $viewerCompanyId, $platformAdmin, $viewerUserId);
        if (! $d['allowed']) {
            throw new PartnerException('FILE_FORBIDDEN', '没有权限查看这个文件', 403);
        }
        if (! empty($d['basis'])) {
            // 跨企业的审核 / 平台 / 模板读取一律留审计（谁、哪家的文件、凭什么）
            DB::table('pt_audit_logs')->insert([
                'actor_user_id' => $viewerUserId, 'actor_company_id' => $viewerCompanyId, 'action' => 'file.read', 'target_type' => 'oss_file', 'target_id' => (string) $ossFileId,
                'reason' => mb_substr((string) $d['basis'], 0, 500), 'after' => json_encode(['owner_company_id' => $d['owner_company_id'], 'basis' => $d['basis']], JSON_UNESCAPED_UNICODE),
                'ip' => $ip, 'created_at' => now(),
            ]);
        }
        $download = $download || ! empty($d['download']);
        [$bytes, $mime, $name] = $this->content($ossFileId, (int) $d['owner_company_id']);
        if ($d['watermark'] || $forceWatermark) {
            $bytes = $this->watermark($bytes, $mime, 'jdy2 · '.$viewerCompanyId.' · '.now()->format('Y-m-d'));
        }
        // 可能同源执行的类型一律当附件下载
        $risky = (bool) preg_match('#(html|svg|xml|javascript)#i', $mime);

        return response($bytes, 200, [
            'Content-Type' => $risky ? 'application/octet-stream' : $mime,
            'Content-Disposition' => ($download || $risky ? 'attachment' : 'inline').'; filename="'.str_replace(['"', "\r", "\n", '\\'], '', $name).'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * 审核关联：文件归属企业的申请实例里，有本人经手的审核任务（派给本人 / 本人认领或处理过 / 派给本人所在岗位且未结束），
     * 且文件出现在该实例的节点数据里或按实例登记过。返回实例号；B 未部署（无 pf_* 表）时返回 null。
     */
    private function reviewInstance(int $ossFileId, int $ownerCompanyId, int $userId): ?string
    {
        if (! Schema::hasTable('pf_tasks') || ! Schema::hasTable('pf_instances')) {
            return null;
        }
        $posts = Schema::hasTable('pf_review_post_members') ? DB::table('pf_review_post_members')->where('user_id', $userId)->pluck('post_id')->all() : [];
        $instanceIds = DB::table('pf_tasks')->where(function ($q) use ($userId, $posts) {
            $q->where('claimed_by', $userId)->orWhere('acted_by', $userId)
                ->orWhere(fn ($x) => $x->where('assignee_type', 'user')->where('assignee_id', $userId));
            if ($posts !== []) {
                $q->orWhere(fn ($x) => $x->where('assignee_type', 'post')->whereIn('assignee_id', $posts)->whereIn('status', ['pending', 'waiting']));
            }
        })->distinct()->pluck('instance_id')->all();
        if ($instanceIds === []) {
            return null;
        }
        $subjectIds = DB::table('pt_subjects')->where('company_id', $ownerCompanyId)->pluck('id')->all();
        $instances = DB::table('pf_instances')->whereIn('id', $instanceIds)
            ->where(fn ($q) => $q->where('company_id', $ownerCompanyId)->orWhereIn('subject_id', $subjectIds ?: [0]))->get(['id', 'instance_no']);
        foreach ($instances as $inst) {
            if (DB::table('pt_files')->where('oss_file_id', $ossFileId)->whereIn('ref_type', ['flow_instance', 'pf_instance'])->where('ref_id', $inst->instance_no)->exists()) {
                return (string) $inst->instance_no;
            }
            foreach (DB::table('pf_node_runs')->where('instance_id', $inst->id)->whereNotNull('data')->pluck('data') as $raw) {
                if (in_array($ossFileId, $this->fileIds(json_decode((string) $raw, true)), true)) {
                    return (string) $inst->instance_no;
                }
            }
        }

        return null;
    }

    /** 节点提交数据里的文件 id：上传节点 {slots:{key:[{id,…}]}}，以及任意层级的 file_id / oss_file_id */
    private function fileIds(mixed $data, bool $inSlots = false): array
    {
        $out = [];
        if (! is_array($data)) {
            return $out;
        }
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $out = array_merge($out, $this->fileIds($v, $inSlots || $k === 'slots'));
            } elseif ((($inSlots && $k === 'id') || $k === 'file_id' || $k === 'oss_file_id') && is_numeric($v)) {
                $out[] = (int) $v;
            }
        }

        return $out;
    }

    /** 合同模板：ACTIVE 模板的文件，且查看方有未作废的申请实例、其流程快照引用了该模板编码。返回模板编码 */
    private function templateFor(int $ossFileId, int $companyId, int $userId): ?string
    {
        if (! Schema::hasTable('pf_contract_templates') || ! Schema::hasTable('pf_instances')) {
            return null;
        }
        $tpls = DB::table('pf_contract_templates')->where('file_id', (string) $ossFileId)->where('status', 'ACTIVE')->pluck('code')->all();
        if ($tpls === []) {
            return null;
        }
        $insts = DB::table('pf_instances')->whereIn('status', ['draft', 'running', 'suspended', 'approved'])
            ->where(fn ($q) => $q->where(fn ($x) => $x->where('company_id', '>', 0)->where('company_id', $companyId))->orWhere(fn ($x) => $userId > 0 ? $x->where('company_id', 0)->where('applicant_user_id', $userId) : $x->whereRaw('1 = 0')))  // 用户本人只认自然人申请
            ->pluck('compiled_snapshot');
        foreach ($insts as $snap) {
            foreach ($tpls as $code) {
                if (str_contains((string) $snap, '"'.$code.'"')) {
                    return (string) $code;
                }
            }
        }

        return null;
    }

    private function profileVisible(int $companyId): bool
    {
        $subject = DB::table('pt_subjects')->where('company_id', $companyId)->first();
        if ($subject === null || $subject->status === 'BLACKLISTED') {
            return false;
        }
        foreach (DB::table('pt_memberships')->where('subject_id', $subject->id)->whereNotNull('live_key')->get(['hold_flags']) as $m) {
            $flags = json_decode((string) $m->hold_flags, true) ?: [];
            if (! in_array('PLATFORM_FROZEN', $flags, true) && ! in_array('EXPELLED', $flags, true)) {
                return true;
            }
        }

        return false;
    }

    /** oss 内部归属接口（审计修复 Z-017 的 /internal/jdy2/oss/files/{id}/owner） */
    protected function owner(int $ossFileId): ?int
    {
        $res = $this->oss('GET', '/api/v1/internal/jdy2/oss/files/'.$ossFileId.'/owner', 0);
        if (! $res->successful()) {
            throw PartnerException::upstream('oss-service');
        }
        if (! ($res->json('found') ?? false) || ($res->json('trashed') ?? false)) {
            return null;
        }

        return (int) $res->json('enterprise_id');
    }

    /** @return array{0:string, 1:string, 2:string} [bytes, mime, filename] */
    protected function content(int $ossFileId, int $ownerCompanyId): array
    {
        $res = $this->oss('GET', '/api/v1/oss/files/'.$ossFileId.'/content', $ownerCompanyId);
        if ($res->status() === 403 && (string) config('partner.oss.raw_token') !== '') {
            // 合同类附件只能走 /raw（oss 的 OSS_RAW_TOKEN）
            $raw = $this->oss('GET', '/api/v1/oss/files/'.$ossFileId.'/raw', $ownerCompanyId, ['X-Oss-Raw-Token' => (string) config('partner.oss.raw_token')]);
            if ($raw->successful()) {
                $this->checkSize(strlen($raw->body()));

                return [$raw->body(), (string) ($raw->header('Content-Type') ?: 'application/octet-stream'), 'file-'.$ossFileId];
            }
        }
        if (! $res->successful()) {
            throw $res->status() === 404 ? new PartnerException('NOT_FOUND', '文件不存在', 404) : PartnerException::upstream('oss-service');
        }
        $bytes = base64_decode((string) $res->json('content_base64'), true);
        if ($bytes === false) {
            throw PartnerException::upstream('oss-service', '文件内容读取失败');
        }
        $this->checkSize(strlen($bytes));

        return [$bytes, (string) ($res->json('mime_type') ?: 'application/octet-stream'), 'file-'.$ossFileId];
    }

    private function checkSize(int $n): void
    {
        if ($n > (int) config('partner.oss.max_bytes')) {
            throw new PartnerException('FILE_TOO_LARGE', '文件太大，不能在线查看', 413);
        }
    }

    private function oss(string $method, string $path, int $companyId, array $extra = []): \Illuminate\Http\Client\Response
    {
        try {
            return Http::timeout((int) config('partner.oss.timeout'))->acceptJson()->withHeaders(array_merge([
                'X-Internal-Service-Token' => (string) config('partner.oss.internal_service_token'),
                'X-Company-Id' => (string) $companyId,
                'X-Service-Name' => 'partner-service',
            ], $extra))->send($method, config('partner.oss.url').$path);
        } catch (ConnectionException $e) {
            Log::warning('partner.oss_unreachable', ['path' => $path, 'error' => $e->getMessage()]);
            throw PartnerException::upstream('oss-service');
        }
    }

    /** 图片右下角文字水印；不是图片或 GD 不可用时原样返回 */
    public function watermark(string $bytes, string $mime, string $text): string
    {
        if (! function_exists('imagecreatefromstring') || ! preg_match('#^image/(png|jpe?g|gif|webp)$#i', $mime)) {
            return $bytes;
        }
        $img = @imagecreatefromstring($bytes);
        if ($img === false) {
            return $bytes;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $font = (string) config('partner.oss.watermark_font');
        $color = imagecolorallocatealpha($img, 255, 255, 255, 40);
        $shadow = imagecolorallocatealpha($img, 0, 0, 0, 60);
        if ($font !== '' && is_file($font) && function_exists('imagettftext')) {
            $size = max(10, (int) round(min($w, $h) / 30));
            $box = imagettfbbox($size, 0, $font, $text);
            $tw = abs($box[2] - $box[0]);
            $x = max(4, $w - $tw - 12);
            $y = max($size + 4, $h - 12);
            imagettftext($img, $size, 0, $x + 1, $y + 1, $shadow, $font, $text);
            imagettftext($img, $size, 0, $x, $y, $color, $font, $text);
        } else {
            // 内置字体只支持 ASCII：把非 ASCII 去掉
            $ascii = trim((string) preg_replace('/[^\x20-\x7E]+/', ' ', $text));
            $f = 3;
            $tw = imagefontwidth($f) * strlen($ascii);
            $x = max(4, $w - $tw - 10);
            $y = max(4, $h - imagefontheight($f) - 10);
            imagestring($img, $f, $x + 1, $y + 1, $ascii, $shadow);
            imagestring($img, $f, $x, $y, $ascii, $color);
        }
        ob_start();
        match (strtolower(explode('/', $mime)[1])) {
            'png' => imagepng($img),
            'gif' => imagegif($img),
            'webp' => function_exists('imagewebp') ? imagewebp($img) : imagepng($img),
            default => imagejpeg($img, null, 88),
        };
        $out = (string) ob_get_clean();
        imagedestroy($img);

        return $out !== '' ? $out : $bytes;
    }
}
