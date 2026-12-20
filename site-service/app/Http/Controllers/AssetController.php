<?php

namespace App\Http\Controllers;

use App\Site\Assets\AssetService;
use App\Site\Models\SiteAsset;
use App\Site\Support\SiteAudit;
use App\Site\Support\SiteException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 企业端：素材（S1-接口 §8） */
class AssetController extends Controller
{
    public function __construct(private readonly AssetService $assets) {}

    public function store(Request $request): JsonResponse
    {
        $file = $request->file('file');
        if ($file === null || is_array($file)) {
            throw SiteException::invalid([['path' => 'file', 'code' => 'required', 'message' => '请选择文件']]);
        }
        $a = $this->assets->store($this->site($request), $this->actor($request), $file);

        return $this->ok(['asset' => $this->present($a)], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $q = SiteAsset::query()->where('site_id', $this->site($request)->id)->orderByDesc('id');
        if (in_array($request->query('kind'), ['image', 'file'], true)) {
            $q->where('kind', $request->query('kind'));
        }
        $p = $q->paginate(min(100, max(1, (int) $request->query('per_page', 40))));

        return $this->ok(['items' => collect($p->items())->map(fn (SiteAsset $a) => $this->present($a))->all(), 'total' => $p->total(), 'page' => $p->currentPage()]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $site = $this->site($request);
        $a = SiteAsset::query()->where('site_id', $site->id)->find($id) ?? throw new SiteException(404, 'SITE_ASSET_NOT_FOUND', '素材不存在');
        // 软删：已发布版本里还引用着的文件不删（版本快照要能回滚）；新保存的配置里不能再引用
        $a->delete();
        SiteAudit::record($this->actor($request), 'asset_delete', $site, ['asset_id' => $id], 'success', 1);

        return $this->ok(null);
    }

    private function present(SiteAsset $a): array
    {
        return [
            'id' => $a->id,
            'ref' => 'asset:'.$a->id,
            'kind' => $a->kind,
            'name' => $a->name,
            'mime' => $a->mime,
            'bytes' => (int) $a->bytes,
            'width' => $a->width,
            'height' => $a->height,
            'url' => '/site-media/'.$a->path,
            'created_at' => $a->created_at?->toIso8601String(),
        ];
    }
}
