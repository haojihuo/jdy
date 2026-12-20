<?php

namespace Tests\Modules\Listing;

use App\Modules\Core\Services\Features;
use App\Modules\Core\Services\MarketEvents;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * MB 测试共用的上游假服务（形状照 partner MarketListing / installer MI.md §4 的真实返回）：
 *   partner：seller-context、pricing-context、listing-quota、category-whitelist、works/{id}/verify
 *   installer：POST tasks（记下每个任务的 task_type 与 payload，返回递增 task_id）、packages/{sha}/inventory
 * 回投事件直接走 MarketEvents::emit('installer.<x>.done', 整条事件)，与 Core 的 installer-events 入口一致。
 */
trait MbFakes
{
    /** @var array<int, array> 伙伴企业 company_id => seller-context */
    protected array $sellers = [];

    /** @var list<array{task_id: string, task_type: string, company_id: int, payload: array, body: array}> */
    protected array $tasks = [];

    /** @var array<string, array> sha => inventory 接口返回 */
    protected array $packages = [];

    protected array $quotaUsed = [];

    protected int $quotaLimit = 20;

    protected bool $consentOk = true;

    protected function fakeUpstreams(): void
    {
        Features::override(['partner_listing' => true]);
        Http::fake(function (Request $r) {
            $url = $r->url();
            if (str_contains($url, 'partner.test')) {
                $d = $this->partnerResponse($r, $url);

                return isset($d['__status']) ? Http::response(['code' => 'LISTING_QUOTA_EXCEEDED', 'message' => '配额用完', 'data' => ['limit' => $this->quotaLimit]], $d['__status'])
                    : Http::response(['code' => 'OK', 'data' => $d]);
            }
            if (str_contains($url, 'installer.test') && str_ends_with(parse_url($url, PHP_URL_PATH), '/tasks') && $r->method() === 'POST') {
                $b = $r->data();
                foreach ($this->tasks as $t) {
                    if ($t['body']['idempotency_key'] === $b['idempotency_key']) {
                        return Http::response(['code' => 'OK', 'data' => ['task_id' => $t['task_id'], 'replayed' => true]]);
                    }
                }
                $id = (string) (5000 + count($this->tasks));
                $this->tasks[] = ['task_id' => $id, 'task_type' => $b['task_type'], 'company_id' => (int) ($b['company_id'] ?? 0), 'payload' => (array) ($b['payload'] ?? []), 'body' => $b];

                return Http::response(['code' => 'OK', 'data' => ['task_id' => $id, 'status' => 'PENDING', 'replayed' => false]], 201);
            }
            if (str_contains($url, 'installer.test') && preg_match('#/packages/([0-9a-f]{64})/inventory#', $url, $m)) {
                return isset($this->packages[$m[1]]) ? Http::response(['code' => 'OK', 'data' => $this->packages[$m[1]]])
                    : Http::response(['code' => 'NOT_FOUND', 'message' => 'no'], 404);
            }

            return Http::response(['code' => 'OK', 'data' => []]);
        });
    }

    private function partnerResponse(Request $r, string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        if (str_contains($url, '/seller-context')) {
            return $this->sellers[(int) ($q['company_id'] ?? 0)] ?? ['subject_id' => 0];
        }
        if (str_contains($url, '/pricing-context')) {
            foreach ($this->sellers as $s) {
                if ((int) $s['subject_id'] === (int) ($q['subject_id'] ?? 0)) {
                    $m = $s['memberships'][0] ?? [];

                    return ['subject_id' => $s['subject_id'], 'name' => $s['name'] ?? '伙伴', 'membership_id' => $m['id'] ?? null, 'status' => $m['status'] ?? 'NONE',
                        'level' => $m['level'] ?? null, 'tier_rank' => $m['tier_rank'] ?? 0, 'plan_code' => $m['plan_code'] ?? null, 'score' => 80, 'score_band' => 'A'];
                }
            }

            return [];
        }
        if (preg_match('#/listing-quota/(acquire|release)#', $url, $m)) {
            $k = $r['idempotency_key'];
            if ($m[1] === 'release') {
                unset($this->quotaUsed[$k]);

                return ['released' => true];
            }
            if (! isset($this->quotaUsed[$k]) && count($this->quotaUsed) >= $this->quotaLimit) {
                return ['__status' => 402];
            }
            $this->quotaUsed[$k] = true;

            return ['used' => count($this->quotaUsed), 'limit' => $this->quotaLimit];
        }
        if (str_contains($url, '/verify')) {
            return $this->consentOk ? ['ok' => true, 'reason' => 'CONSENTED', 'consent_ref' => 'consent:1'] : ['ok' => false, 'reason' => 'NO_CONSENT'];
        }

        return [];
    }

