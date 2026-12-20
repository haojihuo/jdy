<?php

namespace App\Market\Support;

use App\Support\InstallerException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PDO;

/**
 * 审核沙箱 / 试装沙箱（M3 §8.2；总控补充：MS2 Trial 用 MI 的 install 任务往沙箱企业装只读演示）。
 *  - isSandbox()：只读查中心库 jdy2_sandbox_companies（G 的登记表，未销毁的才算）。查不了 = 不是（fail-closed：
 *    sandbox 安装不需要安装令牌，绝不能让它指向正式企业）。
 *  - create() / destroy()：smoke_install / upgrade_drill 没给 sandbox_company_id 时自建审核沙箱，调 company-service 的 G 内部口
 *    （只调用，不改 G 的文件）。委托号用合成号（≥ MARKET_REVIEW_DELEGATION_FLOOR，按任务号），company-service 按它幂等。
 * 测试里换成假实现。
 */
class SandboxRegistry
{
    public function isSandbox(int $companyId): bool
    {
        if ($companyId <= 0) {
            return false;
        }
        $c = config('installer.tenant');
        try {
            $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], $c['port'], (string) config('installer.center_company_db')), (string) $c['username'], (string) $c['password'], [PDO::ATTR_TIMEOUT => 5]);
            $st = $pdo->prepare('SELECT 1 FROM jdy2_sandbox_companies WHERE company_id = ? AND destroyed_at IS NULL LIMIT 1');
            $st->execute([$companyId]);

            return $st->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return int 沙箱企业 id */
    public function create(int $originCompanyId, int $reviewRef): int
    {
        $d = $this->call('post', '/api/v1/internal/jdy2/sandbox-companies', ['origin_company_id' => $originCompanyId,
            'delegation_id' => (int) config('installer_market.review_sandbox.delegation_floor') + $reviewRef, 'delegation_no' => 'MKT-REVIEW-'.$reviewRef,
            // 试装以系统操作人身份写（沙箱里建库时把它加成超管；见 Support/Operator.php）
            'operator_user_id' => Operator::id(0)]);
        $id = (int) ($d['sandbox_company_id'] ?? 0);
        if ($id <= 0) {
            throw new InstallerException('SANDBOX_CREATE_FAILED', '审核沙箱没建出来', 502);
        }

        return $id;
    }

    public function destroy(int $sandboxCompanyId): void
    {
        $this->call('delete', '/api/v1/internal/jdy2/sandbox-companies/'.$sandboxCompanyId, []);
    }

    private function call(string $method, string $path, array $body): array
    {
        try {
            $r = Http::timeout(120)->acceptJson()->withHeaders(['X-Internal-Service-Token' => (string) config('installer.services.internal_service_token'), 'X-Service-Name' => 'installer-service'])
                ->{$method}(config('installer.services.company').$path, $body);
        } catch (ConnectionException $e) {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', 'company-service 连不上', 503, ['service' => 'company-service']);
        }
        if ($r->failed()) {
            throw new InstallerException((string) ($r->json('code') ?? 'SANDBOX_FAILED'), 'company-service：'.mb_substr((string) $r->json('message'), 0, 200), $r->status() >= 500 ? 503 : 409);
        }

        return (array) ($r->json('data') ?? []);
    }
}
