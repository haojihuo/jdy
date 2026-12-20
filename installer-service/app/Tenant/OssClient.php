<?php

namespace App\Tenant;

use App\Support\InstallerException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * W1（G §5 ③）：沙箱克隆 / 发布时在两家企业之间复制 oss 文件（打印模板引用的图片）。
 *
 * 只用 oss-service 已有接口（不新增 overlay）：GET /api/v1/oss/files/{id}（详情：文件名、类型、所属企业）、
 * GET /api/v1/oss/files/{id}/content（base64 正文）、POST /api/v1/oss/files（multipart 上传，enterprise_id = 目标企业）。
 * 请求头 X-Company-Id = 文件所属企业 —— oss 的 Jdy2OssServiceGuard 按它校验「按 id 的操作必须是这家企业的文件」，
 * 所以这里不可能读到第三家企业的文件。另带服务间口令（契约 2.1）。
 * 测试里换成假实现（容器绑定）。
 */
class OssClient
{
    /** 单个文件上限：打印模板里的图片，超过就不复制（照实记日志） */
    public const MAX_BYTES = 20 * 1024 * 1024;

    /** @return array{name: string, mime: string, bytes: string} */
    public function download(int $companyId, int $fileId): array
    {
        $detail = $this->call('get', $companyId, '/api/v1/oss/files/'.$fileId);
        if ((int) ($detail['enterprise_id'] ?? 0) !== $companyId) {
            throw new InstallerException('OSS_NOT_OWNER', '文件 #'.$fileId.' 不属于企业 '.$companyId, 409);
        }
        if ((int) ($detail['size'] ?? 0) > self::MAX_BYTES) {
            throw new InstallerException('OSS_TOO_LARGE', '文件 #'.$fileId.' 超过 20MB，不复制', 409);
        }
        $content = $this->call('get', $companyId, '/api/v1/oss/files/'.$fileId.'/content');
        $bytes = base64_decode((string) ($content['content_base64'] ?? ''), true);
        if ($bytes === false || $bytes === '') {
            throw new InstallerException('OSS_READ_FAILED', '读不到文件 #'.$fileId.' 的内容', 502);
        }

        return ['name' => (string) ($detail['origin_filename'] ?? ('file-'.$fileId)), 'mime' => (string) ($detail['mime_type'] ?? 'application/octet-stream'), 'bytes' => $bytes];
    }

    /** 文件归属哪家企业（读不到返回 0） */
    public function owner(int $companyId, int $fileId): int
    {
        try {
            return (int) ($this->call('get', $companyId, '/api/v1/oss/files/'.$fileId)['enterprise_id'] ?? 0);
        } catch (InstallerException) {
            return 0;
        }
    }

    /** @return int 新文件 id */
    public function upload(int $companyId, int $operatorId, string $name, string $mime, string $bytes, string $bizDomain): int
    {
        try {
            $r = $this->client($companyId, $operatorId)
                ->attach('file', $bytes, $name, ['Content-Type' => $mime])
                ->post($this->base().'/api/v1/oss/files', ['enterprise_id' => (string) $companyId, 'biz_domain' => $bizDomain, 'operator_id' => (string) max(1, $operatorId)]);
        } catch (ConnectionException $e) {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', 'oss 不可达：'.$e->getMessage(), 503, ['service' => 'oss']);
        }
        $id = (int) ($r->json('id') ?? $r->json('data.id') ?? 0);
        if ($r->failed() || $id <= 0) {
            throw new InstallerException('OSS_UPLOAD_FAILED', '上传到企业 '.$companyId.' 失败：HTTP '.$r->status().' '.mb_substr((string) $r->json('message'), 0, 200), 502);
        }

        return $id;
    }

    private function call(string $method, int $companyId, string $path): array
    {
        try {
            $r = $this->client($companyId, 0)->{$method}($this->base().$path);
        } catch (ConnectionException $e) {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', 'oss 不可达：'.$e->getMessage(), 503, ['service' => 'oss']);
        }
        if ($r->failed() || ! is_array($r->json())) {
            throw new InstallerException($r->status() === 404 ? 'OSS_NOT_FOUND' : 'OSS_READ_FAILED', 'oss '.$path.' HTTP '.$r->status(), $r->status() === 404 ? 404 : 502);
        }

        return (array) $r->json();
    }

    private function client(int $companyId, int $operatorId): \Illuminate\Http\Client\PendingRequest
    {
        $token = (string) config('installer.services.internal_service_token', '');

        return Http::timeout((int) config('installer.services.timeout', 30))->acceptJson()->withHeaders(array_filter([
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => $operatorId > 0 ? (string) $operatorId : null,
            'X-Internal-Service-Token' => $token !== '' ? $token : null,
            'X-Service-Name' => 'installer-service',
        ]));
    }

    private function base(): string
    {
        return (string) config('installer.services.oss', 'http://127.0.0.1:9209');
    }
}