    /** 造一个伙伴：企业 $companyId、主体 $subjectId；默认认证档、有软件上架能力 */
    protected function partner(int $companyId, int $subjectId, array $roles = ['owner'], array $membership = [], bool $whitelist = true): void
    {
        $this->sellers[$companyId] = ['subject_id' => $subjectId, 'company_id' => $companyId, 'name' => '伙伴'.$subjectId, 'team_roles' => $roles,
            'memberships' => [$membership + ['id' => $subjectId * 10, 'status' => 'ACTIVE', 'flags' => [], 'tier_rank' => 2, 'level' => 'CERTIFIED', 'plan_code' => 'SW_CERT',
                'capabilities' => ['CAP_LIST_SOFTWARE']]], 'categories_allowed' => [], 'deposit' => ['required_cents' => 0, 'balance_cents' => 0, 'shortfall' => false]];
        if ($whitelist) {
            DB::table('mkl_seller_whitelist')->insertOrIgnore(['subject_id' => $subjectId, 'source' => 'ADMIN', 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    protected function backCategory(): int
    {
        return (int) (DB::table('mkt_categories')->where('code', 'mb-test-back')->value('id') ?? DB::table('mkt_categories')->insertGetId(['kind' => 'BACK', 'code' => 'mb-test-back',
            'name' => '安全环保', 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]));
    }

    protected function inventory(array $fields = ['隐患等级', '整改期限', '责任人', '隐患描述'], string $form = '隐患登记'): array
    {
        return ['kind' => 'system', 'counts' => ['forms' => 1], 'forms' => [['key' => 'f1', 'name' => $form, 'field_count' => count($fields),
            'fields' => array_map(fn ($l) => ['label' => $l, 'type' => 'text', 'option_labels' => []], $fields), 'prints' => [['key' => 'p1', 'name' => '整改通知书']],
            'flow' => ['nodes' => [['id' => 'n1', 'name' => '安全员审核', 'type' => 'approve']]]]], 'pages' => [], 'dataflows' => [], 'ai_tools' => []];
    }

    protected function lastTask(string $type): array
    {
        $t = array_values(array_filter($this->tasks, fn ($x) => $x['task_type'] === $type));

        return end($t) ?: [];
    }

    protected function installerEvent(string $kind, string $taskId, array $data): void
    {
        MarketEvents::emit('installer.'.$kind, ['event_uid' => 'ins:'.$taskId.':'.$kind, 'type' => $kind, 'task_id' => $taskId, 'company_id' => 0, 'data' => $data], 'ins:'.$taskId.':'.$kind);
    }

    /** 伙伴建好可提审的软件商品（资料齐全 + 1 个规格），返回 product_id */
    protected function draftProduct(int $companyId, string $title = '隐患排查治理系统', int $price = 99900): int
    {
        $res = $this->postJson('/api/v1/market/partner/products', ['product_type' => 'APP_SYSTEM', 'title' => $title, 'subtitle' => '隐患登记、整改、复查闭环',
            'description' => '<p>覆盖隐患排查到整改闭环</p>', 'back_category_id' => $this->backCategory(), 'media' => ['a.png', 'b.png', 'c.png']], $this->gw($companyId, 10, 'admin'));
        $res->assertOk();
        $pid = (int) $res->json('data.id');
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/skus', ['name' => '标准版', 'pricing_mode' => 'ONE_TIME', 'license_type' => 'PERPETUAL', 'list_price_cents' => $price],
            $this->gw($companyId, 10, 'admin'))->assertOk();

        return $pid;
    }

    /** 打包：发起 → installer build.done（OK），返回 [version_id, unsigned_sha] */
    protected function buildPackage(int $companyId, int $pid, string $version = '1.0.0', ?array $inv = null, string $contentHash = 'ch-1'): array
    {
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/build', ['version' => $version, 'system_id' => 7], $this->gw($companyId, 10, 'admin'))->assertOk();
        $t = $this->lastTask('package_export');
        $sha = hash('sha256', $pid.':'.$version.':'.$contentHash);
        $this->packages[$sha] = ['package_sha256' => $sha, 'signed' => false, 'kind' => 'system', 'content_hash' => $contentHash, 'package' => ['id' => 'x'], 'requires' => [],
            'roles' => [], 'departments' => [], 'children' => [], 'migrations' => [], 'inventory' => $inv ?? $this->inventory()];
        $this->installerEvent('build.done', $t['task_id'], ['build_id' => '77'.$pid, 'status' => 'OK', 'package_sha256' => $sha, 'content_hash' => $contentHash,
            'gates' => ['G1' => ['status' => 'pass', 'count' => 0]], 'fingerprint' => null]);

        return [(int) DB::table('mkl_builds')->where('task_id', $t['task_id'])->value('version_id'), $sha];
    }
}
