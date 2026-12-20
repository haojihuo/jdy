<?php

namespace App\WebOffice;

use App\Models\WebOfficeFile;
use App\Models\WebOfficeToken;
use App\Models\WebOfficeUpload;
use App\Models\WebOfficeVersion;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * 文档登记簿：登记（落第 1 版）→ 签 token → 给 WPS 直链 → 收保存（新版本）。
 *
 * 文件落在 local 磁盘 weboffice/{company}/{file_id}/v{n}.{ext}。所有版本都留着，供历史版本预览 / 回滚。
 */
class DocumentRegistry
{
    public function __construct(
        private readonly LinkSigner $links,
        private readonly DocxFooterGuard $footerGuard,
        private readonly FetchUrlGuard $fetchGuard,
    ) {}

    // ---------------------------------------------------------------- 登记

    /**
     * 用二进制内容登记一份文档。$dedupeKey 命中时直接返回已有文档（保留用户的编辑，不覆盖）。
     *
     * @param  string|null  $sourceRev  业务侧给的「源文件修订号」（如报告内容 + 版式的指纹）。
     *                                  docx 每次渲染字节都不同，有它就按它判断源文件是否变化，没有才比 sha1。
     * @param  bool  $lockFooter  锁定页脚：以后编辑器每次保存，都把业务登记那版的页脚套回去（见 DocxFooterGuard）。只对 docx 生效。
     */
    public function registerBytes(int $companyId, int $userId, string $name, string $bytes, string $sourceType, array $source = [], ?string $dedupeKey = null, ?string $sourceRev = null, bool $lockFooter = false): WebOfficeFile
    {
        $name = $this->cleanName($name);
        $officeType = OfficeType::fromName($name);
        if ($officeType === null) {
            throw new InvalidArgumentException('不支持的文件类型：'.pathinfo($name, PATHINFO_EXTENSION));
        }
        $maxBytes = (int) config('weboffice.max_file_mb') * 1024 * 1024;
        if ($bytes === '' || strlen($bytes) > $maxBytes) {
            throw new InvalidArgumentException('文件为空或超过 '.config('weboffice.max_file_mb').'MB');
        }

        $rev = $sourceRev !== null && $sourceRev !== '' ? mb_substr($sourceRev, 0, 120) : sha1($bytes);
        $lockFooter = $lockFooter && str_ends_with(strtolower($name), '.docx') && $this->footerGuard->hasFooters($bytes);
        if ($dedupeKey !== null && $dedupeKey !== '') {
            $existing = WebOfficeFile::query()->where('company_id', $companyId)->where('dedupe_key', $dedupeKey)->first();
            if ($existing !== null) {
                // 同一个 key：业务侧给的「源文件」没变就原样复用（保住在线编辑过的版本）；
                // 源文件变了（比如报告版式更新了）就作为新版本叠上去，历史版本都还在
                $lastRev = (string) (($existing->source ?? [])['source_rev'] ?? '');
                if ($lastRev !== $rev) {
                    $existing = $this->addVersion($existing, $bytes, $userId, false, $name, false);
                    $existing->source = array_merge($existing->source ?? [], ['source_rev' => $rev, 'source_version' => $existing->version, 'lock_footer' => $lockFooter]);
                    $existing->save();
                } elseif ($lockFooter && empty(($existing->source ?? [])['lock_footer'])) {
                    $existing->source = array_merge($existing->source ?? [], ['lock_footer' => true, 'source_version' => (int) (($existing->source ?? [])['source_version'] ?? 1)]);
                    $existing->save();
                }

                return $existing;
            }
        }
        $source += ['source_rev' => $rev, 'source_version' => 1, 'lock_footer' => $lockFooter];

        return DB::transaction(function () use ($companyId, $userId, $name, $bytes, $sourceType, $source, $dedupeKey, $officeType): WebOfficeFile {
            $fileId = $this->newFileId();
            $path = $this->versionPath($companyId, $fileId, 1, $name);
            $this->disk()->put($path, $bytes);

            $file = WebOfficeFile::query()->create([
                'file_id' => $fileId,
                'company_id' => $companyId,
                'dedupe_key' => $dedupeKey ?: null,
                'name' => $name,
                'office_type' => $officeType,
                'source_type' => $sourceType,
                'source' => $source + ['registered_by' => $userId],
                'version' => 1,
                'size' => strlen($bytes),
                'sha1' => sha1($bytes),
                'creator_id' => $userId,
                'modifier_id' => $userId,
            ]);
            WebOfficeVersion::query()->create([
                'file_id' => $fileId,
                'version' => 1,
                'path' => $path,
                'size' => strlen($bytes),
                'sha1' => sha1($bytes),
                'modifier_id' => $userId,
                'is_manual' => true,
            ]);

            return $file;
        });
    }

