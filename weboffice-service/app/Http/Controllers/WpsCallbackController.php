<?php

namespace App\Http\Controllers;

use App\Models\WebOfficeFile;
use App\Models\WebOfficeToken;
use App\Models\WebOfficeUpload;
use App\Models\WebOfficeVersion;
use App\WebOffice\DocumentRegistry;
use App\WebOffice\OfficeType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * WebOffice 开放平台的「回调服务」—— 把本服务当成 WPS 眼里的文件系统。
 *
 * 全部接口都经过 wps.signature（WPS-2）+ wps.token（X-WebOffice-Token）两道中间件。
 * 返回体一律 {code: 0, data: ...}；字段名与类型严格按文档，否则 WPS 那边会打不开 / 存不上。
 *
 * 控制台「回调配置」里把回调地址填成 WEBOFFICE_PUBLIC_BASE（例如 http://host:5174/wps），
 * WPS 会在后面拼 /v3/3rd/...。
 */
class WpsCallbackController extends Controller
{
    public function __construct(private readonly DocumentRegistry $registry) {}

    // ------------------------------------------------------------- 文档预览

    /** GET /v3/3rd/files/{file_id} 文件信息 */
    public function info(Request $request, string $file_id): JsonResponse
    {
        return $this->ok($this->file($file_id)->toWpsInfo());
    }

    /** GET /v3/3rd/files/{file_id}/download 下载地址 */
    public function download(Request $request, string $file_id): JsonResponse
    {
        $file = $this->file($file_id);

        return $this->ok([
            'url' => $this->registry->downloadUrl($file),
            'digest' => (string) $file->sha1,
            'digest_type' => 'sha1',
        ]);
    }

    /** GET /v3/3rd/files/{file_id}/permission 当前用户权限 */
    public function permission(Request $request, string $file_id): JsonResponse
    {
        $token = $this->token($request);
        $edit = $token->can_edit ? 1 : 0;
        // 只读 token 不再固定给下载 / 复制 / 打印（Z-056）：这三项都能把全文带走，等于只读分享可下载。
        // 预览只需要 read=1。确实要让只读用户导出的企业，把 WEBOFFICE_READONLY_EXPORT 设为 true。
        $export = $edit === 1 || (bool) config('weboffice.readonly_export') ? 1 : 0;

        return $this->ok([
            'user_id' => (string) $token->user_id,
            'read' => 1,
            'update' => $edit,
            'download' => $export,
            'rename' => $edit,
            'history' => 1,
            'copy' => $export,
            'print' => $export,
            'saveas' => 0,
            'comment' => $edit,
        ]);
    }

    // ------------------------------------------------------------- 用户

    /** GET /v3/3rd/users?user_ids=1&user_ids=2 批量用户信息 */
    public function users(Request $request): JsonResponse
    {
        // WPS 用重复键 user_ids=1&user_ids=2（没有 []），PHP 的 $_GET 只留最后一个，得自己拆原始 query
        $ids = [];
        foreach (explode('&', (string) $request->server('QUERY_STRING', '')) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            $k = urldecode($k);
            if ($k === 'user_ids' || $k === 'user_ids[]') {
                $v = trim(urldecode($v));
                if ($v !== '') {
                    $ids[] = $v;
                }
            }
        }
        $ids = array_values(array_unique($ids));
        $token = $this->token($request);

        // 名字来自签 token 时网关带下来的 username；同一人以最近一条为准
        $known = WebOfficeToken::query()
            ->where('company_id', $token->company_id)
            ->whereIn('user_id', array_map('intval', $ids))
            ->orderByDesc('id')
            ->get(['user_id', 'user_name', 'avatar_url'])
            ->unique('user_id')
            ->keyBy(fn (WebOfficeToken $t): string => (string) $t->user_id);

        $data = [];
        foreach ($ids as $id) {
            $row = ['id' => $id, 'name' => $known[$id]->user_name ?? ('用户 '.$id)];
            if (! empty($known[$id]->avatar_url) && str_starts_with((string) $known[$id]->avatar_url, 'https://')) {
                $row['avatar_url'] = $known[$id]->avatar_url;
            }
            $data[] = $row;
        }

        return $this->ok($data);
    }

