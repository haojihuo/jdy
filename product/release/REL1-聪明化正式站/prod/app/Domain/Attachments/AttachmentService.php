<?php

namespace App\Domain\Attachments;

use App\Billing\QuotaGuard;
use App\Domain\Context\AiContextSetting;
use App\Domain\Context\ContextCharge;
use App\Domain\Context\ExternalAiGate;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Infrastructure\Llm\KimiFiles;
use App\Infrastructure\Llm\ModelGateway;
use App\Infrastructure\Llm\ModelHealth;
use App\Models\AiGenSession;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * 附件（契约 17 · A5）：收文件 → 私有存储 → 图片走 vision、文档走文件抽取（Kimi /v1/files，没有就本地抽）→ 模型整理成「附件摘要」。
 */
class AttachmentService
{
    public function __construct(
        private readonly ModelGateway $gateway,
        private readonly KimiFiles $files,
        private readonly LocalExtractor $local,
        private readonly ContextCharge $charge,
    ) {}

    /** @return array<string, mixed> */
    public static function cfg(): array
    {
        return (array) config('ai_models.attachments', []);
    }

    /** @return list<string> */
    public static function allowedExt(): array
    {
        $c = self::cfg();

        return array_values(array_merge((array) ($c['image_ext'] ?? []), (array) ($c['doc_ext'] ?? [])));
    }

    /** 前端展示用的能力与上限 */
    public function capabilities(int $companyId): array
    {
        $c = self::cfg();
        $switchOn = AiContextSetting::forCompany($companyId)['attachments_enabled'];
        // 企业「外部 AI 授权」（AIK）：没授权时附件按钮置灰并说明原因；图片 / 文档单项未授权在上传时再拦
        $consentBlock = ExternalAiGate::attachmentBlock($companyId);

        return [
            'enabled' => $switchOn && $consentBlock === null,
            'disabled_reason' => ! $switchOn ? '企业已关闭 AI 生成的附件上传。' : $consentBlock,
            'images_allowed' => ExternalAiGate::attachmentBlock($companyId, AiSessionAttachment::KIND_IMAGE) === null,
            'files_allowed' => ExternalAiGate::attachmentBlock($companyId, AiSessionAttachment::KIND_DOCUMENT) === null,
            'image_ext' => array_values((array) ($c['image_ext'] ?? [])),
            'doc_ext' => array_values((array) ($c['doc_ext'] ?? [])),
            'max_file_mb' => (float) ($c['max_file_mb'] ?? 10),
            'max_session_mb' => (float) ($c['max_session_mb'] ?? 40),
            'max_files' => (int) ($c['max_files'] ?? 10),
            'max_per_message' => (int) ($c['max_per_message'] ?? 10),
            'paste_max_chars' => self::maxTextChars(),
            'vision_available' => $this->gateway->isConfigured('vision'),
            'file_extractor' => $this->files->available() ? 'kimi' : 'local',
        ];
    }

    /**
     * @throws AttachmentRejected
     */
    public function store(AiGenSession $session, ?int $userId, string $filename, string $bytes): AiSessionAttachment
    {
        $c = self::cfg();
        if (! AiContextSetting::forCompany((int) $session->company_id)['attachments_enabled']) {
            throw new AttachmentRejected('ATTACHMENTS_DISABLED', '企业已关闭 AI 生成的附件上传。');
        }
        $filename = self::cleanName($filename);
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $imageExt = (array) ($c['image_ext'] ?? []);
        $docExt = (array) ($c['doc_ext'] ?? []);
        if (! in_array($ext, [...$imageExt, ...$docExt], true)) {
            throw new AttachmentRejected('ATTACHMENT_TYPE', '只支持图片（'.implode('/', $imageExt).'）和文档（'.implode('/', $docExt).'）。');
        }
        $size = strlen($bytes);
        if ($size === 0) {
            throw new AttachmentRejected('ATTACHMENT_EMPTY', '文件是空的。');
        }
        $maxFile = (int) round(((float) ($c['max_file_mb'] ?? 10)) * 1024 * 1024);
        if ($size > $maxFile) {
            throw new AttachmentRejected('ATTACHMENT_TOO_LARGE', '单个文件不能超过 '.($c['max_file_mb'] ?? 10).' MB。');
        }
        $kind = in_array($ext, $imageExt, true) ? AiSessionAttachment::KIND_IMAGE : AiSessionAttachment::KIND_DOCUMENT;
        $blocked = ExternalAiGate::attachmentBlock((int) $session->company_id, $kind);
        if ($blocked !== null) {
            throw new AttachmentRejected(ExternalAiGate::CODE, $blocked);
        }
        $mime = $this->sniffMime($bytes);
        if (! $this->mimeMatches($ext, $mime)) {
            throw new AttachmentRejected('ATTACHMENT_TYPE', '文件内容和扩展名对不上，请确认文件没有损坏。');
        }

        return $this->persist($session, $userId, [
            'kind' => $kind,
            'filename' => $filename,
            'ext' => $ext,
            'mime' => $mime,
            'status' => AiSessionAttachment::STATUS_PENDING,
        ], $bytes);
    }