    /**
     * 从 URL 拉取后登记。地址怎么收口见 FetchUrlGuard：相对路径只认 /storage/、/api/v1/oss/ 并走本机网关，
     * 绝对地址要对上白名单的主机和端口、且不能落在内网。
     *
     * @param  array<string, string>  $gatewayHeaders  只在发给网关时才带的头（用户的 Authorization）。
     *                                                  绝对地址不带：那是别人的服务器，不该拿到用户的登录凭证
     */
    public function registerFromUrl(int $companyId, int $userId, string $url, ?string $name, ?string $dedupeKey, array $gatewayHeaders = []): WebOfficeFile
    {
        $target = $this->fetchGuard->resolve($url);
        // 不跟重定向：跳转目标没经过上面的校验（3xx 在下面按失败处理）
        $options = ['allow_redirects' => false];
        if ($target['curl'] !== []) {
            $options['curl'] = $target['curl'];
        }
        try {
            $response = Http::timeout(60)
                ->withHeaders($target['via_gateway'] ? $gatewayHeaders : [])
                ->withOptions($options)
                ->get($target['url']);
        } catch (RequestException|ConnectionException $e) {
            // 不把底层错误原文回给调用者：里面会带目标地址和端口的探测信息
            Log::warning('weboffice fetch failed', ['error' => $e->getMessage()]);
            throw new RuntimeException('拉取文件失败');
        }
        if (! $response->successful()) {
            throw new RuntimeException('拉取文件失败：HTTP '.$response->status());
        }

        $body = $response->body();
        $name = $this->cleanName($name ?: $this->nameFromResponse($response->header('Content-Disposition'), $target['url']));
        // 文件名是调用者给的，内容得真是这个类型才收，否则任何接口的回包都能起个 .txt 的名字登记进来再下载走
        if (OfficeType::fromName($name) !== null && ! ContentSniffer::matches($name, $body)) {
            throw new InvalidArgumentException('拉取到的内容不是 '.strtolower(pathinfo($name, PATHINFO_EXTENSION)).' 文件');
        }

        return $this->registerBytes($companyId, $userId, $name, $body, 'url', ['url' => $url], $dedupeKey);
    }

    // ---------------------------------------------------------------- token

    public function issueToken(WebOfficeFile $file, int $userId, ?string $userName, bool $canEdit, ?string $avatarUrl = null): WebOfficeToken
    {
        return WebOfficeToken::query()->create([
            'token' => Str::random(48),
            'file_id' => $file->file_id,
            'company_id' => $file->company_id,
            'user_id' => $userId,
            'user_name' => $userName !== null ? mb_substr($userName, 0, 100) : null,
            'avatar_url' => $avatarUrl,
            'can_edit' => $canEdit,
            'expires_at' => now()->addSeconds((int) config('weboffice.token_ttl')),
        ]);
    }

    // ---------------------------------------------------------------- 直链

    /** 给 WPS 拉文件的直链（带签名、短期有效） */
    public function downloadUrl(WebOfficeFile $file, ?int $version = null): string
    {
        $version ??= $file->version;
        $path = '/files/'.$file->file_id.'/content';

        return $this->links->url($this->publicBase(), $path, time() + (int) config('weboffice.link_ttl'), ['v' => $version]);
    }

    /** 三阶段保存：开一个待收的上传槽，返回 WPS 要 PUT 的直链 */
    public function openUpload(WebOfficeFile $file, int $userId): array
    {
        $upload = WebOfficeUpload::query()->create([
            'upload_id' => Str::random(32),
            'file_id' => $file->file_id,
            'user_id' => $userId,
            'status' => WebOfficeUpload::PENDING,
            'expires_at' => now()->addSeconds((int) config('weboffice.link_ttl')),
        ]);
        $path = '/files/'.$file->file_id.'/content';
        $url = $this->links->url($this->publicBase(), $path, $upload->expires_at->getTimestamp(), ['u' => $upload->upload_id]);

        return ['upload' => $upload, 'url' => $url];
    }