    // ------------------------------------------------------------- 文档编辑（三阶段）

    /** GET /v3/3rd/files/{file_id}/upload/prepare */
    public function uploadPrepare(Request $request, string $file_id): JsonResponse
    {
        $this->requireEdit($request);

        return $this->ok(['digest_types' => ['sha1']]);
    }

    /** POST /v3/3rd/files/{file_id}/upload/address */
    public function uploadAddress(Request $request, string $file_id): JsonResponse
    {
        $token = $this->requireEdit($request);
        $file = $this->file($file_id);
        $opened = $this->registry->openUpload($file, $token->user_id);

        return $this->ok([
            'url' => $opened['url'],
            'method' => 'PUT',
            'headers' => ['Content-Type' => 'application/octet-stream'],
            'params' => (object) [],
            'send_back_params' => ['upload_id' => $opened['upload']->upload_id],
        ]);
    }

    /** POST /v3/3rd/files/{file_id}/upload/complete */
    public function uploadComplete(Request $request, string $file_id): JsonResponse
    {
        $token = $this->requireEdit($request);
        $this->file($file_id);

        $uploadId = (string) ($request->input('send_back_params.upload_id') ?? '');
        $req = (array) $request->input('request', []);
        $resp = (array) $request->input('response', []);
        $status = (int) ($resp['status_code'] ?? 0);
        if ($status < 200 || $status >= 300) {
            return $this->fail(40001, '存储服务返回 HTTP '.$status);
        }

        $upload = WebOfficeUpload::query()->where('upload_id', $uploadId)->where('file_id', $file_id)->first();
        if ($upload === null) {
            return $this->fail(40400, 'upload_id 不存在');
        }

        $digest = $req['digest'] ?? [];
        $sha1 = is_array($digest) ? ($digest['sha1'] ?? null) : null;
        try {
            $file = $this->registry->completeUpload(
                $upload,
                $token->user_id,
                filter_var($req['is_manual'] ?? true, FILTER_VALIDATE_BOOL),
                isset($req['name']) ? (string) $req['name'] : null,
                is_string($sha1) ? $sha1 : null,
            );
        } catch (RuntimeException $e) {
            return $this->fail(40002, $e->getMessage());
        }

        return $this->ok($file->toWpsInfo());
    }

    /** POST /v3/3rd/files/{file_id}/upload 单阶段提交（multipart/form-data） */
    public function uploadSingle(Request $request, string $file_id): JsonResponse
    {
        $token = $this->requireEdit($request);
        $file = $this->file($file_id);
        $uploaded = $request->file('file');
        if ($uploaded === null || ! $uploaded->isValid()) {
            return $this->fail(40003, '缺少 file');
        }
        $bytes = (string) file_get_contents($uploaded->getRealPath());
        $sha1 = strtolower((string) $request->input('sha1', ''));
        if ($sha1 !== '' && $sha1 !== sha1($bytes)) {
            return $this->fail(40002, '校验和不一致');
        }
        $file = $this->registry->addVersion(
            $file,
            $bytes,
            $token->user_id,
            filter_var($request->input('is_manual', true), FILTER_VALIDATE_BOOL),
            $request->input('name') !== null ? (string) $request->input('name') : null,
        );

        return $this->ok($file->toWpsInfo());
    }

    // ------------------------------------------------------------- 扩展：历史版本 / 重命名

