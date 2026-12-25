<?php

namespace App\SiteDomain\Http;

use App\Http\Controllers\Controller;
use App\SiteDomain\Services\DomainService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 企业端 /api/v1/website/domains（接口.md §1）。站点只按登录企业取，域名查询都带企业号。 */
class DomainController extends Controller
{
    public function __construct(private readonly DomainService $domains) {}

    public function index(Request $r): JsonResponse
    {
        return $this->ok($this->domains->list($this->site($r)));
    }

    public function store(Request $r): JsonResponse
    {
        return $this->ok($this->domains->present($this->domains->add($this->site($r), $r->only(['domain', 'icp', 'icp_declared']), $this->actor($r))), 201);
    }

    public function check(Request $r, int $id): JsonResponse
    {
        return $this->ok($this->domains->present($this->domains->check($this->domains->find($id, $this->site($r)->company_id))));
    }

    public function primary(Request $r, int $id): JsonResponse
    {
        $site = $this->site($r);
        $this->domains->primary($this->domains->find($id, $site->company_id), $this->actor($r), $site);

        return $this->ok($this->domains->list($site));
    }

    public function destroy(Request $r, int $id): JsonResponse
    {
        return $this->ok($this->domains->remove($id, $this->site($r)->company_id, $this->actor($r)));
    }
}