    /** WPS PUT 过来的字节落到待确认区 */
    public function receiveUpload(WebOfficeUpload $upload, string $bytes): void
    {
        $file = $this->find($upload->file_id);
        $path = 'weboffice/'.$file->company_id.'/'.$file->file_id.'/pending-'.$upload->upload_id;
        $this->disk()->put($path, $bytes);
        $upload->update([
            'path' => $path,
            'size' => strlen($bytes),
            'sha1' => sha1($bytes),
            'status' => WebOfficeUpload::RECEIVED,
        ]);
    }

    /** complete：待确认区转正为新版本 */
    public function completeUpload(WebOfficeUpload $upload, int $modifierId, bool $isManual, ?string $name, ?string $expectedSha1): WebOfficeFile
    {
        if ($upload->status !== WebOfficeUpload::RECEIVED || ! $upload->path || ! $this->disk()->exists($upload->path)) {
            throw new RuntimeException('上传内容尚未收到');
        }
        if ($expectedSha1 !== null && $expectedSha1 !== '' && strtolower($expectedSha1) !== (string) $upload->sha1) {
            $upload->update(['status' => WebOfficeUpload::FAILED]);
            throw new RuntimeException('校验和不一致');
        }

        $file = $this->find($upload->file_id);
        $bytes = (string) $this->disk()->get($upload->path);
        $result = $this->addVersion($file, $bytes, $modifierId, $isManual, $name);
        $this->disk()->delete($upload->path);
        $upload->update(['status' => WebOfficeUpload::COMPLETED]);

        return $result;
    }

    /**
     * 直接追加一个版本（单阶段提交也走这里）。
     *
     * @param  bool  $fromEditor  来自编辑器保存（而不是业务侧重新登记）：开了页脚锁的文档会先把源页脚套回去
     */
    public function addVersion(WebOfficeFile $file, string $bytes, int $modifierId, bool $isManual, ?string $name = null, bool $fromEditor = true): WebOfficeFile
    {
        $bump = false;
        if ($fromEditor) {
            [$bytes, $bump] = $this->guardFooter($file, $bytes);
        }

        return DB::transaction(function () use ($file, $bytes, $modifierId, $isManual, $name, $bump): WebOfficeFile {
            $file = WebOfficeFile::query()->lockForUpdate()->whereKey($file->id)->firstOrFail();
            $next = $file->version + 1;
            if ($name !== null && $name !== '' && OfficeType::fromName($name) === $file->office_type) {
                $file->name = $this->cleanName($name);
            }
            $path = $this->versionPath($file->company_id, $file->file_id, $next, $file->name);
            $this->disk()->put($path, $bytes);

            $row = [
                'file_id' => $file->file_id,
                'version' => $next,
                'path' => $path,
                'size' => strlen($bytes),
                'sha1' => sha1($bytes),
                'modifier_id' => $modifierId,
                'is_manual' => $isManual,
            ];
            WebOfficeVersion::query()->create($row);
            $latest = $next;
            if ($bump) {
                // 页脚被改过：WPS 集群会把它刚存的内容按我们回它的版本号缓存起来，同号就不再来拉。
                // 所以多记一个同内容的版本号 N+1 做「最新」，回给 WPS 的仍是 N —— 它下次打开看到版本变了就会重新下载（带页脚的那份）。
                $latest = $next + 1;
                WebOfficeVersion::query()->create(['version' => $latest, 'is_manual' => false] + $row);
                $file->reportedVersion = $next;
            }
            $file->fill(['version' => $latest, 'size' => strlen($bytes), 'sha1' => sha1($bytes), 'modifier_id' => $modifierId]);
            $file->touch();
            $file->save();

            return $file;
        });
    }