    /**
     * 用户粘贴的长文字（契约 30 · 2.2）：整理成干净的 UTF-8 原文直接存好，当场就算「已识别」——
     * 不调模型、不走外部文件接口；后面理解需求时原文按「资料」进提示词。
     *
     * @throws AttachmentRejected
     */
    public function storePaste(AiGenSession $session, ?int $userId, string $filename, string $bytes): AiSessionAttachment
    {
        if (! AiContextSetting::forCompany((int) $session->company_id)['attachments_enabled']) {
            throw new AttachmentRejected('ATTACHMENTS_DISABLED', '企业已关闭 AI 生成的附件上传。');
        }
        // 文字最终要随提示词发给模型，所以「外部 AI」总授权照查；它不是文件，不要求「文件外发」单项
        $blocked = ExternalAiGate::attachmentBlock((int) $session->company_id);
        if ($blocked !== null) {
            throw new AttachmentRejected(ExternalAiGate::CODE, $blocked);
        }
        $text = self::cleanText($bytes);
        if ($text === '') {
            throw new AttachmentRejected('ATTACHMENT_EMPTY', '粘贴的内容是空的。');
        }
        $chars = mb_strlen($text);
        $max = self::maxTextChars();
        if ($chars > $max) {
            throw new AttachmentRejected('ATTACHMENT_TOO_LARGE', "粘贴的文字有 {$chars} 个字，最多 {$max} 个字，请分成几段或存成文件再上传。");
        }
        $stem = pathinfo(self::cleanName($filename), PATHINFO_FILENAME);

        return $this->persist($session, $userId, [
            'kind' => AiSessionAttachment::KIND_PASTE,
            'filename' => mb_substr($stem !== '' ? $stem : '粘贴的文字', 0, 110).'.txt',
            'ext' => 'txt',
            'mime' => 'text/plain',
            'status' => AiSessionAttachment::STATUS_DONE,
            'extractor' => 'paste',
            'extract_text' => $text,
            'digest_json' => [
                'summary' => "用户粘贴的一段文字，共 {$chars} 个字，原文见 notes。",
                'forms' => [], 'tables' => [], 'flows' => [], 'pages' => [],
                'notes' => [$text],
                'chars' => $chars,
            ],
        ], $text);
    }

    private static function maxTextChars(): int
    {
        return max(2000, (int) (self::cfg()['max_text_chars'] ?? 60000));
    }

