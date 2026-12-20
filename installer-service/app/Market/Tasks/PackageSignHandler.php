<?php

namespace App\Market\Tasks;

use App\Support\InstallerException;
use App\Tasks\TaskContext;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Archive\Jdpkg;

/**
 * package_sign（人审通过后，review 通道）：平台私钥签名（私钥只在 installer，按路径读）。
 * 签名会往 zip 里加 signature.json → **新字节、新 sha256**：market 要把版本的 package_sha256 换成 data.package_sha256（签名包），
 * 未签名包的 sha 在 data.unsigned_sha256。payload.encrypt=true（托管商品）时签名包在仓库里加密存放。
 * payload {package_sha256, review_id?, encrypt?}；同一未签名包重复签名幂等（返回已有的签名包）。
 * 事件 sign.done，data {unsigned_sha256, package_sha256, key_id, content_hash, size, encrypted}。
 */
final class PackageSignHandler extends MarketHandler
{
    public function writeCompanyId(array $payload): int
    {
        return 0;
    }

    public function validate(array $payload): array
    {
        $this->requireSha($payload);

        return $payload;
    }

    public function handle(TaskContext $ctx): array
    {
        $this->guardOrigin($ctx);
        $p = (array) $ctx->task->payload;
        $sha = (string) $p['package_sha256'];
        $kid = (string) config('installer_market.sign.key_id');
        $existing = DB::table('pkg_signatures')->where('unsigned_sha256', $sha)->where('key_id', $kid)->orderByDesc('id')->first();
        if ($existing !== null && $this->repo->exists((string) $existing->blob_sha256)) {
            $blob = $this->repo->blob((string) $existing->blob_sha256);
            $data = ['unsigned_sha256' => $sha, 'package_sha256' => (string) $existing->blob_sha256, 'key_id' => $kid, 'content_hash' => $blob->content_hash, 'size' => (int) $blob->size, 'encrypted' => (bool) $blob->encrypted, 'replayed' => true];

            return $this->done($ctx, 'SUCCEEDED', ['outcome' => 'succeeded'] + $data, 'sign.done', [], $data);
        }
        $read = $this->repo->read($sha, false);
        if ($read['signature'] !== null) {
            throw new InstallerException('STATE_CONFLICT', '这个包已经签过名了', 409, ['state' => 'SIGNED', 'allowed' => ['UNSIGNED']]);
        }
        $pkg = $read['package'];
        $signed = $this->step($ctx, 'sign', fn () => Jdpkg::sign($this->repo->bytes($sha), $this->repo->signer()));
        // 签完立刻按公钥表验一遍（私钥 / 公钥表配错时在这里失败，而不是在企业安装时）
        $check = Jdpkg::read($signed, $this->repo->publicKeys());
        $meta = ['kind' => $pkg->kind(), 'content_hash' => $pkg->contentHash(), 'product_code' => (string) ($pkg->manifest['package']['id'] ?? ''),
            'version' => (string) ($pkg->manifest['package']['version'] ?? ''), 'signed' => true, 'key_id' => $kid];
        $new = $this->repo->put($signed, $meta, (bool) ($p['encrypt'] ?? false));
        DB::table('pkg_signatures')->insertOrIgnore(['unsigned_sha256' => $sha, 'blob_sha256' => $new, 'key_id' => $kid, 'sig' => json_encode($check['signature']),
            'signed_by_review_id' => isset($p['review_id']) ? mb_substr((string) $p['review_id'], 0, 64) : null, 'created_at' => now()]);
        $blob = $this->repo->blob($new);
        $data = ['unsigned_sha256' => $sha, 'package_sha256' => $new, 'key_id' => $kid, 'content_hash' => $meta['content_hash'], 'size' => strlen($signed), 'encrypted' => (bool) $blob->encrypted];
        $ctx->log('签名完成：'.substr($new, 0, 12).'（key '.$kid.'）', 'info', 'done');

        return $this->done($ctx, 'SUCCEEDED', ['outcome' => 'succeeded'] + $data, 'sign.done', [], $data);
    }
}