    /**
     * 页脚锁：用业务最后一次登记的那版（source_version）的页脚覆盖编辑器保存件的页脚。
     * 源版本丢了或文件解析失败时放行原件并记日志——保存不能因为锁失败而丢。
     *
     * @return array{0: string, 1: bool} [落版本的字节, 用户是否动过页脚（需要让 WPS 重新拉文件）]
     */
    private function guardFooter(WebOfficeFile $file, string $bytes): array
    {
        $source = $file->source ?? [];
        if (empty($source['lock_footer'])) {
            return [$bytes, false];
        }
        $sourceBytes = $this->versionBytes($file, (int) ($source['source_version'] ?? 1));
        if ($sourceBytes === null) {
            Log::warning('weboffice footer lock: source version missing', ['file_id' => $file->file_id, 'source_version' => $source['source_version'] ?? null]);

            return [$bytes, false];
        }
        try {
            $tampered = ! $this->footerGuard->footersLookSame($bytes, $sourceBytes);
            $restored = $this->footerGuard->restore($bytes, $sourceBytes);
            if ($tampered) {
                Log::info('weboffice footer lock: footer restored', ['file_id' => $file->file_id]);
            }

            return [$restored, $tampered];
        } catch (RuntimeException $e) {
            Log::warning('weboffice footer lock: restore failed, saving as-is', ['file_id' => $file->file_id, 'error' => $e->getMessage()]);

            return [$bytes, false];
        }
    }

    public function rename(WebOfficeFile $file, string $name, int $userId): WebOfficeFile
    {
        $name = $this->cleanName($name);
        if (OfficeType::fromName($name) !== $file->office_type) {
            // 改名不能改类型：没带扩展名就把原来的补上
            $name .= '.'.pathinfo($file->name, PATHINFO_EXTENSION);
        }
        $file->update(['name' => $name, 'modifier_id' => $userId]);

        return $file;
    }

    // ---------------------------------------------------------------- 查询

    public function find(string $fileId): WebOfficeFile
    {
        return WebOfficeFile::query()->where('file_id', $fileId)->firstOrFail();
    }

    public function versionBytes(WebOfficeFile $file, int $version): ?string
    {
        $v = WebOfficeVersion::query()->where('file_id', $file->file_id)->where('version', $version)->first();
        if ($v === null || ! $this->disk()->exists($v->path)) {
            return null;
        }

        return (string) $this->disk()->get($v->path);
    }

    public function versionAbsolutePath(WebOfficeFile $file, int $version): ?string
    {
        $v = WebOfficeVersion::query()->where('file_id', $file->file_id)->where('version', $version)->first();
        if ($v === null || ! $this->disk()->exists($v->path)) {
            return null;
        }

        return $this->disk()->path($v->path);
    }

    public function delete(WebOfficeFile $file): void
    {
        $this->disk()->deleteDirectory('weboffice/'.$file->company_id.'/'.$file->file_id);
        WebOfficeVersion::query()->where('file_id', $file->file_id)->delete();
        WebOfficeToken::query()->where('file_id', $file->file_id)->delete();
        WebOfficeUpload::query()->where('file_id', $file->file_id)->delete();
        $file->delete();
    }

    // ---------------------------------------------------------------- 内部

    public function publicBase(): string
    {
        $base = (string) config('weboffice.public_base');
        if ($base === '') {
            throw new RuntimeException('WEBOFFICE_PUBLIC_BASE 未配置：WPS 集群需要一个外网可达的地址来取文件');
        }

        return $base;
    }

    private function disk(): Filesystem
    {
        return Storage::disk((string) config('weboffice.disk'));
    }

    private function versionPath(int $companyId, string $fileId, int $version, string $name): string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION)) ?: 'bin';

        return 'weboffice/'.$companyId.'/'.$fileId.'/v'.$version.'.'.$ext;
    }

    /** WPS 规定：数字 / 字母 / 下划线，不以下划线开头，≤ 47 位 */
    private function newFileId(): string
    {
        do {
            $id = 'f'.date('ymd').strtolower(Str::random(16));
        } while (WebOfficeFile::query()->where('file_id', $id)->exists());

        return $id;
    }

    private function cleanName(string $name): string
    {
        $name = trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', '_', $name) ?? $name);

        return mb_substr($name !== '' ? $name : '未命名', 0, 200);
    }

    private function nameFromResponse(?string $disposition, string $url): string
    {
        if (is_string($disposition)) {
            if (preg_match("/filename\*=UTF-8''([^;]+)/i", $disposition, $m)) {
                return rawurldecode(trim($m[1]));
            }
            if (preg_match('/filename="?([^";]+)"?/i', $disposition, $m)) {
                return trim($m[1]);
            }
        }
        $path = (string) parse_url($url, PHP_URL_PATH);

        return rawurldecode(basename($path)) ?: '未命名';
    }
}