    /** 统一成 UTF-8（认 BOM、UTF-16、GB18030），换行统一成 \n，去掉控制字符 */
    public static function cleanText(string $bytes): string
    {
        $text = match (true) {
            str_starts_with($bytes, "\xEF\xBB\xBF") => substr($bytes, 3),
            str_starts_with($bytes, "\xFF\xFE") => (string) mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE'),
            str_starts_with($bytes, "\xFE\xFF") => (string) mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE'),
            default => $bytes,
        };
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = (string) mb_convert_encoding($text, 'UTF-8', 'GB18030');
        }
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '');
    }

    /**
     * 落盘 + 建记录，会话与企业的总量上限在这里判。
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws AttachmentRejected
     */
    private function persist(AiGenSession $session, ?int $userId, array $fields, string $bytes): AiSessionAttachment
    {
        $c = self::cfg();
        $size = strlen($bytes);

        // 「数个数 / 算总量 + 落盘 + 建记录」按企业加锁做成原子的（XA · RA P2-8）：并发上传不能一起越过会话与企业的上限
        $lock = Cache::lock('ai:attach:company:'.(int) $session->company_id, 30);
        try {
            $lock->block(15);
        } catch (LockTimeoutException) {
            throw new AttachmentRejected('ATTACHMENT_BUSY', '同时上传的附件太多，请稍后再试。');
        }
        try {
            $existing = AiSessionAttachment::query()->where('company_id', $session->company_id)->where('session_id', $session->id);
            if ((clone $existing)->count() >= (int) ($c['max_files'] ?? 10)) {
                throw new AttachmentRejected('ATTACHMENT_LIMIT', '本会话最多上传 '.($c['max_files'] ?? 10).' 个附件。');
            }
            $maxSession = (int) round(((float) ($c['max_session_mb'] ?? 40)) * 1024 * 1024);
            if ((int) (clone $existing)->sum('size_bytes') + $size > $maxSession) {
                throw new AttachmentRejected('ATTACHMENT_LIMIT', '本会话附件总大小不能超过 '.($c['max_session_mb'] ?? 40).' MB。');
            }
            // 每企业总量上限（所有会话合计；过了保留期的由 ai:attachments-prune 清掉后自然腾出来）
            $maxCompanyMb = (float) ($c['max_company_mb'] ?? 2048);
            if ($maxCompanyMb > 0) {
                $companyUsed = (int) AiSessionAttachment::query()->where('company_id', $session->company_id)->sum('size_bytes');
                if ($companyUsed + $size > (int) round($maxCompanyMb * 1024 * 1024)) {
                    throw new AttachmentRejected('ATTACHMENT_LIMIT', '本企业的 AI 生成附件总量已达上限（'.$maxCompanyMb.' MB），请删除不用的附件后再传。');
                }
            }

            $path = trim((string) ($c['dir'] ?? 'ai-attachments'), '/').'/'.(int) $session->company_id.'/'.(int) $session->id.'/'.Str::uuid()->toString().'.'.$fields['ext'];
            $disk = Storage::disk((string) ($c['disk'] ?? 'local'));
            $disk->put($path, $bytes);
            try {
                return AiSessionAttachment::query()->create([
                    'company_id' => (int) $session->company_id,
                    'session_id' => (int) $session->id,
                    'user_id' => $userId,
                    'size_bytes' => $size,
                    'sha256' => hash('sha256', $bytes),
                    'storage_path' => $path,
                ] + $fields);
            } catch (Throwable $e) {
                $disk->delete($path);
                throw $e;
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * 定期清理（XA · RA P2-8；ai:attachments-prune 每天跑）：超过保留期的附件、所属会话已删除（含软删）的附件，文件和记录一起删。
     *
     * @return array{deleted: int, bytes: int}
     */
    public function prune(?int $retentionDays = null, int $limit = 2000): array
    {
        $days = max(1, $retentionDays ?? (int) (self::cfg()['retention_days'] ?? 90));
        $cutoff = now()->subDays($days);
        $deleted = 0;
        $bytes = 0;
        $q = AiSessionAttachment::query()
            ->where(function ($w) use ($cutoff): void {
                $w->where('created_at', '<', $cutoff)
                    ->orWhereNotExists(function ($s): void {
                        $s->selectRaw('1')->from('ai_gen_sessions')
                            ->whereColumn('ai_gen_sessions.id', 'ai_session_attachments.session_id')
                            ->whereNull('ai_gen_sessions.deleted_at');
                    });
            })
            ->orderBy('id')
            ->limit(max(1, $limit));
        foreach ($q->get() as $a) {
            $bytes += (int) $a->size_bytes;
            $this->delete($a);
            $deleted++;
        }

        return ['deleted' => $deleted, 'bytes' => $bytes];
    }

    public function delete(AiSessionAttachment $a): void
    {
        try {
            Storage::disk((string) (self::cfg()['disk'] ?? 'local'))->delete($a->storage_path);
        } catch (Throwable) {
        }
        $a->delete();
    }

    /**
     * 识别一份附件，写回摘要。任何失败都落到 status=failed + error，不往外抛（调用方多半在响应发出之后跑）。
     */
    public function analyze(AiSessionAttachment $a): AiSessionAttachment
    {
        // 原子领取：重试点两下、任务被派了两次时只有一个真的去识别（识别要花点数）
        $claimed = AiSessionAttachment::query()->whereKey($a->id)
            ->where(static fn ($w) => $w->where('status', '!=', AiSessionAttachment::STATUS_PROCESSING)->orWhere('updated_at', '<', now()->subMinutes(10)))
            ->update(['status' => AiSessionAttachment::STATUS_PROCESSING, 'error' => null, 'updated_at' => now()]);
        $a->refresh();
        if ($claimed === 0) {
            return $a;
        }
        try {
            $bytes = (string) Storage::disk((string) (self::cfg()['disk'] ?? 'local'))->get($a->storage_path);
            if ($bytes === '') {
                throw new AttachmentRejected('ATTACHMENT_MISSING', '附件文件不见了，请重新上传。');
            }
            // 上传之后企业可能关了「AI 系统设置 → 附件」（XA · RA P2-9）或撤了外部 AI 授权：真正外发（识别）之前再核一次
            if (! AiContextSetting::forCompany((int) $a->company_id)['attachments_enabled']) {
                throw new AttachmentRejected('ATTACHMENTS_DISABLED', '企业已关闭 AI 生成的附件上传，附件不再识别。');
            }
            $blocked = ExternalAiGate::attachmentBlock((int) $a->company_id, (string) $a->kind);
            if ($blocked !== null) {
                throw new AttachmentRejected(ExternalAiGate::CODE, $blocked);
            }
            match ($a->kind) {
                AiSessionAttachment::KIND_IMAGE => $this->analyzeImage($a, $bytes),
                // 粘贴的文字存的时候就整理好了，没有要识别的
                AiSessionAttachment::KIND_PASTE => null,
                default => $this->analyzeDocument($a, $bytes),
            };
            $a->status = AiSessionAttachment::STATUS_DONE;
            $a->save();
        } catch (Throwable $e) {
            Log::warning('ai.attachment.analyze_failed', ['attachment_id' => $a->id, 'error' => ModelHealth::scrub($e->getMessage())]);
            $a->forceFill([
                'status' => AiSessionAttachment::STATUS_FAILED,
                'error' => mb_substr($this->humanError($e), 0, 500),
            ])->save();
        }

        return $a;
    }

    private function analyzeImage(AiSessionAttachment $a, string $bytes): void
    {
        if (! $this->gateway->isConfigured('vision')) {
            throw new AttachmentRejected('VISION_UNAVAILABLE', '还没有配置看图模型（Kimi 或智谱），图片暂时无法识别；可以把图片里的内容用文字描述给 AI。');
        }
        $mime = $a->mime ?: 'image/'.($a->ext === 'jpg' ? 'jpeg' : $a->ext);
        $dataUrl = 'data:'.$mime.';base64,'.base64_encode($bytes);
        $result = $this->gateway->vision([$dataUrl], DigestPrompt::forImage($a->filename), ['max_tokens' => 4096, 'json' => true], DigestPrompt::system());
        $digest = DigestPrompt::parse($result->content);
        if ($digest === null) {
            throw new AttachmentRejected('DIGEST_INVALID', '看图模型没有给出可用的结果，请重试。');
        }
        $a->digest_json = $digest;
        $a->extractor = 'vision';
        $a->model = mb_substr($result->model, 0, 64);
        $a->endpoint = $this->gateway->health()->lastRoute('vision')['endpoint'] ?? null;
    }

    private function analyzeDocument(AiSessionAttachment $a, string $bytes): void
    {
        $text = '';
        $extractor = 'local';
        if (in_array($a->ext, ['txt', 'md', 'csv'], true)) {
            $text = $this->local->extract($bytes, $a->ext);
            if ($text === '' && $a->ext === 'csv') {
                $text = $this->local->extract($bytes, 'txt');
            }
        } elseif ($this->files->available()) {
            app(QuotaGuard::class)->beforeModelCall();
            try {
                $out = $this->files->extract($bytes, $a->filename, (bool) (self::cfg()['delete_remote'] ?? true));
                $text = trim($out['text']);
                $extractor = 'kimi-file';
                $a->endpoint = $out['endpoint'];
                $this->charge->record($a->company_id, $a->user_id, $a->session_id, 'kimi-file-extract', (float) (self::cfg()['points_per_file'] ?? 0));
            } catch (DeepSeekException $e) {
                // Kimi 文件解析失败：退回本地抽取
                Log::warning('ai.attachment.kimi_extract_failed', ['attachment_id' => $a->id, 'error' => ModelHealth::scrub($e->getMessage())]);
                $text = $this->local->extract($bytes, $a->ext);
            }
        } else {
            $text = $this->local->extract($bytes, $a->ext);
        }
        if (trim($text) === '') {
            throw new AttachmentRejected('EXTRACT_EMPTY', $a->ext === 'pdf'
                ? '这份 PDF 抽不出文字（可能是扫描件），需要平台配置 Kimi 文件解析后再试，或改传图片。'
                : '没能从文件里读出文字。');
        }
        $max = self::maxTextChars();
        $truncated = mb_strlen($text) > $max;
        $text = $truncated ? mb_substr($text, 0, $max) : $text;
        $a->extract_text = $text;
        $a->extractor = $extractor;

        $result = $this->gateway->purpose('chat')->chatJson([
            ['role' => 'system', 'content' => DigestPrompt::system()],
            ['role' => 'user', 'content' => DigestPrompt::forDocument($a->filename, mb_substr($text, 0, 30000), $truncated || mb_strlen($text) > 30000)],
        ], ['temperature' => 0.2, 'max_tokens' => 4096]);
        $digest = DigestPrompt::parse($result->content);
        if ($digest === null) {
            throw new AttachmentRejected('DIGEST_INVALID', '模型没有给出可用的摘要，请重试。');
        }
        $a->digest_json = $digest;
        $a->model = mb_substr($result->model, 0, 64);
    }

    private function humanError(Throwable $e): string
    {
        if ($e instanceof AttachmentRejected) {
            return $e->getMessage();
        }
        if ($e instanceof DeepSeekException) {
            return '识别失败：模型暂时不可用（'.($e->httpStatus !== null ? 'HTTP '.$e->httpStatus : '网络').'），请稍后重试。';
        }
        if (str_contains(get_class($e), 'Quota')) {
            return 'AI 额度不足，附件未识别。';
        }

        return '识别失败，请稍后重试。';
    }

    /**
     * 文件名只用来显示和进提示词（落盘用随机名）：去掉路径、控制字符、看不见的方向 / 零宽字符（「exe.fdp」这类伪装），
     * 以及会打乱提示词或页面的符号；太长时截前面、保住扩展名。
     */
    public static function cleanName(string $name): string
    {
        $name = mb_check_encoding($name, 'UTF-8') ? $name : (string) mb_convert_encoding($name, 'UTF-8', 'GB18030');
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\p{Cc}\p{Cf}<>:"|?*「」`]+/u', '', $name) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $stem = rtrim(pathinfo($name, PATHINFO_FILENAME), '. ');
        $keep = max(1, 120 - mb_strlen($ext) - 1);

        return ($stem !== '' ? mb_substr($stem, 0, $keep) : '未命名文件').($ext !== '' ? '.'.mb_substr($ext, 0, 10) : '');
    }

    public function sniffMime(string $bytes): ?string
    {
        if (! function_exists('finfo_open')) {
            return null;
        }
        $f = finfo_open(FILEINFO_MIME_TYPE);
        if ($f === false) {
            return null;
        }
        $mime = finfo_buffer($f, $bytes) ?: null;
        finfo_close($f);

        return $mime;
    }

    /** 扩展名和内容大致对得上（拿不到 mime 时放行；docx/xlsx/pptx 是 zip） */
    public function mimeMatches(string $ext, ?string $mime): bool
    {
        if ($mime === null) {
            return true;
        }

        return match ($ext) {
            'png' => $mime === 'image/png',
            'jpg', 'jpeg' => $mime === 'image/jpeg',
            'webp' => $mime === 'image/webp',
            'pdf' => $mime === 'application/pdf',
            'docx', 'xlsx', 'pptx' => str_contains($mime, 'zip') || str_contains($mime, 'officedocument') || $mime === 'application/octet-stream',
            // 纯文本里写了 JSON / XML / CSV 时 finfo 会按内容报成对应类型
            'txt', 'md', 'csv' => str_starts_with($mime, 'text/')
                || in_array($mime, ['application/octet-stream', 'application/x-empty', 'application/json', 'application/x-ndjson', 'application/csv', 'application/xml', 'application/javascript'], true),
            default => false,
        };
    }
}