    /** GET /v3/3rd/files/{file_id}/versions?offset=&limit= */
    public function versions(Request $request, string $file_id): JsonResponse
    {
        $file = $this->file($file_id);
        $offset = max(0, (int) $request->query('offset', 0));
        $limit = min(200, max(1, (int) $request->query('limit', 50)));

        $rows = WebOfficeVersion::query()
            ->where('file_id', $file->file_id)
            ->orderByDesc('version')
            ->skip($offset)->take($limit)
            ->get()
            ->map(fn (WebOfficeVersion $v): array => $v->toWpsInfo($file))
            ->values();

        return $this->ok($rows->all());
    }

    /** GET /v3/3rd/files/{file_id}/versions/{version} */
    public function version(Request $request, string $file_id, int $version): JsonResponse
    {
        $file = $this->file($file_id);
        $v = WebOfficeVersion::query()->where('file_id', $file->file_id)->where('version', $version)->first();
        if ($v === null) {
            return $this->fail(40400, '版本不存在');
        }

        return $this->ok($v->toWpsInfo($file));
    }

    /** GET /v3/3rd/files/{file_id}/versions/{version}/download */
    public function versionDownload(Request $request, string $file_id, int $version): JsonResponse
    {
        $file = $this->file($file_id);
        $v = WebOfficeVersion::query()->where('file_id', $file->file_id)->where('version', $version)->first();
        if ($v === null) {
            return $this->fail(40400, '版本不存在');
        }

        return $this->ok([
            'url' => $this->registry->downloadUrl($file, $version),
            'digest' => (string) $v->sha1,
            'digest_type' => 'sha1',
        ]);
    }

    /** PUT /v3/3rd/files/{file_id}/name  {name} */
    public function rename(Request $request, string $file_id): JsonResponse
    {
        $token = $this->requireEdit($request);
        $name = trim((string) $request->input('name', ''));
        if ($name === '') {
            return $this->fail(40004, 'name 不能为空');
        }
        $file = $this->registry->rename($this->file($file_id), $name, $token->user_id);

        return $this->ok($file->toWpsInfo());
    }

    /** GET /v3/3rd/files/{file_id}/watermark 文字水印（公司 + 用户，淡色） */
    public function watermark(Request $request, string $file_id): JsonResponse
    {
        $token = $this->token($request);

        return $this->ok([
            'type' => 1,
            'value' => trim(($token->user_name ?? '').' '.now()->format('Y-m-d')),
            'fillstyle' => 'rgba(192, 192, 192, 0.35)',
            'font' => 'bold 20px Serif',
            'rotate' => -0.7853982,
            'horizontal' => 50,
            'vertical' => 100,
        ]);
    }

    /** POST /v3/3rd/onnotify 通知（打开 / 关闭 / 协同状态），只记日志 */
    public function notify(Request $request): JsonResponse
    {
        logger()->info('weboffice.notify', ['body' => $request->all()]);

        return $this->ok((object) []);
    }

    // ------------------------------------------------------------- 内部

    private function file(string $fileId): WebOfficeFile
    {
        return $this->registry->find($fileId);
    }

    private function token(Request $request): WebOfficeToken
    {
        /** @var WebOfficeToken $token */
        $token = $request->attributes->get('wo_token');

        return $token;
    }

    private function requireEdit(Request $request): WebOfficeToken
    {
        $token = $this->token($request);
        if (! $token->can_edit) {
            abort(403, '当前用户没有编辑权限');
        }

        return $token;
    }

    private function ok(mixed $data): JsonResponse
    {
        return response()->json(['code' => 0, 'data' => $data], 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function fail(int $code, string $message, int $status = 400): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status, [], JSON_UNESCAPED_UNICODE);
    }

    /** 给前端 SDK 用：扩展名 → officeType 枚举名 */
    public static function officeTypeName(string $type): string
    {
        return match ($type) {
            's' => 'Spreadsheet',
            'p' => 'Presentation',
            'f' => 'Pdf',
            default => 'Writer',
        };
    }

    /** @return list<string> */
    public static function supportedExtensions(): array
    {
        return OfficeType::extensions();
    }
}
