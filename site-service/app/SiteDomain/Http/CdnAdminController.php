<?php

namespace App\SiteDomain\Http;

use App\Http\Controllers\Controller;
use App\Site\Support\SiteException;
use App\SiteDomain\Cdn\CdnError;
use App\SiteDomain\Cdn\CdnManager;
use App\SiteDomain\Models\DomainEvent;
use App\SiteDomain\Models\SiteDomain;
use App\SiteDomain\Services\CdnSettings;
use App\SiteDomain\Services\DomainService;
use App\SiteDomain\Services\Egress;
use App\SiteDomain\Services\Keeper;
use App\SiteDomain\Services\OriginManifest;
use App\SiteDomain\Services\OriginProbe;
use App\SiteDomain\Services\Traffic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** 平台端 /api/v1/website-admin/cdn/*（接口.md §2），只给平台超级管理员（SuperAdminOnly）。 */
class CdnAdminController extends Controller
{
    public function __construct(private readonly CdnSettings $settings, private readonly DomainService $domains) {}

    public function settings(): JsonResponse
    {
        return $this->ok($this->settings->view());
    }

    public function update(Request $r, OriginManifest $manifest): JsonResponse
    {
        $v = $this->settings->update($r->json()->all(), $this->actor($r));
        CdnSettings::switchOn() && $manifest->write();

        return $this->ok($v);
    }

    public function test(Request $r, CdnManager $cdn, OriginProbe $probe): JsonResponse
    {
        if (! RateLimiter::attempt('sitedom:cdntest', 6, static fn (): bool => true, 60)) {
            throw new SiteException(429, 'TOO_MANY_REQUESTS', '测试太频繁，请稍后再试');
        }
        try {
            $out = $cdn->driver()->testConnection();
        } catch (CdnError $e) {
            $out = ['ok' => false, 'steps' => [], 'clusters' => [], 'packages' => [], 'pricing' => [], 'waf_templates' => [], 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]];
        }
        $o = $this->settings->simulated() ? ['ok' => null, 'code' => null, 'message' => '模拟驱动，没有测官网机端口'] : $probe->check($this->settings->data()['origin']);
        $out['steps'][] = ['key' => 'origin', 'label' => '官网机回源端口', 'ok' => $o['ok'] !== false, 'message' => $o['message']];
        $out['origin'] = $o;
        DomainEvent::log(null, 'cdn.test', $out['ok'] ? '连接测试通过' : '连接测试失败', $this->actor($r), null, null, $out['error']['code'] ?? null);

        return $this->ok(['simulated' => $this->settings->simulated(), 'checked_at' => now()->toIso8601String()] + $out);
    }

    public function domains(Request $r): JsonResponse
    {
        [$page, $per] = self::paging($r);
        $q = SiteDomain::query()->kept()->with('site');
        ($c = (int) $r->query('company_id', 0)) > 0 && $q->where('company_id', $c);
        is_string($s = $r->query('status')) && $s !== '' && $q->where('status', $s);
        is_string($i = $r->query('icp_review')) && $i !== '' && $q->where('icp_review', $i);
        if (is_string($k = $r->query('q')) && ($k = trim($k)) !== '') {
            $like = '%'.addcslashes(mb_substr($k, 0, 100), '%_\\').'%';
            $q->where(static fn ($w) => $w->where('domain', 'like', $like)->orWhere('display', 'like', $like)->orWhere('icp', 'like', $like));
        }
        $total = $q->count();
        $n = static fn (string $st): int => SiteDomain::query()->where('status', $st)->count();

        return $this->ok(['items' => $q->orderByDesc('id')->forPage($page, $per)->get()->map(fn (SiteDomain $d): array => $this->domains->present($d, true))->all(), 'total' => $total, 'page' => $page, 'per_page' => $per,
            'counts' => ['pending_review' => SiteDomain::query()->where('status', 'verified')->where('icp_review', 'pending')->count(), 'active' => $n('active'), 'failed' => $n('failed'), 'suspended' => $n('suspended')]]);
    }

    public function approve(Request $r, int $id): JsonResponse
    {
        $ok = $r->input('approved', true);
        if (! is_bool($ok)) {
            throw new SiteException(422, 'SITE_INVALID', 'approved 要传 true 或 false');
        }

        return $this->one($this->domains->approve($this->domains->find($id, null), $ok, self::text($r, 'note'), $this->actor($r)));
    }

    public function suspend(Request $r, int $id): JsonResponse
    {
        return $this->one($this->domains->suspend($this->domains->find($id, null), 'platform', self::text($r, 'reason'), $this->actor($r)));
    }

    public function resume(Request $r, int $id): JsonResponse
    {
        return $this->one($this->domains->resume($this->domains->find($id, null), $this->actor($r)));
    }

    public function recheck(Request $r, int $id): JsonResponse
    {
        return $this->one($this->domains->recheck($this->domains->find($id, null), $this->actor($r)));
    }

    public function whitelist(Request $r, int $id): JsonResponse
    {
        if ($r->input('confirm') !== true) {
            throw new SiteException(422, 'DOMAIN_CONFIRM_REQUIRED', '同机房同域名只能提交一次过白，请确认后再提交');
        }

        return $this->one($this->domains->whitelist($this->domains->find($id, null), $this->actor($r)));
    }

    public function destroy(Request $r, int $id): JsonResponse
    {
        return $this->ok($this->domains->remove($id, null, $this->actor($r)));
    }

    public function rotate(Request $r, Keeper $keeper): JsonResponse
    {
        return $this->ok(['rotating' => $keeper->rotateKeys($this->actor($r))]);
    }

    public function retryAuth(Request $r, Keeper $keeper): JsonResponse
    {
        $keeper->retryOriginAuth($this->actor($r));

        return $this->ok($this->settings->view());
    }

    public function usage(Request $r, Traffic $traffic): JsonResponse
    {
        return $this->ok($traffic->view((int) $r->query('days', 30)));
    }

    public function events(Request $r): JsonResponse
    {
        [$page, $per] = self::paging($r);
        $q = DomainEvent::query();
        foreach (['domain_id', 'company_id'] as $k) {
            ($v = (int) $r->query($k, 0)) > 0 && $q->where($k, $v);
        }
        is_string($t = $r->query('type')) && $t !== '' && $q->where('action', $t);
        $total = $q->count();

        return $this->ok(['items' => $q->orderByDesc('id')->forPage($page, $per)->get()->map(static fn (DomainEvent $e): array => ['id' => $e->id, 'at' => $e->created_at?->toIso8601String(), 'company_id' => $e->company_id,
            'domain' => $e->domain, 'action' => $e->action, 'from' => $e->from_status, 'to' => $e->to_status, 'actor' => ['type' => $e->actor_type, 'user_id' => $e->actor_user_id], 'message' => $e->message, 'error_code' => $e->error_code])->all(),
            'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    public function egressIps(Egress $egress): JsonResponse
    {
        return $this->ok($egress->view());
    }

    private function one(SiteDomain $d): JsonResponse
    {
        return $this->ok($this->domains->present($d->refresh(), true));
    }

    private static function text(Request $r, string $k): string
    {
        $v = $r->input($k, '');

        return is_string($v) ? mb_substr(trim($v), 0, 300) : '';
    }

    /** @return array{0: int, 1: int} */
    private static function paging(Request $r): array
    {
        return [max(1, min(100000, (int) $r->query('page', 1))), max(1, min(100, (int) $r->query('per_page', 20)))];
    }
}
